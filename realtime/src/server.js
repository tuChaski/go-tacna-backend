import express from 'express';
import { createServer } from 'http';
import { Server } from 'socket.io';
import cors from 'cors';
import { env } from './config/env.js';
import gpsRouter from './handlers/gps.js';
import { passengerHandler, createPassengerTracker } from './handlers/passenger.js';
import { registerAdminNamespace } from './handlers/admin.js';
import { authMiddleware } from './middleware/auth.js';
import { trackingRateLimit } from './middleware/rateLimit.js';
import { startOfflineChecker } from './services/fleetState.js';
import { startFleetRecovery } from './services/fleetRecovery.js';

const app = express();
const httpServer = createServer(app);
const io = new Server(httpServer, {
  cors: { origin: env.corsOrigin }
});
io.passengerTracking = createPassengerTracker(undefined, env.adminRecheckMs);

app.use(cors({ origin: env.corsOrigin }));
app.use(express.json());

app.get('/health', (req, res) => res.json({ status: 'ok' }));

app.use('/tracking', authMiddleware, trackingRateLimit, (req, res, next) => {
  req.io = io;
  next();
}, gpsRouter);

io.on('connection', (socket) => {
  passengerHandler(socket, io);
});
registerAdminNamespace(io, undefined, env.adminRecheckMs);

await startFleetRecovery();
startOfflineChecker(io, env.offlineAfterMs);

httpServer.listen(env.port, () => {
  console.log(`Realtime server on port ${env.port}`);
});
