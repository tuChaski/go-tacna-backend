<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;

class PassengerAccessController extends Controller
{
    public function __invoke(): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = auth('api')->user();
        abort_unless($usuario->activo && $usuario->rol === 'pasajero', 403);

        $premium = $usuario->suscripciones()
            ->where('estado', 'activa')
            ->whereDate('fecha_inicio', '<=', today())
            ->whereDate('fecha_vencimiento', '>=', today())
            ->whereHas('plan', fn ($query) => $query->where('activo', true)->where('es_premium', true))
            ->exists();

        return response()->json(['data' => [
            'plan' => $premium ? 'premium' : 'gratuito',
            'max_micros' => $premium ? null : 2,
        ]]);
    }
}
