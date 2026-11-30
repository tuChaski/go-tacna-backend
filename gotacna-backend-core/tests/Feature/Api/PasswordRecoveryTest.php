<?php

namespace Tests\Feature\Api;

use App\Models\Usuario;
use App\Notifications\ResetPasswordTokenNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_solicitud_y_confirmacion_de_recuperacion_cambian_la_contrasena(): void
    {
        Notification::fake();
        $usuario = Usuario::factory()->pasajero()->create([
            'correo' => 'recuperar@example.com',
            'password_hash' => 'anterior123',
        ]);

        $this->postJson('/api/v1/auth/password/forgot', ['correo' => $usuario->correo])
            ->assertOk()->assertJsonPath('success', true);

        $token = null;
        Notification::assertSentTo($usuario, ResetPasswordTokenNotification::class, function ($notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        $datos = [
            'correo' => $usuario->correo,
            'token' => $token,
            'password' => 'nuevaClave123',
            'password_confirmation' => 'nuevaClave123',
        ];
        $this->postJson('/api/v1/auth/password/reset', $datos)
            ->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('nuevaClave123', $usuario->refresh()->password_hash));
        $this->postJson('/api/v1/auth/login', [
            'correo' => $usuario->correo,
            'password' => 'nuevaClave123',
        ])->assertOk();
        $this->postJson('/api/v1/auth/password/reset', $datos)->assertStatus(422);
    }

    public function test_correo_desconocido_o_cuenta_inactiva_no_revela_su_existencia(): void
    {
        Notification::fake();
        $usuario = Usuario::factory()->inactivo()->create(['correo' => 'inactivo@example.com']);

        $this->postJson('/api/v1/auth/password/forgot', ['correo' => $usuario->correo])->assertOk();
        $this->postJson('/api/v1/auth/password/forgot', ['correo' => 'desconocido@example.com'])->assertOk();
        Notification::assertNothingSent();
    }

    public function test_rechaza_token_invalido_y_contrasena_sin_confirmacion(): void
    {
        $usuario = Usuario::factory()->pasajero()->create();

        $this->postJson('/api/v1/auth/password/reset', [
            'correo' => $usuario->correo,
            'token' => 'invalido',
            'password' => 'nuevaClave123',
            'password_confirmation' => 'nuevaClave123',
        ])->assertStatus(422);

        $this->postJson('/api/v1/auth/password/reset', [
            'correo' => $usuario->correo,
            'token' => 'invalido',
            'password' => 'nuevaClave123',
            'password_confirmation' => 'distinta123',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);
    }
}
