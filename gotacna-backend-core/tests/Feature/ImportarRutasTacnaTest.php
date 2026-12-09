<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Ruta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportarRutasTacnaTest extends TestCase
{
    use RefreshDatabase;

    public function test_vista_previa_y_repeticion_no_duplican_rutas(): void
    {
        $empresa = Empresa::factory()->create();
        $archivo = tempnam(sys_get_temp_dir(), 'rutas-tacna-');
        $entrada = [
            'longName' => 'Ruta 1 de prueba',
            'trips' => [['geometry' => [[-70.25, -18.01], [-70.24, -18.02]]]],
        ];
        file_put_contents($archivo, json_encode([$entrada, $entrada]));

        try {
            $opciones = ['--empresa' => $empresa->id, '--archivo' => $archivo];
            $this->artisan('rutas:importar-tacna', $opciones)->assertExitCode(0);
            $this->assertDatabaseCount('rutas', 0);

            $this->artisan('rutas:importar-tacna', [...$opciones, '--apply' => true])->assertExitCode(0);
            $ruta = Ruta::firstOrFail();
            $this->assertSame([[-70.25, -18.01], [-70.24, -18.02]], $ruta->trazado_ruta_geojson['coordinates']);

            $this->artisan('rutas:importar-tacna', [...$opciones, '--apply' => true])->assertExitCode(0);
            $this->assertDatabaseCount('rutas', 1);
            $this->assertSame($ruta->id, Ruta::firstOrFail()->id);

            $entrada['trips'][0]['geometry'][1] = [-70.23, -18.03];
            file_put_contents($archivo, json_encode([$entrada]));
            $this->artisan('rutas:importar-tacna', [...$opciones, '--apply' => true])->assertExitCode(0);
            $this->assertDatabaseCount('rutas', 1);
            $this->assertSame([-70.23, -18.03], Ruta::firstOrFail()->trazado_ruta_geojson['coordinates'][1]);
        } finally {
            unlink($archivo);
        }
    }

    public function test_un_trazado_invalido_impide_guardar_cualquier_ruta(): void
    {
        $empresa = Empresa::factory()->create();
        $archivo = tempnam(sys_get_temp_dir(), 'rutas-tacna-');
        file_put_contents($archivo, json_encode([
            ['longName' => 'Ruta válida', 'trips' => [['geometry' => [[-70.25, -18.01], [-70.24, -18.02]]]]],
            ['longName' => 'Ruta inválida', 'trips' => [['geometry' => [[200, -18.01], [-70.24, -18.02]]]]],
        ]));

        try {
            $this->artisan('rutas:importar-tacna', [
                '--empresa' => $empresa->id,
                '--archivo' => $archivo,
                '--apply' => true,
            ])->assertExitCode(1);
            $this->assertDatabaseCount('rutas', 0);
        } finally {
            unlink($archivo);
        }
    }

    public function test_retirar_demo_desactiva_solo_rutas_conocidas_sin_borrarlas(): void
    {
        $empresaDemo = Empresa::factory()->create(['ruc' => '20123456789']);
        $empresaAjena = Empresa::factory()->create();
        $demo = Ruta::factory()->create(['empresa_id' => $empresaDemo->id, 'nombre_ruta' => 'Ruta Centro - Mercado']);
        $ajena = Ruta::factory()->create(['empresa_id' => $empresaAjena->id, 'nombre_ruta' => 'Ruta Centro - Mercado']);
        $archivo = tempnam(sys_get_temp_dir(), 'rutas-tacna-');
        file_put_contents($archivo, json_encode([
            ['longName' => 'Ruta 1 real', 'trips' => [['geometry' => [[-70.25, -18.01], [-70.24, -18.02]]]]],
        ]));

        try {
            $opciones = ['--empresa' => $empresaDemo->id, '--archivo' => $archivo, '--retirar-demo' => true];
            $this->artisan('rutas:importar-tacna', $opciones)->assertExitCode(0);
            $this->assertTrue($demo->fresh()->activo);
            $this->artisan('rutas:importar-tacna', [...$opciones, '--apply' => true])->assertExitCode(0);
            $this->assertFalse($demo->fresh()->activo);
            $this->assertTrue($ajena->fresh()->activo);
            $this->assertDatabaseCount('rutas', 3);
        } finally {
            unlink($archivo);
        }
    }
}
