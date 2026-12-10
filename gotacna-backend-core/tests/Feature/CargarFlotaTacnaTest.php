<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CargarFlotaTacnaTest extends TestCase
{
    use RefreshDatabase;

    public function test_vista_previa_no_cambia_nada(): void
    {
        $this->artisan('flota:cargar-tacna')->assertExitCode(0);

        $this->assertDatabaseCount('empresas', 0);
        $this->assertDatabaseCount('rutas', 0);
    }

    public function test_carga_flota_con_credenciales_sencillas_y_es_repetible(): void
    {
        $opciones = ['--apply' => true, '--micros-por-ruta' => 2];
        $this->artisan('flota:cargar-tacna', $opciones)->assertExitCode(0);
        $this->artisan('flota:cargar-tacna', $opciones)->assertExitCode(0);

        $rutas = DB::table('rutas')->count();
        $this->assertSame(5, DB::table('empresas')->count());
        $this->assertGreaterThan(0, $rutas);
        $this->assertSame($rutas * 2, DB::table('micros')->count());
        $this->assertSame($rutas * 2, DB::table('conductor_perfiles')->count());
        $this->assertSame($rutas * 2, DB::table('conductores_micro')->count());
        $this->assertSame(0, DB::table('micros')->whereNull('conductor_actual_id')->count());

        $conductor = Usuario::where('correo', 'conductor1@gotacna.pe')->firstOrFail();
        $this->assertTrue(Hash::check('conductor123', $conductor->password_hash));
        $admin = Usuario::where('correo', 'empresa5@gotacna.pe')->firstOrFail();
        $this->assertSame('admin_empresa', $admin->rol);
        $this->assertTrue(Hash::check('empresa123', $admin->password_hash));
        $this->assertTrue(Hash::check('admin123', Usuario::where('correo', 'admin@gotacna.pe')->firstOrFail()->password_hash));
    }

    public function test_en_produccion_exige_force(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('flota:cargar-tacna', ['--apply' => true])->assertExitCode(1);
        $this->assertDatabaseCount('empresas', 0);
    }
}
