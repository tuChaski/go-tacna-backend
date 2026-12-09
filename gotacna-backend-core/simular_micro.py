#!/usr/bin/env python3
"""Simula un micro local usando la misma API HTTP que usa un conductor real.

Requiere un conductor con micro asignado a la ruta elegida. No modifica rutas ni
asignaciones. Los reportes quedan registrados como posiciones de prueba.
"""

import argparse
import bisect
import getpass
import json
import math
import sys
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import Request, urlopen


class ApiError(Exception):
    pass


def request_json(base_url, path, token=None, body=None):
    headers = {"Accept": "application/json"}
    if token:
        headers["Authorization"] = f"Bearer {token}"
    if body is not None:
        headers["Content-Type"] = "application/json"
    request = Request(
        f"{base_url.rstrip('/')}/{path.lstrip('/')}",
        data=json.dumps(body).encode("utf-8") if body is not None else None,
        headers=headers,
        method="POST" if body is not None else "GET",
    )
    try:
        with urlopen(request, timeout=8) as response:
            return json.load(response)
    except HTTPError as error:
        try:
            message = json.load(error).get("message", error.reason)
        except (ValueError, AttributeError):
            message = error.reason
        raise ApiError(f"HTTP {error.code} en {path}: {message}") from error
    except (URLError, TimeoutError) as error:
        raise ApiError(f"No se pudo conectar con {path}: {error}") from error


def distance_meters(first, second):
    lon1, lat1 = map(math.radians, first)
    lon2, lat2 = map(math.radians, second)
    lat_delta = lat2 - lat1
    lon_delta = lon2 - lon1
    haversine = math.sin(lat_delta / 2) ** 2 + math.cos(lat1) * math.cos(lat2) * math.sin(lon_delta / 2) ** 2
    return 2 * 6_371_000 * math.asin(min(1, math.sqrt(haversine)))


def route_distances(coordinates):
    if not isinstance(coordinates, list) or len(coordinates) < 2:
        raise ApiError("La ruta no tiene un trazado con al menos dos puntos.")
    distances = [0.0]
    for point in coordinates:
        if not isinstance(point, list) or len(point) != 2 or not all(isinstance(value, (int, float)) and math.isfinite(value) for value in point):
            raise ApiError("El trazado contiene una coordenada inválida.")
        if abs(point[0]) > 180 or abs(point[1]) > 90:
            raise ApiError("El trazado contiene una coordenada fuera de rango.")
    for first, second in zip(coordinates, coordinates[1:]):
        distances.append(distances[-1] + distance_meters(first, second))
    if distances[-1] < 1:
        raise ApiError("El recorrido es demasiado corto para simular movimiento.")
    return distances


def position_at(coordinates, distances, travel_meters):
    total = distances[-1]
    phase = travel_meters % (2 * total)
    offset = phase if phase <= total else 2 * total - phase
    index = min(bisect.bisect_right(distances, offset) - 1, len(coordinates) - 2)
    segment = distances[index + 1] - distances[index]
    fraction = (offset - distances[index]) / segment if segment else 0
    start, end = coordinates[index], coordinates[index + 1]
    longitude = start[0] + (end[0] - start[0]) * fraction
    latitude = start[1] + (end[1] - start[1]) * fraction
    return latitude, longitude


def main():
    parser = argparse.ArgumentParser(description="Mueve un micro de prueba por una ruta local durante unos minutos.")
    parser.add_argument("--ruta-id", type=int, required=True, help="ID de la ruta importada en tu backend")
    parser.add_argument("--correo", required=True, help="Correo del conductor asignado al micro")
    parser.add_argument("--api", default="http://127.0.0.1:8001/api/v1", help="API local (por defecto: http://127.0.0.1:8001/api/v1)")
    parser.add_argument("--minutos", type=float, default=10, help="Duración de la prueba; por defecto 10")
    parser.add_argument("--velocidad", type=float, default=20, help="Velocidad simulada en km/h; por defecto 20")
    parser.add_argument("--intervalo", type=float, default=2, help="Segundos entre reportes; mínimo 2")
    args = parser.parse_args()

    url = urlsplit(args.api)
    if url.scheme != "http" or url.hostname not in ("127.0.0.1", "localhost") or url.query or url.fragment:
        parser.error("Por seguridad, este simulador solo acepta una API HTTP local (localhost o 127.0.0.1).")
    if args.ruta_id < 1 or not 0 < args.minutos <= 120 or not 0 < args.velocidad <= 80 or args.intervalo < 2:
        parser.error("Usa una ruta positiva, 1–120 minutos, velocidad 1–80 km/h e intervalo mínimo de 2 s.")

    password = getpass.getpass("Contraseña del conductor: ")
    if not password:
        parser.error("La contraseña no puede estar vacía.")

    started = False
    token = None
    try:
        login = request_json(args.api, "auth/login", body={"correo": args.correo, "password": password})
        token = login.get("data", {}).get("token")
        if not isinstance(token, str) or not token:
            raise ApiError("La API no devolvió un token de conductor.")

        assignment = request_json(args.api, "conductor/asignacion-actual", token)["data"]
        if assignment["ruta_id"] != args.ruta_id:
            raise ApiError(f"El micro {assignment['micro_id']} está asignado a la ruta {assignment['ruta_id']}, no a la {args.ruta_id}. Cambia su asignación como administrador antes de simular.")

        route = request_json(args.api, f"rutas/{args.ruta_id}")["data"]
        geometry = route.get("trazado_ruta") or {}
        if geometry.get("type") != "LineString":
            raise ApiError("La ruta no tiene un trazado LineString.")
        coordinates = geometry.get("coordinates")
        distances = route_distances(coordinates)

        request_json(args.api, "conductor/iniciar", token, body={})
        started = True
        print(f"Simulando micro {assignment['micro_id']} en {route['nombre_ruta']} ({distances[-1]/1000:.1f} km). Pulsa Ctrl+C para detener.", flush=True)
        start = time.monotonic()
        next_report = start
        while time.monotonic() - start < args.minutos * 60:
            elapsed = time.monotonic() - start
            latitude, longitude = position_at(coordinates, distances, elapsed * args.velocidad / 3.6)
            request_json(args.api, "conductor/posicion", token, body={
                "latitud": round(latitude, 7),
                "longitud": round(longitude, 7),
                "velocidad": args.velocidad,
            })
            print(f"{elapsed:5.0f} s  lat {latitude:.6f}  lon {longitude:.6f}", flush=True)
            next_report += args.intervalo
            time.sleep(max(0, next_report - time.monotonic()))
    except KeyboardInterrupt:
        print("\nSimulación detenida por el usuario.")
    except (ApiError, KeyError, TypeError, ValueError) as error:
        print(f"Error: {error}", file=sys.stderr)
        return 1
    finally:
        if started:
            try:
                request_json(args.api, "conductor/finalizar", token, body={})
                print("Recorrido de prueba finalizado.")
            except ApiError as error:
                print(f"No se pudo finalizar el recorrido: {error}", file=sys.stderr)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
