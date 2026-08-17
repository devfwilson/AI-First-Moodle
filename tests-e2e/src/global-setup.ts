import { clearDemoState, tryReadSeed } from './config';
import { runSeed } from './run-seed';

/**
 * Playwright globalSetup: siembra si falta .runtime/seed.json.
 *
 * NO hay globalTeardown que borre: la suite deja el entorno vivo para la
 * verificación humana. La limpieza es un comando aparte (`npm run teardown`).
 */
async function globalSetup(): Promise<void> {
  // El estado que el spec del demo se pasa entre tests es de una sola corrida.
  clearDemoState();

  const existing = tryReadSeed();
  if (existing?.ok) {
    console.log(`[globalSetup] Reutilizando el entorno sembrado (curso ${existing.course.shortname}).`);
    return;
  }
  console.log('[globalSetup] No hay seed.json — sembrando entorno…');
  await runSeed();
}

export default globalSetup;
