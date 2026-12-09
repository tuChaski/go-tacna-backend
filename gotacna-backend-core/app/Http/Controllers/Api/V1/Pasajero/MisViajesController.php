<?php

namespace App\Http\Controllers\Api\V1\Pasajero;

use App\Http\Controllers\Controller;
use App\Models\ConductorMicro;
use App\Models\HistorialRecorrido;
use App\Models\Micro;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MisViajesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $datos = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,50']]);
        $usuario = $this->usuario();
        $this->depurar($usuario);
        $pagina = $usuario->historialRecorridos()
            ->with('asignacion.conductor.usuario')
            ->orderByDesc('fecha_inicio')->orderByDesc('id')
            ->paginate($datos['per_page'] ?? 15);
        $pagina->getCollection()->transform(fn (HistorialRecorrido $viaje) => $this->presentar($viaje));

        return response()->json(['success' => true, 'data' => $pagina->items(), 'links' => [
            'first' => $pagina->url(1),
            'last' => $pagina->url($pagina->lastPage()),
            'prev' => $pagina->previousPageUrl(),
            'next' => $pagina->nextPageUrl(),
        ], 'meta' => [
            'current_page' => $pagina->currentPage(),
            'last_page' => $pagina->lastPage(),
            'per_page' => $pagina->perPage(),
            'total' => $pagina->total(),
        ]]);
    }

    public function show(HistorialRecorrido $recorrido): JsonResponse
    {
        $this->propio($recorrido);

        return response()->json(['success' => true, 'data' => $this->presentar($recorrido->load('asignacion.conductor.usuario'))]);
    }

    public function configuracion(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'historial_consultas' => $this->usuario()->historial_consultas,
            'conservacion_dias' => config('historial.conservacion_dias'),
        ]]);
    }

    public function guardarConfiguracion(Request $request): JsonResponse
    {
        $datos = $request->validate(['historial_consultas' => ['required', 'boolean']]);
        $usuario = $this->usuario();
        DB::transaction(function () use ($usuario, $datos) {
            $usuario->update($datos);
            if (! $datos['historial_consultas']) {
                $usuario->historialRecorridos()->whereIn('tipo', ['consultado', 'seguido'])->delete();
            }
        });

        return $this->configuracion();
    }

    public function registrarActividad(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'micro_id' => ['required', 'integer', 'exists:micros,id'],
            'tipo' => ['required', Rule::in(['consultado', 'seguido'])],
        ]);
        $usuario = $this->usuario();
        if (! $usuario->historial_consultas) {
            return response()->json(['success' => false, 'message' => 'Activa el historial opcional para guardar esta actividad.'], 409);
        }
        $micro = Micro::query()->with('ruta')->findOrFail($datos['micro_id']);
        abort_unless(in_array($micro->estado, ['disponible', 'en_recorrido'], true)
            && $micro->ruta?->activo && $micro->empresa()->where('activo', true)->exists(), 404);
        $this->depurar($usuario);
        $desde = now('America/Lima')->startOfDay()->utc();
        $registro = $usuario->historialRecorridos()->where('micro_id', $micro->id)
            ->whereIn('tipo', ['consultado', 'seguido'])->where('fecha_inicio', '>=', $desde)
            ->latest('fecha_inicio')->first();
        if ($registro) {
            if ($datos['tipo'] === 'seguido' && $registro->tipo === 'consultado') {
                $registro->update(['tipo' => 'seguido', 'fecha_inicio' => now()]);
            }

            return response()->json(['success' => true, 'data' => $this->presentar($registro->load('asignacion.conductor.usuario'))]);
        }
        $registro = $usuario->historialRecorridos()->create([
            'micro_id' => $micro->id,
            'ruta_id' => $micro->ruta_id,
            'tipo' => $datos['tipo'],
            'estado' => 'registrado',
            'conductor_micro_id' => $this->asignacionActiva($micro)?->id,
            'placa_registrada' => $micro->placa,
            'ruta_registrada' => $micro->ruta?->nombre_ruta,
            'fecha_inicio' => now(),
        ]);

        return response()->json(['success' => true, 'data' => $this->presentar($registro->load('asignacion.conductor.usuario'))], 201);
    }

    public function confirmar(Request $request): JsonResponse
    {
        $datos = $request->validate(['micro_id' => ['required', 'integer', 'exists:micros,id']]);
        $usuario = $this->usuario();
        $this->depurar($usuario);

        return DB::transaction(function () use ($usuario, $datos): JsonResponse {
            $micro = Micro::query()->with('ruta')->lockForUpdate()->findOrFail($datos['micro_id']);
            $asignacion = $this->asignacionActiva($micro);
            if ($micro->estado !== 'en_recorrido' || ! $micro->ruta?->activo
                || ! $micro->empresa()->where('activo', true)->exists()
                || ! $asignacion || ! $asignacion->conductor?->usuario?->activo) {
                return response()->json(['success' => false, 'message' => 'Este micro no tiene un recorrido activo verificable.'], 409);
            }
            $reciente = $usuario->historialRecorridos()->where('micro_id', $micro->id)
                ->where('tipo', 'confirmado')->where('fecha_inicio', '>=', now()->subMinutes(5))
                ->latest('fecha_inicio')->first();
            if ($reciente) {
                return response()->json(['success' => true, 'data' => $this->presentar($reciente->load('asignacion.conductor.usuario'))]);
            }
            $registro = $usuario->historialRecorridos()->where('micro_id', $micro->id)
                ->whereIn('tipo', ['seguido', 'consultado'])
                ->where('fecha_inicio', '>=', now('America/Lima')->startOfDay()->utc())
                ->latest('fecha_inicio')->first();
            $atributos = [
                'micro_id' => $micro->id,
                'ruta_id' => $micro->ruta_id,
                'conductor_micro_id' => $asignacion->id,
                'tipo' => 'confirmado',
                'estado' => 'confirmado_por_pasajero',
                'placa_registrada' => $micro->placa,
                'ruta_registrada' => $micro->ruta?->nombre_ruta,
                'fecha_inicio' => now(),
            ];
            if ($registro) {
                $registro->update($atributos);
            } else {
                $registro = $usuario->historialRecorridos()->create($atributos);
            }

            return response()->json(['success' => true, 'data' => $this->presentar($registro->load('asignacion.conductor.usuario'))], 201);
        });
    }

    public function contacto(HistorialRecorrido $recorrido): JsonResponse
    {
        $this->propio($recorrido);
        $conductor = $recorrido->asignacion?->conductor;
        if ($recorrido->tipo !== 'confirmado' || $recorrido->fecha_inicio->lt(now()->subDays(config('historial.contacto_dias')))
            || ! $conductor?->whatsapp_autorizado || ! $conductor->whatsapp_numero || ! $conductor->usuario?->activo) {
            return response()->json(['success' => false, 'message' => 'El contacto de este viaje no está disponible.'], 404);
        }
        $mensaje = sprintf(
            'Hola. Utilicé la ruta %s, micro de placa %s, el %s. ¿Encontraron un objeto que olvidé? Descripción: ',
            $recorrido->ruta_registrada ?? 'sin nombre',
            $recorrido->placa_registrada ?? 'sin placa',
            $recorrido->fecha_inicio->timezone('America/Lima')->format('d/m/Y H:i')
        );

        return response()->json(['success' => true, 'data' => [
            'url_base' => 'https://wa.me/'.$conductor->whatsapp_numero,
            'mensaje_sugerido' => $mensaje,
            'aviso' => 'Consulta cuando el conductor no esté manejando. Si eres menor, pide acompañamiento a una persona adulta de confianza.',
        ]]);
    }

    public function destroy(HistorialRecorrido $recorrido): JsonResponse
    {
        $this->propio($recorrido);
        $recorrido->delete();

        return response()->json(['success' => true, 'data' => null]);
    }

    public function destroyAll(): JsonResponse
    {
        $this->usuario()->historialRecorridos()->delete();

        return response()->json(['success' => true, 'data' => null]);
    }

    private function usuario(): Usuario
    {
        /** @var Usuario $usuario */
        $usuario = auth('api')->user();

        return $usuario;
    }

    private function propio(HistorialRecorrido $recorrido): void
    {
        abort_unless((int) $recorrido->usuario_id === (int) $this->usuario()->id, 404);
    }

    private function asignacionActiva(Micro $micro): ?ConductorMicro
    {
        if (! $micro->conductor_actual_id) {
            return null;
        }

        return $micro->asignaciones()->where('conductor_perfil_id', $micro->conductor_actual_id)
            ->whereNull('fecha_fin')->latest('fecha_inicio')->first();
    }

    private function depurar(Usuario $usuario): void
    {
        $usuario->historialRecorridos()->where('fecha_inicio', '<', now()->subDays(config('historial.conservacion_dias')))->delete();
    }

    private function presentar(HistorialRecorrido $viaje): array
    {
        return [
            'id' => $viaje->id,
            'tipo' => $viaje->tipo,
            'estado' => $viaje->estado,
            'micro_id' => $viaje->micro_id,
            'ruta_id' => $viaje->ruta_id,
            'placa' => $viaje->placa_registrada,
            'ruta' => $viaje->ruta_registrada,
            'fecha' => $viaje->fecha_inicio?->toISOString(),
            'contacto_disponible' => $viaje->tipo === 'confirmado'
                && $viaje->fecha_inicio?->gte(now()->subDays(config('historial.contacto_dias')))
                && (bool) $viaje->asignacion?->conductor?->whatsapp_autorizado
                && (bool) $viaje->asignacion?->conductor?->whatsapp_numero
                && (bool) $viaje->asignacion?->conductor?->usuario?->activo,
        ];
    }
}
