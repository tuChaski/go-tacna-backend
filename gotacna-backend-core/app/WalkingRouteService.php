<?php

namespace App;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Resuelve caminatas en el servidor sin exponer el proveedor al cliente. */
class WalkingRouteService
{
    /** @return array{distancia_m: int, duracion_s: int, geometria: array}|false|null False indica que no existe camino. */
    public function route(array $from, array $to): array|false|null
    {
        $base = config('trip_planner.walking_url');
        if (! is_string($base) || ! str_starts_with($base, 'https://')) {
            return null;
        }
        $key = 'walking:'.hash('sha256', json_encode([$base,
            round($from[1], 5), round($from[0], 5), round($to[1], 5), round($to[0], 5)]));
        try {
            if ($cached = Cache::get($key)) {
                return $cached;
            }
        } catch (Throwable) {
            // El proveedor sigue disponible aunque la caché falle.
        }
        try {
            $response = Http::withHeaders(['X-Client-Id' => 'go-tacna', 'Accept' => 'application/json'])
                ->timeout(4)->post(rtrim($base, '/').'/route', [
                    'locations' => [
                        ['lat' => $from[1], 'lon' => $from[0]],
                        ['lat' => $to[1], 'lon' => $to[0]],
                    ],
                    'costing' => 'pedestrian', 'format' => 'osrm', 'shape_format' => 'geojson',
                ]);
            if (! $response->successful()) {
                return in_array($response->status(), [400, 404], true) ? false : null;
            }
            $distance = $response->json('routes.0.distance');
            $duration = $response->json('routes.0.duration');
            $coordinates = $response->json('routes.0.geometry.coordinates');
            if (! is_numeric($distance) || ! is_numeric($duration) || ! is_array($coordinates)
                || count($coordinates) < 2 || count($coordinates) > 4000) {
                return null;
            }
            foreach ($coordinates as $point) {
                if (! is_array($point) || count($point) < 2 || ! is_numeric($point[0]) || ! is_numeric($point[1])
                    || abs((float) $point[0]) > 180 || abs((float) $point[1]) > 90) {
                    return null;
                }
            }
            $result = ['distancia_m' => (int) round($distance), 'duracion_s' => (int) round($duration),
                'geometria' => ['type' => 'LineString', 'coordinates' => $coordinates]];
            try {
                Cache::put($key, $result, now()->addMinutes(30));
            } catch (Throwable) {
                // No perder un recorrido válido por una caché no disponible.
            }

            return $result;
        } catch (Throwable) {
            return null;
        }
    }
}
