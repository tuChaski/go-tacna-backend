<?php

namespace Tests\Feature\Api;

use App\Models\Empresa;
use App\Models\Ruta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TripPlannerTest extends TestCase
{
    use RefreshDatabase;

    private function route(array $coordinates, string $name = 'Ruta 1'): Ruta
    {
        $route = Ruta::factory()->create(['nombre_ruta' => $name]);
        Ruta::guardarTrazado($route->id, ['type' => 'LineString', 'coordinates' => $coordinates]);

        return $route;
    }

    private function search(float $originLng, float $originLat, float $destinationLng, float $destinationLat): TestResponse
    {
        return $this->getJson('/api/v1/viajes/alternativas?'.http_build_query([
            'origen_lat' => $originLat, 'origen_lng' => $originLng,
            'destino_lat' => $destinationLat, 'destino_lng' => $destinationLng,
        ]));
    }

    public function test_invitado_recibe_solo_recorridos_en_el_orden_registrado(): void
    {
        $route = $this->route([[-70.25, -18.01], [-70.24, -18.01], [-70.23, -18.01]]);

        $this->search(-70.249, -18.0102, -70.231, -18.0102)
            ->assertOk()->assertJsonCount(1, 'data.alternativas')
            ->assertJsonPath('data.alternativas.0.ruta_id', $route->id)
            ->assertJsonPath('data.alternativas.0.sentido', 'trazado_registrado')
            ->assertJsonPath('data.alternativas.0.precision.caminata', 'linea_recta_aproximada')
            ->assertJsonPath('data.alternativas.0.micros_reportando', 0);
        $this->search(-70.231, -18.0102, -70.249, -18.0102)
            ->assertOk()->assertJsonCount(0, 'data.alternativas');
    }

    public function test_amplia_radio_y_descarta_empresas_inactivas(): void
    {
        $route = $this->route([[-70.25, -18.01], [-70.24, -18.01], [-70.23, -18.01]]);
        $this->search(-70.249, -18.013, -70.231, -18.013)
            ->assertOk()->assertJsonPath('data.radio_busqueda_m', 500)
            ->assertJsonPath('data.alternativas.0.ruta_id', $route->id);

        Empresa::findOrFail($route->empresa_id)->update(['activo' => false]);
        $this->search(-70.249, -18.013, -70.231, -18.013)
            ->assertOk()->assertJsonCount(0, 'data.alternativas');
    }

    public function test_valida_coordenadas_y_distancia_minima(): void
    {
        $this->getJson('/api/v1/viajes/alternativas')->assertUnprocessable();
        $this->search(-70.25, -18.01, -70.25, -18.01)->assertUnprocessable();
        $this->search(-70.25, -18.01, -70.25, 91)->assertUnprocessable();
    }
}
