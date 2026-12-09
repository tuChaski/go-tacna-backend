<?php

namespace App\Http\Controllers\Api\V1\Conductor;

use App\Http\Controllers\Controller;
use App\Models\ConductorPerfil;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WhatsappController extends Controller
{
    public function show(): JsonResponse
    {
        $conductor = $this->perfil();

        return response()->json(['success' => true, 'data' => [
            'autorizado' => $conductor->whatsapp_autorizado,
            'numero' => $conductor->whatsapp_numero,
            'telefono_perfil_disponible' => (bool) $conductor->usuario?->telefono,
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'autorizado' => ['required', 'boolean'],
            'numero' => ['nullable', 'string', 'max:30'],
            'usar_telefono_perfil' => ['sometimes', 'boolean'],
        ]);
        $conductor = $this->perfil();
        if (! $datos['autorizado']) {
            $conductor->update(['whatsapp_autorizado' => false, 'whatsapp_numero' => null]);

            return $this->show();
        }
        $raw = ($datos['usar_telefono_perfil'] ?? false)
            ? $conductor->usuario?->telefono
            : ($datos['numero'] ?? $conductor->whatsapp_numero);
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) === 9 && str_starts_with($digits, '9')) {
            $digits = '51'.$digits;
        }
        if (! preg_match('/^519\d{8}$/', $digits)) {
            throw ValidationException::withMessages(['numero' => 'Ingresa un celular peruano válido para WhatsApp.']);
        }
        $conductor->update(['whatsapp_numero' => $digits, 'whatsapp_autorizado' => true]);

        return $this->show();
    }

    private function perfil(): ConductorPerfil
    {
        $conductor = ConductorPerfil::query()->with('usuario')
            ->where('usuario_id', auth('api')->id())->first();
        abort_unless($conductor, 404);

        return $conductor;
    }
}
