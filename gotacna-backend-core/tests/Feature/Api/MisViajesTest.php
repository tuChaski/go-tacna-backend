<?php

namespace Tests\Feature\Api;

use App\Models\ConductorPerfil;
use App\Models\Micro;
use App\Models\Ruta;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MisViajesTest extends TestCase
{
    use RefreshDatabase;

    public function test_consulta_es_opcional_y_seguimiento_no_confirma_un_abordaje(): void
    {
        $pasajero = Usuario::factory()->pasajero()->create();
        $ruta = Ruta::factory()->create();
        $micro = Micro::factory()->create(['empresa_id' => $ruta->empresa_id, 'ruta_id' => $ruta->id]);
        $headers = $this->headersPara($pasajero);

        $this->withHeaders($headers)->postJson('/api/v1/mis-viajes/actividad', [
            'micro_id' => $micro->id, 'tipo' => 'consultado',
        ])->assertStatus(409);
        $this->withHeaders($headers)->patchJson('/api/v1/mis-viajes/configuracion', [
            'historial_consultas' => true,
        ])->assertOk()->assertJsonPath('data.historial_consultas', true);
        $id = $this->withHeaders($headers)->postJson('/api/v1/mis-viajes/actividad', [
            'micro_id' => $micro->id, 'tipo' => 'consultado',
        ])->assertCreated()->json('data.id');
        $this->withHeaders($headers)->postJson('/api/v1/mis-viajes/actividad', [
            'micro_id' => $micro->id, 'tipo' => 'seguido',
        ])->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.tipo', 'seguido');
        $this->withHeaders($headers)->getJson('/api/v1/mis-viajes')
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.contacto_disponible', false);
        $this->withHeaders($headers)->patchJson('/api/v1/mis-viajes/configuracion', [
            'historial_consultas' => false,
        ])->assertOk();
        $this->assertDatabaseMissing('historial_recorridos', ['id' => $id]);
    }

    public function test_viaje_conserva_conductor_historico_y_solo_su_dueno_puede_contactar(): void
    {
        $pasajero = Usuario::factory()->pasajero()->create();
        $otro = Usuario::factory()->pasajero()->create();
        $conductor = ConductorPerfil::factory()->create();
        $ruta = Ruta::factory()->create(['empresa_id' => $conductor->empresa_id]);
        $micro = Micro::factory()->enRecorrido()->create([
            'empresa_id' => $conductor->empresa_id,
            'ruta_id' => $ruta->id,
            'conductor_actual_id' => $conductor->id,
        ]);
        $headers = $this->headersPara($pasajero);
        $id = $this->withHeaders($headers)->postJson('/api/v1/mis-viajes/confirmar', [
            'micro_id' => $micro->id,
        ])->assertCreated()->assertJsonPath('data.tipo', 'confirmado')->json('data.id');
        $this->withHeaders($headers)->postJson('/api/v1/mis-viajes/confirmar', [
            'micro_id' => $micro->id,
        ])->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('historial_recorridos', 1);

        app('tymon.jwt')->unsetToken();
        app('auth')->forgetGuards();
        $this->withHeaders($this->headersPara($conductor->usuario))
            ->patchJson('/api/v1/conductor/whatsapp', ['autorizado' => true, 'numero' => '912345678'])
            ->assertOk()->assertJsonPath('data.numero', '51912345678');
        $nuevoConductor = ConductorPerfil::factory()->create(['empresa_id' => $conductor->empresa_id]);
        $micro->update(['conductor_actual_id' => $nuevoConductor->id]);

        app('tymon.jwt')->unsetToken();
        app('auth')->forgetGuards();
        $this->withHeaders($this->headersPara($otro))
            ->getJson('/api/v1/mis-viajes/'.$id.'/contacto')->assertNotFound();
        $this->withHeaders($this->headersPara($otro))
            ->deleteJson('/api/v1/mis-viajes/'.$id)->assertNotFound();
        app('tymon.jwt')->unsetToken();
        app('auth')->forgetGuards();
        $this->withHeaders($headers)->getJson('/api/v1/mis-viajes/'.$id.'/contacto')
            ->assertOk()->assertJsonPath('data.url_base', 'https://wa.me/51912345678');

        app('tymon.jwt')->unsetToken();
        app('auth')->forgetGuards();
        $this->withHeaders($this->headersPara($conductor->usuario))
            ->patchJson('/api/v1/conductor/whatsapp', ['autorizado' => false])->assertOk();
        app('tymon.jwt')->unsetToken();
        app('auth')->forgetGuards();
        $this->withHeaders($headers)->getJson('/api/v1/mis-viajes/'.$id.'/contacto')->assertNotFound();
    }

    public function test_no_confirma_micro_sin_recorrido_activo_y_rechaza_numero_invalido(): void
    {
        $pasajero = Usuario::factory()->pasajero()->create();
        $conductor = ConductorPerfil::factory()->create();
        $micro = Micro::factory()->create(['empresa_id' => $conductor->empresa_id, 'conductor_actual_id' => $conductor->id]);
        $this->withHeaders($this->headersPara($pasajero))
            ->postJson('/api/v1/mis-viajes/confirmar', ['micro_id' => $micro->id])->assertStatus(409);
        app('tymon.jwt')->unsetToken();
        app('auth')->forgetGuards();
        $this->withHeaders($this->headersPara($conductor->usuario))
            ->patchJson('/api/v1/conductor/whatsapp', ['autorizado' => true, 'numero' => '123'])
            ->assertUnprocessable();
    }
}
