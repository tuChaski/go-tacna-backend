<?php

namespace App;

use App\Models\Micro;
use App\Models\Ruta;
use Illuminate\Support\Facades\DB;

/** Busca un viaje sobre el único trazado registrado de cada línea. */
class TripPlanner
{
    private const METERS_PER_LATITUDE = 111320.0;

    /** @return array{alternativas: array<int, array<string, mixed>>, radio_busqueda_m: int|null, mensaje: string|null} */
    public function search(float $originLat, float $originLng, float $destinationLat, float $destinationLng): array
    {
        $radii = config('trip_planner.search_radii_m', [250, 500, 900]);
        $maxRadius = max($radii);
        $query = Ruta::query()->where('activo', true)
            ->whereHas('empresa', fn ($company) => $company->where('activo', true))
            ->whereNotNull('trazado_ruta');

        if (DB::connection()->getDriverName() === 'pgsql') {
            $query->selectRaw('rutas.*, ST_AsGeoJSON(rutas.trazado_ruta) AS trazado_ruta_geojson')
                ->whereRaw('ST_DWithin(rutas.trazado_ruta, ST_SetSRID(ST_MakePoint(?, ?), 4326), ?)',
                    [$originLng, $originLat, $maxRadius / 100000])
                ->whereRaw('ST_DWithin(rutas.trazado_ruta, ST_SetSRID(ST_MakePoint(?, ?), 4326), ?)',
                    [$destinationLng, $destinationLat, $maxRadius / 100000]);
        }

        $origin = [$originLng, $originLat];
        $destination = [$destinationLng, $destinationLat];
        $possible = [];
        foreach ($query->get() as $route) {
            $coordinates = $route->trazado_ruta_geojson['coordinates'] ?? [];
            if (count($coordinates) < 2) {
                continue;
            }
            $starts = $this->projections($coordinates, $origin, $maxRadius);
            $ends = $this->projections($coordinates, $destination, $maxRadius);
            if ($starts !== [] && $ends !== []) {
                $possible[] = ['route' => $route, 'coordinates' => $coordinates, 'starts' => $starts, 'ends' => $ends];
            }
        }

        foreach ($radii as $radius) {
            $matches = [];
            foreach ($possible as $candidate) {
                $best = $this->bestPair($candidate['starts'], $candidate['ends'], $origin, $destination, $radius);
                if ($best === null) {
                    continue;
                }
                $matches[] = $this->alternative($candidate['route'], $candidate['coordinates'], $best);
            }
            if ($matches === []) {
                continue;
            }
            usort($matches, fn ($a, $b) => $a['score'] <=> $b['score'] ?: $a['ruta_id'] <=> $b['ruta_id']);
            // Preselección geográfica: como máximo dos alternativas consultan Valhalla.
            $matches = array_slice($matches, 0, min(2, (int) config('trip_planner.max_results', 5)));
            $walking = app(WalkingRouteService::class);
            foreach ($matches as $index => &$match) {
                $start = $walking->route($origin, [$match['abordaje']['lng'], $match['abordaje']['lat']]);
                $end = $walking->route([$match['descenso']['lng'], $match['descenso']['lat']], $destination);
                if ($start === false || $end === false) {
                    unset($matches[$index]);
                    continue;
                }
                if ($start && $end) {
                    if ($start['distancia_m'] + $end['distancia_m'] > config('trip_planner.max_total_walk_m', 1200)) {
                        unset($matches[$index]);
                        continue;
                    }
                    $match['caminar_origen_m'] = $start['distancia_m'];
                    $match['caminar_destino_m'] = $end['distancia_m'];
                    $match['caminata_total_m'] = $start['distancia_m'] + $end['distancia_m'];
                    $match['caminata_min_aprox'] = (int) ceil(($start['duracion_s'] + $end['duracion_s']) / 60);
                    $match['caminata_origen'] = $start['geometria'];
                    $match['caminata_destino'] = $end['geometria'];
                    $match['precision']['caminata'] = 'ruta_peatonal';
                    $match['score'] = $match['caminata_total_m'] + 0.2 * $match['distancia_micro_m'];
                }
            }
            unset($match);
            $matches = array_values($matches);
            if ($matches === []) {
                continue;
            }
            usort($matches, fn ($a, $b) => $a['score'] <=> $b['score'] ?: $a['ruta_id'] <=> $b['ruta_id']);
            $leastWalking = array_keys(array_column($matches, 'caminata_total_m'), min(array_column($matches, 'caminata_total_m')))[0];
            foreach ($matches as $index => &$match) {
                $match['clasificacion'] = $index === 0 ? 'recomendada' : ($index === $leastWalking ? 'menos_caminata' : 'otra');
                unset($match['score']);
            }
            unset($match);
            $this->attachRecentUnits($matches);

            return ['alternativas' => $matches, 'radio_busqueda_m' => $radius, 'mensaje' => null];
        }

        return ['alternativas' => [], 'radio_busqueda_m' => null,
            'mensaje' => 'No encontramos un recorrido registrado que conecte estos puntos con una caminata razonable. Prueba otro origen o destino.'];
    }

    /** @return array<int, array{segment: int, fraction: float, distance: float, along: float, point: array{float, float}}> */
    private function projections(array $line, array $target, int $radius): array
    {
        $metersPerLongitude = self::METERS_PER_LATITUDE * cos(deg2rad($target[1]));
        $found = [];
        $along = 0.0;
        for ($i = 0, $last = count($line) - 1; $i < $last; $i++) {
            $dx = ($line[$i + 1][0] - $line[$i][0]) * $metersPerLongitude;
            $dy = ($line[$i + 1][1] - $line[$i][1]) * self::METERS_PER_LATITUDE;
            $lengthSquared = $dx * $dx + $dy * $dy;
            if ($lengthSquared < 0.0001) {
                continue;
            }
            $tx = ($target[0] - $line[$i][0]) * $metersPerLongitude;
            $ty = ($target[1] - $line[$i][1]) * self::METERS_PER_LATITUDE;
            $fraction = max(0.0, min(1.0, ($tx * $dx + $ty * $dy) / $lengthSquared));
            $distance = hypot($tx - $fraction * $dx, $ty - $fraction * $dy);
            $length = sqrt($lengthSquared);
            if ($distance <= $radius) {
                $found[] = ['segment' => $i, 'fraction' => $fraction, 'distance' => $distance,
                    'along' => $along + $fraction * $length,
                    'point' => [$line[$i][0] + $fraction * ($line[$i + 1][0] - $line[$i][0]),
                        $line[$i][1] + $fraction * ($line[$i + 1][1] - $line[$i][1])]];
            }
            $along += $length;
        }
        usort($found, fn ($a, $b) => $a['distance'] <=> $b['distance']);

        return array_slice($found, 0, 20);
    }

    /** @return array{start: array, end: array, ride: float, score: float}|null */
    private function bestPair(array $starts, array $ends, array $origin, array $destination, int $radius): ?array
    {
        $direct = $this->distance($origin, $destination);
        $best = null;
        foreach ($starts as $start) {
            if ($start['distance'] > $radius) {
                continue;
            }
            foreach ($ends as $end) {
                if ($end['distance'] > $radius || $end['along'] <= $start['along']) {
                    continue;
                }
                $ride = $end['along'] - $start['along'];
                $walk = $start['distance'] + $end['distance'];
                if ($ride < config('trip_planner.min_bus_distance_m', 250)
                    || $walk > config('trip_planner.max_total_walk_m', 1200)
                    || $walk >= $direct || $ride > max(30000, $direct * 5)) {
                    continue;
                }
                $score = $walk + 0.2 * $ride;
                if ($best === null || $score < $best['score']) {
                    $best = ['start' => $start, 'end' => $end, 'ride' => $ride, 'score' => $score];
                }
            }
        }

        return $best;
    }

    /** @return array<string, mixed> */
    private function alternative(Ruta $route, array $line, array $pair): array
    {
        preg_match('/\b(?:Ruta|Línea)\s+([0-9]+[A-Za-z]?|[A-Za-z])\b/iu', $route->nombre_ruta, $match);
        $code = strtoupper($match[1] ?? '?');
        $colors = config('route_colors.'.$code, ['principal' => '#64748B', 'secundario' => null, 'adicional' => null]);
        $segment = [$pair['start']['point']];
        for ($i = $pair['start']['segment'] + 1; $i <= $pair['end']['segment']; $i++) {
            $segment[] = $line[$i];
        }
        $segment[] = $pair['end']['point'];
        $startWalk = (int) round($pair['start']['distance']);
        $endWalk = (int) round($pair['end']['distance']);

        return [
            'ruta_id' => $route->id, 'nombre_ruta' => $route->nombre_ruta, 'codigo_ruta' => $code,
            'colores' => $colors + ['verificado' => false], 'sentido' => 'trazado_registrado',
            'abordaje' => $this->point($pair['start']['point']), 'descenso' => $this->point($pair['end']['point']),
            'caminar_origen_m' => $startWalk, 'caminar_destino_m' => $endWalk,
            'caminata_total_m' => $startWalk + $endWalk,
            'caminata_min_aprox' => (int) ceil(($startWalk + $endWalk) / 75),
            'distancia_micro_m' => (int) round($pair['ride']), 'tiempo_viaje_min' => null,
            'segmento' => ['type' => 'LineString', 'coordinates' => $this->simplify($segment)],
            'precision' => ['caminata' => 'linea_recta_aproximada', 'abordaje' => 'punto_sugerido_no_paradero',
                'sentido' => 'solo_trazado_registrado', 'tiempo' => 'no_disponible'],
            'score' => $pair['score'],
        ];
    }

    /** @return array{lat: float, lng: float} */
    private function point(array $coordinate): array
    {
        return ['lat' => (float) $coordinate[1], 'lng' => (float) $coordinate[0]];
    }

    private function distance(array $a, array $b): float
    {
        $longitudeScale = self::METERS_PER_LATITUDE * cos(deg2rad(($a[1] + $b[1]) / 2));

        return hypot(($a[0] - $b[0]) * $longitudeScale, ($a[1] - $b[1]) * self::METERS_PER_LATITUDE);
    }

    /** El segmento es visual; se mantienen extremos y desviaciones de al menos ocho metros. */
    private function simplify(array $points): array
    {
        if (count($points) <= 2) {
            return $points;
        }
        $result = [$points[0]];
        for ($i = 1, $last = count($points) - 1; $i < $last; $i++) {
            if ($this->distance(end($result), $points[$i]) >= 8) {
                $result[] = $points[$i];
            }
        }
        $result[] = $points[array_key_last($points)];

        return $result;
    }

    /** @param array<int, array<string, mixed>> $alternatives */
    private function attachRecentUnits(array &$alternatives): void
    {
        $ids = array_column($alternatives, 'ruta_id');
        $recent = Micro::query()->whereIn('ruta_id', $ids)->where('estado', 'en_recorrido')
            ->whereHas('ultimaPosicion', fn ($position) => $position->where('fecha_hora', '>=', now()->subSeconds(config('trip_planner.recent_position_seconds', 60))))
            ->get(['ruta_id'])->groupBy('ruta_id')->map->count();
        foreach ($alternatives as &$alternative) {
            $alternative['micros_reportando'] = $recent->get($alternative['ruta_id'], 0);
        }
    }
}
