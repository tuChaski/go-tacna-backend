<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UsuarioResource;
use App\Models\Usuario;
use App\Support\PeruvianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function updateMe(Request $request): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = auth('api')->user();
        if ($request->has('telefono')) {
            $request->merge(['telefono' => PeruvianPhone::normalize($request->input('telefono'))]);
        }
        $datos = $request->validate([
            'nombre' => ['sometimes', 'required', 'string', 'max:100'],
            'apellido' => ['sometimes', 'required', 'string', 'max:100'],
            'correo' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('usuarios', 'correo')->ignore($usuario->id)],
            'telefono' => ['sometimes', 'required', 'string', 'regex:/^9[0-9]{8}$/'],
            'id' => ['prohibited'], 'dni' => ['prohibited'], 'rol' => ['prohibited'],
            'activo' => ['prohibited'], 'plan' => ['prohibited'], 'plan_id' => ['prohibited'],
            'password' => ['prohibited'], 'password_hash' => ['prohibited'],
        ]);
        $usuario->update($datos);

        return (new UsuarioResource($usuario->refresh()))
            ->additional(['success' => true])->response();
    }

    public function changePassword(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'password_actual' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        /** @var Usuario $usuario */
        $usuario = auth('api')->user();
        if (! Hash::check($datos['password_actual'], $usuario->password_hash)) {
            return response()->json(['success' => false, 'message' => 'La contraseña actual es incorrecta.'], 422);
        }
        $usuario->forceFill(['password_hash' => $datos['password']])->save();
        auth('api')->logout();

        return response()->json(['success' => true, 'message' => 'Contraseña actualizada. Inicia sesión nuevamente.']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $datos = $request->validate(['correo' => ['required', 'email']]);
        $usuario = Usuario::query()->where('correo', $datos['correo'])->where('activo', true)->first();

        if ($usuario) {
            Password::broker()->sendResetLink(['correo' => $usuario->correo]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Si la cuenta existe, recibirás un correo para recuperar tu contraseña.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'correo' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $usuario = Usuario::query()->where('correo', $datos['correo'])->where('activo', true)->first();
        if (! $usuario) {
            return response()->json(['success' => false, 'message' => 'Token inválido o vencido.'], 422);
        }

        $resultado = Password::broker()->reset($datos, function (Usuario $usuario, string $password): void {
            $usuario->forceFill(['password_hash' => $password])->save();
        });

        if ($resultado !== Password::PASSWORD_RESET) {
            return response()->json(['success' => false, 'message' => 'Token inválido o vencido.'], 422);
        }

        return response()->json(['success' => true, 'message' => 'Contraseña actualizada correctamente.']);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $datos = $request->validated();

        $usuario = Usuario::create([
            'dni' => $datos['dni'],
            'nombre' => $datos['nombre'],
            'apellido' => $datos['apellido'],
            'correo' => $datos['correo'],
            'telefono' => $datos['telefono'],
            'password_hash' => $datos['password'],
            'rol' => 'pasajero',
            'activo' => true,
        ]);

        $token = auth('api')->login($usuario);

        return $this->respuestaLogin($usuario, $token, 'Usuario registrado correctamente.', 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $datos = $request->validated();

        $token = auth('api')->attempt([
            'correo' => $datos['correo'],
            'password' => $datos['password'],
        ]);

        if (! $token) {
            return response()->json([
                'success' => false,
                'message' => 'Credenciales inválidas.',
            ], 401);
        }

        /** @var Usuario $usuario */
        $usuario = auth('api')->user();

        if (! $usuario->activo) {
            auth('api')->logout();

            return response()->json([
                'success' => false,
                'message' => 'La cuenta está desactivada. Contacta al administrador.',
            ], 403);
        }

        return $this->respuestaLogin($usuario, $token, 'Inicio de sesión correcto.');
    }

    public function me(): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = auth('api')->user();

        $relaciones = match ($usuario->rol) {
            'pasajero' => ['suscripciones.plan'],
            'conductor' => ['conductorPerfil.microActual.ruta'],
            'admin_empresa' => ['administradorEmpresaPerfiles.empresa'],
            default => [],
        };
        $usuario->load($relaciones);

        return (new UsuarioResource($usuario))
            ->additional(['success' => true])
            ->response();
    }

    public function refresh(): JsonResponse
    {
        $token = auth('api')->refresh();

        return $this->respuesta([
            'token' => $token,
            'tipo' => 'bearer',
        ], 'Token renovado correctamente.');
    }

    public function logout(): JsonResponse
    {
        auth('api')->logout();

        return $this->respuesta(null, 'Sesión cerrada correctamente.');
    }

    private function respuestaLogin(
        Usuario $usuario,
        string $token,
        string $message,
        int $status = 200
    ): JsonResponse {
        $usuario->load([
            'conductorPerfil.microActual.ruta',
            'administradorEmpresaPerfiles.empresa',
        ]);

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'usuario' => (new UsuarioResource($usuario))->resolve(),
                'token' => $token,
                'tipo' => 'bearer',
            ],
        ], $status);
    }
}
