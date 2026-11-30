import { env } from '../config/env.js';

export async function verifyPassengerAccess(token) {
  if (typeof token !== 'string' || token.length === 0) return 2;

  const response = await fetch(`${env.coreApiUrl.replace(/\/$/, '')}/api/v1/pasajero/tiempo-real/acceso`, {
    headers: { authorization: `Bearer ${token}`, accept: 'application/json' },
    signal: AbortSignal.timeout(2000)
  });
  if (response.status === 401 || response.status === 403) return 2;
  if (!response.ok) throw new Error('No se pudo verificar el permiso del pasajero');

  const data = (await response.json()).data;
  if (data?.plan === 'premium' && data.max_micros === null) return Infinity;
  if (data?.plan === 'gratuito' && data.max_micros === 2) return 2;
  throw new Error('Respuesta de permiso inválida');
}
