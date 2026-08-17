/**
 * Receptor del webhook de resultados de examen (Cambio 3).
 *
 * Contrato con local_quiz_tools:
 *   POST /webhook   Content-Type: application/json
 *   -> 200 OK  = entregado. La adhoc task lo registra como 'success' y termina.
 *   -> 5xx     = fallo transitorio. La tarea lanza excepcion y Moodle reintenta.
 *   -> 4xx     = fallo permanente. Se registra y NO se reintenta.
 *
 * Ademas del endpoint que pide el enunciado, el servicio expone rutas pensadas
 * para PROBAR el Cambio 3 sin tocar codigo:
 *   GET  /health        healthcheck de docker-compose
 *   GET  /deliveries    ultimos payloads recibidos, en JSON (inspeccion rapida)
 *   POST /webhook/fail  devuelve SIEMPRE 503 -> forzar el camino de reintento
 *
 * @license GPL-3.0-or-later
 */

'use strict';

const express = require('express');

const app = express();

const PORT = Number.parseInt(process.env.PORT ?? '3000', 10);
const HOST = process.env.HOST ?? '0.0.0.0';
const MAX_HISTORY = Number.parseInt(process.env.MAX_HISTORY ?? '100', 10);

// Moodle envia el cuerpo como application/json. El limite protege al receptor
// de un POST enorme; por encima, express responde 413 (4xx = no reintentable,
// que es lo correcto: reenviar el mismo payload gigante no lo va a arreglar).
app.use(express.json({ limit: '1mb' }));

/**
 * Historial en memoria de las entregas recibidas.
 * A proposito NO se persiste: la fuente de verdad de la auditoria es la tabla
 * local_quiz_tools_wh_logs del lado de Moodle. Esto es solo para inspeccionar.
 * @type {Array<object>}
 */
const deliveries = [];

/**
 * Guarda una entrega en el historial acotado.
 * @param {object} entry
 */
function remember(entry) {
  deliveries.unshift(entry);
  if (deliveries.length > MAX_HISTORY) {
    deliveries.length = MAX_HISTORY;
  }
}

/**
 * Resumen de una linea para el log de consola.
 * @param {object} payload
 * @returns {string}
 */
function summarize(payload) {
  const student = payload?.student?.fullname ?? '?';
  const quiz = payload?.quiz?.name ?? '?';
  const attemptGrade = payload?.attempt?.grade ?? null;
  const finalGrade = payload?.finalgrade ?? null;

  return `${student} | ${quiz} | intento: ${attemptGrade} | final: ${finalGrade}`;
}

// ---------------------------------------------------------------------------
// Endpoint principal.
// ---------------------------------------------------------------------------
app.post('/webhook', (req, res) => {
  const receivedAt = new Date().toISOString();
  const attemptId = req.get('X-Moodle-Attempt-Id') ?? req.body?.attempt?.id ?? null;

  // El requisito es imprimir el payload recibido para poder validarlo.
  console.log('─'.repeat(72));
  console.log(`[${receivedAt}] POST /webhook  attempt=${attemptId}`);
  console.log(summarize(req.body));
  console.log(JSON.stringify(req.body, null, 2));

  remember({ receivedAt, attemptId, payload: req.body });

  res.status(200).json({
    ok: true,
    received: true,
    attemptId,
    receivedAt,
  });
});

// ---------------------------------------------------------------------------
// Endpoint de fallo controlado: sirve para demostrar el reintento automatico
// sin tener que apagar el contenedor.
// ---------------------------------------------------------------------------
app.post('/webhook/fail', (req, res) => {
  const receivedAt = new Date().toISOString();
  const attemptId = req.get('X-Moodle-Attempt-Id') ?? req.body?.attempt?.id ?? null;

  console.warn(`[${receivedAt}] POST /webhook/fail  attempt=${attemptId} -> respondiendo 503 a proposito`);

  res.status(503).json({
    ok: false,
    error: 'Fallo simulado para ejercitar el reintento de la adhoc task',
  });
});

// ---------------------------------------------------------------------------
// Utilidades de inspeccion.
// ---------------------------------------------------------------------------
app.get('/health', (req, res) => {
  res.status(200).json({ status: 'ok', uptime: process.uptime(), deliveries: deliveries.length });
});

app.get('/deliveries', (req, res) => {
  res.status(200).json({ count: deliveries.length, deliveries });
});

// El teardown de la suite E2E llama aqui para dejar el receptor en cero, igual
// que deja la BD de Moodle. El historial es en memoria: basta vaciarlo.
app.delete('/deliveries', (req, res) => {
  const purged = deliveries.length;
  deliveries.length = 0;
  console.log(`[${new Date().toISOString()}] DELETE /deliveries -> ${purged} entregas descartadas`);
  res.status(200).json({ ok: true, purged });
});

app.get('/', (req, res) => {
  res.status(200).type('text/plain').send(
    [
      'Moodle webhook receiver (local_quiz_tools - Cambio 3)',
      '',
      'POST /webhook       recibe el resultado y responde 200 OK',
      'POST /webhook/fail  responde siempre 503 (para probar los reintentos)',
      'GET  /deliveries    ultimos payloads recibidos',
      'DEL  /deliveries    vacia el historial (lo usa npm run teardown)',
      'GET  /health        healthcheck',
    ].join('\n'),
  );
});

// ---------------------------------------------------------------------------
// Manejo de errores: un JSON mal formado no debe tumbar el proceso.
// La firma de 4 argumentos es lo que hace que express lo trate como
// error-handling middleware; no se puede acortar aunque `next` no se use.
// ---------------------------------------------------------------------------
// eslint-disable-next-line no-unused-vars
app.use((err, req, res, next) => {
  console.error('[error]', err.message);

  // 400: el payload es invalido. Que Moodle NO lo reintente es lo correcto,
  // reenviar el mismo JSON roto daria siempre el mismo resultado.
  res.status(400).json({ ok: false, error: err.message });
});

const server = app.listen(PORT, HOST, () => {
  console.log(`webhook-receiver escuchando en http://${HOST}:${PORT}`);
  console.log('Esperando POST en /webhook ...');
});

// Docker envia SIGTERM al parar el contenedor: cerrar limpio evita que
// compose tenga que matar el proceso a los 10s.
for (const signal of ['SIGTERM', 'SIGINT']) {
  process.on(signal, () => {
    console.log(`\n${signal} recibido, cerrando servidor...`);
    server.close(() => process.exit(0));
  });
}
