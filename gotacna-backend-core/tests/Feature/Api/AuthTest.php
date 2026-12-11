<?php

namespace Tests\Feature\Api;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_usuario_edita_solo_su_perfil_y_no_su_rol_ni_dni(): void
    {
        $usuario = Usuario::factory()->pasajero()->create();
        $otro = Usuario::factory()->pasajero()->create();
        $headers = $this->headersPara($usuario);
        $this->withHeaders($headers)->patchJson('/api/v1/auth/me', [
            'nombre' => 'Nuevo', 'correo' => $otro->correo,
        ])->assertUnprocessable();
        $this->withHeaders($headers)->patchJson('/api/v1/auth/me', [
            'rol' => 'admin_general', 'dni' => '99999999',
        ])->assertUnprocessable();
        $this->withHeaders($headers)->patchJson('/api/v1/auth/me', [
            'nombre' => 'Nuevo', 'telefono' => '999111222',
        ])->assertOk()->assertJsonPath('data.nombre', 'Nuevo');
        $this->assertDatabaseHas('usuarios', [
            'id' => $usuario->id, 'dni' => $usuario->dni,
            'rol' => 'pasajero', 'telefono' => '999111222',
        ]);
    }

    public function test_cambio_de_contrasena_exige_clave_actual_e_invalida_token_actual(): void
    {
        $usuario = Usuario::factory()->pasajero()->create(['password_hash' => 'password123']);
        $headers = $this->headersPara($usuario);
        $this->withHeaders($headers)->postJson('/api/v1/auth/password/change', [
            'password_actual' => 'incorrecta', 'password' => 'nuevo12345',
            'password_confirmation' => 'nuevo12345',
        ])->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/v1/auth/password/change', [
            'password_actual' => 'password123', 'password' => 'nuevo12345',
            'password_confirmation' => 'nuevo12345',
        ])->assertOk();
        $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', [
            'correo' => $usuario->correo, 'password' => 'nuevo12345',
        ])->assertOk();
    }

    public function test_registro_publico_crea_pasajero_y_devuelve_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'dni' => '71234567',
            'nombre' => 'Ana',
            'apellido' => 'Torres',
            'correo' => 'ana@example.com',
            'telefono' => '999888777',
            'password' => 'password123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.usuario.correo', 'ana@example.com')
            ->assertJsonPath('data.usuario.rol', 'pasajero')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'usuario' => ['id', 'dni', 'nombre', 'apellido', 'correo', 'rol', 'activo'],
                    'token',
                    'tipo',
                ],
            ]);

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertDatabaseHas('usuarios', [
            'correo' => 'ana@example.com',
            'rol' => 'pasajero',
        ]);
    }

    public function test_registro_valida_dni_y_celular_peruanos_y_conserva_ceros_iniciales(): void
    {
        $base = [
            'dni' => '01234567', 'nombre' => 'Ana', 'apellido' => 'Torres',
            'correo' => 'formato@example.com', 'telefono' => '+51 912 345 678',
            'password' => 'password123',
        ];
        $this->postJson('/api/v1/auth/register', $base)->assertCreated();
        $this->assertDatabaseHas('usuarios', ['dni' => '01234567', 'telefono' => '912345678']);

        foreach ([['dni' => '1234567'], ['dni' => '1234567A'],
            ['telefono' => '812345678'], ['telefono' => '91234567'],
            ['telefono' => '9123456780']] as $index => $change) {
            $payload = array_replace($base, ['dni' => (string) (10000000 + $index),
                'correo' => 'invalido'.$index.'@example.com'], $change);
            $this->postJson('/api/v1/auth/register', $payload)
                ->assertUnprocessable()->assertJsonValidationErrors(array_key_first($change));
        }
    }

    public function test_edicion_rechaza_celular_invalido_y_normaliza_prefijo(): void
    {
        $usuario = Usuario::factory()->pasajero()->create();
        $headers = $this->headersPara($usuario);
        $this->withHeaders($headers)->patchJson('/api/v1/auth/me', ['telefono' => '812345678'])
            ->assertUnprocessable();
        $this->withHeaders($headers)->patchJson('/api/v1/auth/me', ['telefono' => '+51 987 654 321'])
            ->assertOk()->assertJsonPath('data.telefono', '987654321');
    }

    public function test_login_con_correo_y_password(): void
    {
        $usuario = Usuario::factory()->create([
            'correo' => 'login@example.com',
            'password_hash' => 'password123',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'correo' => $usuario->correo,
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.usuario.correo', $usuario->correo);

        $this->assertNotEmpty($response->json('data.token'));
    }

    public function test_login_acepta_alias_email_y_contrasena(): void
    {
        $usuario = Usuario::factory()->create([
            'correo' => 'alias@example.com',
            'password_hash' => 'password123',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $usuario->correo,
            'contrasena' => 'password123',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.usuario.correo', $usuario->correo);
    }

    public function test_validacion_devuelve_mensajes_en_espanol(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonPath('errors.correo.0', 'El campo correo es obligatorio.')
            ->assertJsonPath('errors.password.0', 'El campo contraseña es obligatorio.');
    }

    public function test_login_rechaza_credenciales_invalidas(): void
    {
        Usuario::factory()->create([
            'correo' => 'bad@example.com',
            'password_hash' => 'password123',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'correo' => 'bad@example.com',
            'password' => 'incorrecta',
        ])->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_usuario_inactivo_no_puede_iniciar_sesion(): void
    {
        Usuario::factory()->inactivo()->create([
            'correo' => 'inactivo@example.com',
            'password_hash' => 'password123',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'correo' => 'inactivo@example.com',
            'password' => 'password123',
        ])->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_me_requiere_token(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_me_devuelve_usuario_autenticado(): void
    {
        $usuario = Usuario::factory()->create(['correo' => 'me@example.com']);

        $this->withHeaders($this->headersPara($usuario))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.correo', 'me@example.com')
            ->assertJsonPath('data.rol', $usuario->rol);
    }

    public function test_logout_invalida_el_token(): void
    {
        $usuario = Usuario::factory()->create();
        $token = $this->tokenPara($usuario);
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->withHeaders($headers)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->withHeaders($headers)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }
}
