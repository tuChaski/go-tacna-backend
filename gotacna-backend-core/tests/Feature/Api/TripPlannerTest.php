<?php

namespace Tests\Feature\Api;

use App\Models\Empresa;
use App\Models\Ruta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TripPlannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['trip_planner.walking_url' => null]);
        Cache::flush();
    }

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

    public function test_caminata_peatonal_usa_geometria_y_distancia_del_proveedor(): void
    {
        config(['trip_planner.walking_url' => 'https://valhalla1.openstreetmap.de']);
        Http::fake(['valhalla1.openstreetmap.de/*' => Http::response([
            'routes' => [['distance' => 340, 'duration' => 240,
                'geometry' => ['coordinates' => [[-70.249, -18.0102], [-70.248, -18.0101], [-70.247, -18.01]]]]],
        ])]);
        $this->route([[-70.25, -18.01], [-70.24, -18.01], [-70.23, -18.01]]);

        $this->search(-70.249, -18.0102, -70.231, -18.0102)
            ->assertOk()->assertJsonPath('data.alternativas.0.precision.caminata', 'ruta_peatonal')
            ->assertJsonPath('data.alternativas.0.caminar_origen_m', 340)
            ->assertJsonPath('data.alternativas.0.caminata_total_m', 680)
            ->assertJsonCount(3, 'data.alternativas.0.caminata_origen.coordinates');
        Http::assertSentCount(2);
    }

    public function test_sin_camino_peatonal_no_recomienda_el_punto(): void
    {
        config(['trip_planner.walking_url' => 'https://valhalla1.openstreetmap.de']);
        Http::fake(['valhalla1.openstreetmap.de/*' => Http::response([], 400)]);
        $this->route([[-70.25, -18.01], [-70.24, -18.01], [-70.23, -18.01]]);

        $this->search(-70.249, -18.0102, -70.231, -18.0102)
            ->assertOk()->assertJsonCount(0, 'data.alternativas');
    }

    public function test_fallo_del_proveedor_mantiene_distancia_aproximada_sin_geometria(): void
    {
        config(['trip_planner.walking_url' => 'https://valhalla1.openstreetmap.de']);
        Http::fake(['valhalla1.openstreetmap.de/*' => Http::response([], 503)]);
        $this->route([[-70.25, -18.01], [-70.24, -18.01], [-70.23, -18.01]]);

        $this->search(-70.249, -18.0102, -70.231, -18.0102)
            ->assertOk()->assertJsonPath('data.alternativas.0.precision.caminata', 'linea_recta_aproximada')
            ->assertJsonMissingPath('data.alternativas.0.caminata_origen');
    }

    public function test_valida_coordenadas_y_distancia_minima(): void
    {
        $this->getJson('/api/v1/viajes/alternativas')->assertUnprocessable();
        $this->search(-70.25, -18.01, -70.25, -18.01)->assertUnprocessable();
        $this->search(-70.25, -18.01, -70.25, 91)->assertUnprocessable();
    }
}
