<?php

use App\Models\AdministradorEmpresaPerfil;
use App\Models\ConductorPerfil;
use App\Models\Empresa;
use App\Models\Micro;
use App\Models\Ruta;
use App\Models\Usuario;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

Artisan::command('flota:cargar-tacna {--apply : Ejecuta el borrado y la carga; sin esta opción solo muestra una vista previa} {--force : Permite ejecutarlo cuando APP_ENV=production} {--micros-por-ruta=10 : Micros (y conductores) por ruta}', function (): int {
    // Reemplaza empresas, rutas, micros y conductores por la flota de prueba
    // basada en database/data/flota-rutas-tacna.json. Conserva admin general,
    // pasajero de prueba, planes y suscripciones del pasajero.
    if (app()->environment('production') && ! $this->option('force')) {
        $this->error('APP_ENV=production: agrega --force para confirmar que quieres borrar y recargar estos datos.');

        return 1;
    }

    $archivo = database_path('data/flota-rutas-tacna.json');
    $rutas = is_file($archivo) ? json_decode(file_get_contents($archivo), true) : null;
    if (! is_array($rutas) || $rutas === []) {
        $this->error("No se pudo leer {$archivo}");

        return 1;
    }

    $porRuta = max(1, (int) $this->option('micros-por-ruta'));
    $empresas = [
        ['ruc' => '20601000011', 'razon_social' => 'Transportes Caplina S.A.C.', 'telefono' => '052-411001', 'direccion' => 'Av. Bolognesi 410, Tacna', 'admin' => ['admin.empresa@gotacna.pe', '70000002']],
        ['ruc' => '20601000022', 'razon_social' => 'Empresa de Transportes Jorge Basadre S.A.', 'telefono' => '052-411002', 'direccion' => 'Av. Leguía 250, Tacna', 'admin' => ['empresa2@gotacna.pe', '70000011']],
        ['ruc' => '20601000033', 'razon_social' => 'Servicios Unidos Tacna S.A.C.', 'telefono' => '052-411003', 'direccion' => 'Calle Zela 128, Tacna', 'admin' => ['empresa3@gotacna.pe', '70000012']],
        ['ruc' => '20601000044', 'razon_social' => 'Inversiones Morro Sama E.I.R.L.', 'telefono' => '052-411004', 'direccion' => 'Av. Circunvalación 880, Tacna', 'admin' => ['empresa4@gotacna.pe', '70000013']],
        ['ruc' => '20601000055', 'razon_social' => 'Corporación Tarata Bus S.A.C.', 'telefono' => '052-411005', 'direccion' => 'Av. Municipal 75, Pocollay', 'admin' => ['empresa5@gotacna.pe', '70000014']],
    ];

    $totalMicros = count($rutas) * $porRuta;
    $a_borrar = [
        'empresas' => DB::table('empresas')->count(),
        'rutas' => DB::table('rutas')->count(),
        'micros' => DB::table('micros')->count(),
        'conductores y admins de empresa' => DB::table('usuarios')->whereIn('rol', ['conductor', 'admin_empresa'])->count(),
    ];
    foreach ($a_borrar as $tabla => $cantidad) {
        $this->line("Se borrarán {$cantidad} {$tabla}.");
    }
    $this->line('Se crearán '.count($empresas).' empresas, '.count($rutas)." rutas, {$totalMicros} micros y {$totalMicros} conductores.");

    if (! $this->option('apply')) {
        $this->info('Vista previa: no se cambió nada. Usa --apply para ejecutar.');

        return 0;
    }

    $nombres = ['Luis', 'Carlos', 'José', 'Miguel', 'Jorge', 'Pedro', 'Juan', 'Víctor', 'Raúl', 'Hugo', 'Walter', 'Edgar', 'Óscar', 'Manuel', 'Julio', 'Percy'];
    $apellidos = ['Mamani', 'Quispe', 'Condori', 'Flores', 'Huanca', 'Choque', 'Ticona', 'Vargas', 'Apaza', 'Cutipa', 'Colque', 'Challapa', 'Gómez', 'Rojas', 'Paredes', 'Zeballos'];

    try {
        DB::transaction(function () use ($rutas, $empresas, $porRuta, $nombres, $apellidos): void {
            $usuariosFlota = DB::table('usuarios')->whereIn('rol', ['conductor', 'admin_empresa'])->pluck('id');
            DB::table('historial_recorridos')->delete();
            DB::table('favoritos')->delete();
            DB::table('posiciones_gps')->delete();
            DB::table('conductores_micro')->delete();
            DB::table('micros')->delete();
            DB::table('rutas')->delete();
            DB::table('suscripciones')->whereIn('usuario_id', $usuariosFlota)->delete();
            DB::table('conductor_perfiles')->delete();
            DB::table('administrador_empresa_perfiles')->delete();
            DB::table('empresas')->delete();
            DB::table('usuarios')->whereIn('id', $usuariosFlota)->delete();

            // Cuentas fijas que se conservan (o se recrean si faltan).
            Usuario::updateOrCreate(['correo' => 'admin@gotacna.pe'], [
                'dni' => '70000001', 'nombre' => 'Administrador', 'apellido' => 'General', 'telefono' => '999111222',
                'password_hash' => 'admin123', 'rol' => 'admin_general', 'activo' => true,
            ]);
            if (! Usuario::where('correo', 'pasajero@gotacna.pe')->exists()) {
                Usuario::create([
                    'dni' => '70000005', 'nombre' => 'María', 'apellido' => 'Quispe', 'telefono' => '999555666',
                    'correo' => 'pasajero@gotacna.pe', 'password_hash' => 'pasajero123', 'rol' => 'pasajero', 'activo' => true,
                ]);
            }

            // Un único bcrypt por contraseña: son cuentas de prueba y evita
            // calcular cientos de hashes.
            $hashEmpresa = Hash::make('empresa123');
            $hashConductor = Hash::make('conductor123');
            $ahora = now();

            $empresaIds = [];
            foreach ($empresas as $i => $datos) {
                $empresa = Empresa::create([
                    'ruc' => $datos['ruc'], 'razon_social' => $datos['razon_social'],
                    'telefono' => $datos['telefono'], 'direccion' => $datos['direccion'], 'activo' => true,
                ]);
                $empresaIds[$i] = $empresa->id;
                $usuarioId = DB::table('usuarios')->insertGetId([
                    'dni' => $datos['admin'][1], 'nombre' => 'Administrador', 'apellido' => 'Empresa '.($i + 1),
                    'correo' => $datos['admin'][0], 'telefono' => '99922'.str_pad((string) (3330 + $i), 4, '0', STR_PAD_LEFT),
                    'password_hash' => $hashEmpresa, 'rol' => 'admin_empresa', 'activo' => true,
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
                AdministradorEmpresaPerfil::create([
                    'usuario_id' => $usuarioId, 'empresa_id' => $empresa->id, 'cargo' => 'Gerente de operaciones',
                ]);
            }

            $n = 0;
            foreach ($rutas as $indice => $datos) {
                $i = $indice % count($empresas);
                $ruta = Ruta::create(['empresa_id' => $empresaIds[$i], 'nombre_ruta' => $datos['nombre'], 'activo' => true]);
                Ruta::guardarTrazado($ruta->id, ['type' => 'LineString', 'coordinates' => $datos['coordenadas']]);

                for ($k = 1; $k <= $porRuta; $k++) {
                    $n++;
                    $usuarioId = DB::table('usuarios')->insertGetId([
                        'dni' => sprintf('71%06d', $n),
                        'nombre' => $nombres[$n % count($nombres)], 'apellido' => $apellidos[intdiv($n, 3) % count($apellidos)],
                        'correo' => "conductor{$n}@gotacna.pe", 'telefono' => sprintf('9%08d', 40000000 + $n),
                        'password_hash' => $hashConductor, 'rol' => 'conductor', 'activo' => true,
                        'created_at' => $ahora, 'updated_at' => $ahora,
                    ]);
                    $perfil = ConductorPerfil::create([
                        'usuario_id' => $usuarioId, 'empresa_id' => $empresaIds[$i],
                        'licencia_conducir' => sprintf('Q%08d', $n), 'estado_operativo' => 'disponible',
                    ]);
                    Micro::create([
                        'empresa_id' => $empresaIds[$i], 'ruta_id' => $ruta->id, 'conductor_actual_id' => $perfil->id,
                        'placa' => sprintf('V%02d-%03d', $indice + 1, $k), 'capacidad_pasajeros' => 20 + ($n % 11),
                        'estado' => 'disponible',
                    ]);
                }
            }
        });
    } catch (Throwable $error) {
        $this->error('La carga falló y se revirtieron los cambios: '.$error->getMessage());

        return 1;
    }

    $this->info('Flota cargada: '.count($empresas).' empresas, '.count($rutas)." rutas, {$totalMicros} micros y conductores.");

    return 0;
})->purpose('Borra y recarga empresas, rutas, micros y conductores de prueba de Tacna');

Schedule::call(function (): void {
    DB::table('historial_recorridos')
        ->where('fecha_inicio', '<', now()->subDays(config('historial.conservacion_dias')))
        ->delete();
})->daily()->name('depurar-historial-de-viajes')->withoutOverlapping();
