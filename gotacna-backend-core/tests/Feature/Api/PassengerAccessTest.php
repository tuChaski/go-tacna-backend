<?php

namespace Tests\Feature\Api;

use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PassengerAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_pasajero_gratuito_recibe_limite_de_dos_micros(): void
    {
        $gratuito = Usuario::factory()->pasajero()->create();

        $this->withHeaders($this->headersPara($gratuito))
            ->getJson('/api/v1/pasajero/tiempo-real/acceso')
            ->assertOk()->assertJsonPath('data.plan', 'gratuito')->assertJsonPath('data.max_micros', 2);
    }

    public function test_pasajero_premium_vigente_recibe_seguimiento_sin_limite(): void
    {
        $premium = Usuario::factory()->pasajero()->create();
        $plan = Plan::factory()->create(['activo' => true, 'es_premium' => true]);
        Suscripcion::factory()->create([
            'usuario_id' => $premium->id,
            'plan_id' => $plan->id,
            'estado' => 'activa',
            'fecha_inicio' => today()->toDateString(),
            'fecha_vencimiento' => today()->addDay()->toDateString(),
        ]);

        $this->withHeaders($this->headersPara($premium))
            ->getJson('/api/v1/pasajero/tiempo-real/acceso')
            ->assertOk()->assertJsonPath('data.plan', 'premium')->assertJsonPath('data.max_micros', null);
    }

    public function test_premium_vencido_cancelado_o_plan_inactivo_vuelve_a_gratuito(): void
    {
        $pasajero = Usuario::factory()->pasajero()->create();
        $plan = Plan::factory()->create(['es_premium' => true]);
        $suscripcion = Suscripcion::factory()->create([
            'usuario_id' => $pasajero->id,
            'plan_id' => $plan->id,
            'estado' => 'activa',
            'fecha_inicio' => today()->subDays(5)->toDateString(),
            'fecha_vencimiento' => today()->subDay()->toDateString(),
        ]);
        $headers = $this->headersPara($pasajero);

        $this->withHeaders($headers)->getJson('/api/v1/pasajero/tiempo-real/acceso')
            ->assertJsonPath('data.max_micros', 2);
        $suscripcion->update(['fecha_vencimiento' => today()->addDay(), 'estado' => 'cancelada']);
        $this->withHeaders($headers)->getJson('/api/v1/pasajero/tiempo-real/acceso')
            ->assertJsonPath('data.max_micros', 2);
        $suscripcion->update(['estado' => 'activa']);
        $plan->update(['activo' => false]);
        $this->withHeaders($headers)->getJson('/api/v1/pasajero/tiempo-real/acceso')
            ->assertJsonPath('data.max_micros', 2);
    }

    public function test_invitado_y_conductor_no_obtienen_permiso_premium(): void
    {
        $this->getJson('/api/v1/pasajero/tiempo-real/acceso')->assertUnauthorized();
        $conductor = Usuario::factory()->conductor()->create();
        $this->withHeaders($this->headersPara($conductor))
            ->getJson('/api/v1/pasajero/tiempo-real/acceso')->assertForbidden();
    }

    public function test_pasajero_no_puede_asignarse_premium_sin_administrador(): void
    {
        $pasajero = Usuario::factory()->pasajero()->create();
        $plan = Plan::factory()->create(['es_premium' => true]);

        $this->withHeaders($this->headersPara($pasajero))
            ->postJson('/api/v1/mis-suscripciones', [
                'plan_id' => $plan->id,
                'fecha_inicio' => today()->toDateString(),
                'fecha_vencimiento' => today()->addMonth()->toDateString(),
            ])->assertForbidden();
        $this->assertDatabaseCount('suscripciones', 0);
    }
}
