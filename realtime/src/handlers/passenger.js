import { getRuta } from '../services/fleetState.js';
import { calculateETA } from '../services/eta.js';
import { toMicroDto } from '../services/microDto.js';
import { verifyPassengerAccess } from '../services/passengerAccess.js';

export function createEventLimiter(max = 60, windowMs = 60_000, now = Date.now) {
  let windowStart = now();
  let count = 0;

  return () => {
    const current = now();
    if (current - windowStart >= windowMs) {
      windowStart = current;
      count = 0;
    }
    count += 1;
    return count <= max;
  };
}

export function createPassengerTracker(checkAccess = verifyPassengerAccess, recheckMs = 5000) {
  const connections = new Map();
  const maxRoutesFor = maxMicros => maxMicros === Infinity ? 6 : 3;

  function syncRoute(socket, rutaId, force = false) {
    const state = connections.get(socket);
    if (!state?.routes.has(rutaId)) return;

    const active = getRuta(rutaId).sort((a, b) => a.microId - b.microId);
    const previous = state.routes.get(rutaId);
    const activeIds = new Set(active.map(m => m.microId));
    const kept = previous.filter(id => activeIds.has(id));
    const selected = state.maxMicros === Infinity ? active.map(m => m.microId) : kept.slice(0, state.maxMicros);
    for (const micro of active) {
      if (selected.length >= state.maxMicros) break;
      if (!selected.includes(micro.microId)) selected.push(micro.microId);
    }

    if (force || selected.length !== previous.length || selected.some((id, i) => id !== previous[i])) {
      state.routes.set(rutaId, selected);
      socket.emit('route:joined', { rutaId, micros: selected.map(id => toMicroDto(active.find(m => m.microId === id))) });
    }
  }

  function publishPosition(micro) {
    for (const [socket, state] of connections) {
      if (!state.routes.has(micro.rutaId)) continue;
      syncRoute(socket, micro.rutaId);
      if (state.routes.get(micro.rutaId).includes(micro.microId)) {
        socket.emit('micro:position', toMicroDto(micro));
      }
    }
  }

  function publishStopped(rutaId, microId) {
    for (const [socket, state] of connections) {
      if (!state.routes.has(rutaId)) continue;
      if (state.routes.get(rutaId).includes(microId)) socket.emit('micro:stopped', { microId });
      syncRoute(socket, rutaId);
    }
  }

  function publishOffline(rutaId, microId, lastSeen) {
    for (const [socket, state] of connections) {
      if (state.routes.get(rutaId)?.includes(microId)) {
        socket.emit('micro:offline', { microId, lastSeen });
      }
    }
  }

  function register(socket) {
    const state = { routes: new Map(), pending: new Map(), maxMicros: 2, checking: null };
    connections.set(socket, state);
    const token = socket.handshake?.auth?.token;

    function recheck() {
      if (socket.connected === false) return Promise.resolve();
      if (state.checking) return state.checking;
      state.checking = (async () => {
        let maxMicros = 2;
        try {
          maxMicros = await checkAccess(token);
        } catch {
          // Si la autorización falla, conservar solo el acceso gratuito.
        }
        if (state.maxMicros !== maxMicros) {
          state.maxMicros = maxMicros;
          const maxRoutes = maxRoutesFor(maxMicros);
          while (state.routes.size > maxRoutes) {
            const rutaId = [...state.routes.keys()].at(-1);
            state.routes.delete(rutaId);
            state.pending.set(rutaId, (state.pending.get(rutaId) || 0) + 1);
            socket.emit('route:joined', { rutaId, micros: [] });
          }
          for (const rutaId of state.routes.keys()) syncRoute(socket, rutaId, true);
        }
      })().finally(() => { state.checking = null; });
      return state.checking;
    }

    const timer = setInterval(recheck, recheckMs);
    timer.unref?.();
    socket.on('disconnect', () => {
      clearInterval(timer);
      connections.delete(socket);
    });

    return {
      async join(rutaId) {
        const generation = state.pending.get(rutaId) || 0;
        await recheck();
        if (!connections.has(socket) || (state.pending.get(rutaId) || 0) !== generation) return;
        if (!state.routes.has(rutaId) && state.routes.size >= maxRoutesFor(state.maxMicros)) {
          socket.emit('error', {
            code: 'ROUTE_LIMIT', rutaId, maxRutas: maxRoutesFor(state.maxMicros),
            message: `Puedes seguir hasta ${maxRoutesFor(state.maxMicros)} rutas simultáneamente.`
          });
          return;
        }
        state.routes.set(rutaId, state.routes.get(rutaId) || []);
        syncRoute(socket, rutaId, true);
      },
      leave(rutaId) {
        state.pending.set(rutaId, (state.pending.get(rutaId) || 0) + 1);
        state.routes.delete(rutaId);
      },
      canFollow(microId) { return [...state.routes.values()].some(ids => ids.includes(microId)); }
    };
  }

  return { register, publishPosition, publishStopped, publishOffline };
}

export function passengerHandler(socket, io, tracker = io.passengerTracking) {
  const allowEvent = createEventLimiter();
  const connection = (tracker || createPassengerTracker()).register(socket);

  socket.on('route:join', async rutaId => {
    if (!allowEvent()) {
      socket.emit('error', { message: 'Demasiados eventos. Intenta nuevamente en un minuto.' });
      return;
    }
    if (!Number.isSafeInteger(rutaId) || rutaId <= 0) {
      socket.emit('error', { message: 'rutaId inválido' });
      return;
    }
    await connection.join(rutaId);
  });

  socket.on('route:leave', rutaId => {
    if (!allowEvent()) return;
    if (!Number.isSafeInteger(rutaId) || rutaId <= 0) return;
    connection.leave(rutaId);
  });

  socket.on('eta:request', (datos, callback) => {
    if (!allowEvent()) {
      const err = { error: 'Demasiados eventos. Intenta nuevamente en un minuto.' };
      if (callback) callback(err);
      else socket.emit('eta:response', err);
      return;
    }
    const { microId, lat, lng } = datos && typeof datos === 'object' ? datos : {};
    if (!Number.isSafeInteger(microId) || microId <= 0
      || !Number.isFinite(lat) || lat < -90 || lat > 90
      || !Number.isFinite(lng) || lng < -180 || lng > 180) {
      const err = { error: 'Parámetros inválidos: microId, lat, lng requeridos' };
      if (callback) callback(err);
      else socket.emit('eta:response', err);
      return;
    }
    if (!connection.canFollow(microId)) {
      const err = { error: 'Micro fuera del seguimiento autorizado' };
      if (callback) callback(err);
      else socket.emit('eta:response', err);
      return;
    }
    try {
      const eta = calculateETA(microId, lat, lng);
      if (callback) callback(null, eta);
      else socket.emit('eta:response', eta);
    } catch (e) {
      const err = { error: e.message };
      if (callback) callback(err);
      else socket.emit('eta:response', err);
    }
  });
}
