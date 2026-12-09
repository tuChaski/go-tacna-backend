<?php

use App\Models\Empresa;
use App\Models\Ruta;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('rutas:importar-tacna {--empresa= : ID de la empresa propietaria de las rutas} {--archivo= : Ruta del JSON descargado} {--apply : Guardar los cambios; sin esta opción solo muestra una vista previa} {--retirar-demo : Desactivar únicamente las dos rutas conocidas del seeder de demostración}', function (): int {
    $empresaId = filter_var($this->option('empresa'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($empresaId === false || ! Empresa::whereKey($empresaId)->exists()) {
        $this->error('Indica un --empresa válido que exista en esta base de datos.');

        return 1;
    }

    $archivo = $this->option('archivo') ?: base_path('rutas-tacna.json');
    if (! is_file($archivo) || ! is_readable($archivo)) {
        $this->error("No se puede leer el archivo: {$archivo}");

        return 1;
    }

    try {
        $datos = json_decode(file_get_contents($archivo), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        $this->error('El archivo no contiene JSON válido: '.$error->getMessage());

        return 1;
    }

    if (! is_array($datos) || ! array_is_list($datos) || $datos === []) {
        $this->error('Se esperaba una lista JSON no vacía de rutas.');

        return 1;
    }

    $rutas = [];
    foreach ($datos as $indice => $dato) {
        $nombre = is_array($dato) ? trim($dato['longName'] ?? '') : '';
        $viajes = is_array($dato) ? ($dato['trips'] ?? null) : null;
        $geometria = is_array($viajes) && count($viajes) === 1 ? ($viajes[0]['geometry'] ?? null) : null;

        if ($nombre === '' || mb_strlen($nombre) > 180 || ! is_array($geometria) || count($geometria) < 2) {
            $this->error('Ruta '.($indice + 1).': nombre o recorrido inválido (se requiere exactamente un viaje).');

            return 1;
        }

        foreach ($geometria as $punto) {
            if (! is_array($punto) || count($punto) !== 2 || ! is_numeric($punto[0]) || ! is_numeric($punto[1]) ||
                ! is_finite((float) $punto[0]) || ! is_finite((float) $punto[1]) ||
                abs((float) $punto[0]) > 180 || abs((float) $punto[1]) > 90) {
                $this->error('Ruta '.($indice + 1).': coordenada inválida. Se espera [longitud, latitud].');

                return 1;
            }
        }

        $coordenadas = array_map(fn (array $punto): array => [(float) $punto[0], (float) $punto[1]], $geometria);
        if (isset($rutas[$nombre]) && $rutas[$nombre] !== $coordenadas) {
            $this->error("El archivo contiene dos trazados diferentes con el mismo nombre: {$nombre}");

            return 1;
        }

        $rutas[$nombre] = $coordenadas;
    }

    $creadas = 0;
    $actualizadas = 0;
    $sinCambios = 0;
    $demoRetiradas = 0;
    $guardar = function () use ($rutas, $empresaId, &$creadas, &$actualizadas, &$sinCambios, &$demoRetiradas): void {
        foreach ($rutas as $nombre => $coordenadas) {
            $ruta = Ruta::query()->where('empresa_id', $empresaId)->where('nombre_ruta', $nombre)->first();
            if ($ruta === null) {
                $creadas++;
                if ($this->option('apply')) {
                    $ruta = Ruta::create(['empresa_id' => $empresaId, 'nombre_ruta' => $nombre, 'activo' => true]);
                    Ruta::guardarTrazado($ruta->id, ['type' => 'LineString', 'coordinates' => $coordenadas]);
                }

                continue;
            }

            $actual = $ruta->trazado_ruta_geojson['coordinates'] ?? null;
            if ($actual === $coordenadas) {
                $sinCambios++;

                continue;
            }

            $actualizadas++;
            if ($this->option('apply')) {
                Ruta::guardarTrazado($ruta->id, ['type' => 'LineString', 'coordinates' => $coordenadas]);
            }
        }
        if ($this->option('retirar-demo')) {
            // Solo se conocen estas dos rutas del seeder. No se borran micros,
            // recorridos ni favoritos que puedan seguir relacionados con ellas.
            $demo = Ruta::query()->where('activo', true)
                ->where(function ($query): void {
                    $query->where(function ($ruta): void {
                        $ruta->where('nombre_ruta', 'Ruta Centro - Mercado')
                            ->whereHas('empresa', fn ($empresa) => $empresa->where('ruc', '20123456789'));
                    })->orWhere(function ($ruta): void {
                        $ruta->where('nombre_ruta', 'Ruta Terminal - Ciudad Nueva')
                            ->whereHas('empresa', fn ($empresa) => $empresa->where('ruc', '20987654321'));
                    });
                });
            $demoRetiradas = (clone $demo)->count();
            if ($this->option('apply')) {
                $demo->update(['activo' => false]);
            }
        }
    };

    try {
        if ($this->option('apply')) {
            DB::transaction($guardar);
        } else {
            $guardar();
        }
    } catch (Throwable $error) {
        $this->error('La importación falló y se revirtieron sus cambios: '.$error->getMessage());

        return 1;
    }

    $modo = $this->option('apply') ? 'Importación completada' : 'Vista previa (no se guardó nada)';
    $etiquetaCreadas = $this->option('apply') ? 'creadas' : 'por crear';
    $etiquetaActualizadas = $this->option('apply') ? 'actualizadas' : 'por actualizar';
    $this->info("{$modo}: {$creadas} {$etiquetaCreadas}, {$actualizadas} {$etiquetaActualizadas}, {$sinCambios} sin cambios, {$demoRetiradas} rutas de demostración por retirar/retiradas. Empresa {$empresaId}.");

    return 0;
})->purpose('Importa recorridos de rutas-tacna.json a una empresa, sin duplicar rutas');

Schedule::call(function (): void {
    DB::table('historial_recorridos')
        ->where('fecha_inicio', '<', now()->subDays(config('historial.conservacion_dias')))
        ->delete();
})->daily()->name('depurar-historial-de-viajes')->withoutOverlapping();
