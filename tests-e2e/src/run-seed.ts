import { clearSeedFile, getConfig, writeSeed, type SeedData } from './config';
import {
  ensureMoodleDataPerms,
  parseJsonFromStdout,
  restartComposeService,
  runMoodlePhp,
} from './moodle-cli';
import { printSeedReport, printTeardownReport } from './report';
import { countWebhookDeliveries, purgeWebhookDeliveries } from './webhook';

/** Servicio de docker-compose que recibe los webhooks del Cambio 3. */
const WEBHOOK_SERVICE = 'webhook-receiver';

/**
 * Siembra el entorno: 1 curso, 2 usuarios, 5 exámenes y su banco.
 * El propio seed.php hace teardown antes, así que es idempotente.
 *
 * La bitácora del seeder sale EN VIVO por STDERR (streamStderr), así que se ve
 * lo que va creando mientras lo crea; el JSON del resultado viene por STDOUT.
 */
export async function runSeed(): Promise<SeedData> {
  const cfg = getConfig();
  ensureMoodleDataPerms();

  const env: Record<string, string> = {};
  if (cfg.geminiApiKey) {
    env.API_KEY_GEMINI = cfg.geminiApiKey;
  }

  const result = runMoodlePhp(
    'seed.php',
    [`--timelimit=${cfg.timeLimitSeconds}`, `--grace=${cfg.gracePeriodSeconds}`],
    env,
    { streamStderr: true },
  );

  if (result.status !== 0) {
    throw new Error(
      `seed.php falló (exit ${result.status}). La bitácora de arriba dice en qué paso.\n` +
        `STDOUT:\n${result.stdout}`,
    );
  }

  const seed = parseJsonFromStdout<SeedData>(result.stdout);
  writeSeed(seed);
  printSeedReport(seed);
  return seed;
}

/**
 * Borra todo lo que sembró el seeder, incluidos los registros de la BD.
 * Se ejecuta APARTE de la suite: cuando la revisión humana ya terminó.
 */
export async function runTeardown(): Promise<void> {
  const result = runMoodlePhp('teardown.php', [], {}, { streamStderr: true });
  if (result.status !== 0) {
    throw new Error(
      `teardown.php falló (exit ${result.status}). La bitácora de arriba dice en qué paso.\n` +
        `STDOUT:\n${result.stdout}`,
    );
  }

  const summary = parseJsonFromStdout<{ ok: boolean; summary: Record<string, number | boolean> }>(
    result.stdout,
  );

  clearSeedFile();
  printTeardownReport(summary.summary, await purgeReceiver());
}

/**
 * Deja el receptor de webhooks sin entregas.
 *
 * Primero se intenta el endpoint DELETE /deliveries. Si el contenedor que está
 * corriendo es anterior a ese endpoint —el caso normal justo después de tocar
 * el receptor, porque Node no recarga solo— se reinicia el servicio: su
 * historial vive en memoria, así que arrancar de nuevo lo deja en cero.
 *
 * Sin este segundo camino el teardown decía "receptor no disponible" y seguía
 * adelante, y las entregas de corridas viejas se acumulaban en
 * http://localhost:3000/deliveries mientras el resumen daba todo por limpio.
 *
 * @returns cuántas entregas había, o null si el receptor no responde.
 */
async function purgeReceiver(): Promise<number | null> {
  const purged = await purgeWebhookDeliveries();
  if (purged !== null) {
    return purged;
  }

  const before = await countWebhookDeliveries();
  if (before === null) {
    // El receptor no está levantado: no hay nada que vaciar.
    return null;
  }

  console.log(
    `[teardown] El receptor no admite DELETE /deliveries (imagen antigua): reiniciando ${WEBHOOK_SERVICE}…`,
  );
  const result = restartComposeService(WEBHOOK_SERVICE);
  if (result.status !== 0) {
    console.warn('[teardown] No se pudo reiniciar el receptor:', result.stderr || result.stdout);
    return null;
  }

  // Darle margen a Express para volver a escuchar antes de comprobar.
  for (let i = 0; i < 10; i++) {
    await new Promise((r) => setTimeout(r, 1000));
    const after = await countWebhookDeliveries();
    if (after === 0) {
      return before;
    }
  }

  console.warn('[teardown] El receptor no volvió a responder tras el reinicio.');
  return null;
}

if (require.main === module) {
  runSeed().catch((err) => {
    console.error(err);
    process.exit(1);
  });
}
