<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\TripPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TripPlannerController extends Controller
{
    public function __invoke(Request $request, TripPlanner $planner): JsonResponse
    {
        $data = $request->validate([
            'origen_lat' => ['required', 'numeric', 'between:-90,90'],
            'origen_lng' => ['required', 'numeric', 'between:-180,180'],
            'destino_lat' => ['required', 'numeric', 'between:-90,90'],
            'destino_lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $latitude = ((float) $data['origen_lat'] - (float) $data['destino_lat']) * 111320;
        $longitude = ((float) $data['origen_lng'] - (float) $data['destino_lng']) * 106000;
        if (hypot($latitude, $longitude) < 100) {
            throw ValidationException::withMessages(['destino_lat' => 'El destino debe estar al menos a 100 m del origen.']);
        }

        return response()->json(['success' => true, 'data' => $planner->search(
            (float) $data['origen_lat'], (float) $data['origen_lng'],
            (float) $data['destino_lat'], (float) $data['destino_lng']
        )]);
    }
}
