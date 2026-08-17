import { tryReadSeed } from './config';
import { printSuiteFooter } from './report';

/**
 * Playwright globalTeardown — pero aquí NO borra nada.
 *
 * La suite y la limpieza son dos comandos distintos a propósito: al terminar
 * `npm test` el entorno sigue en pie para poder entrar como profesor1 o
 * estudiante1 y comprobar a mano lo que las pruebas afirman. Este hook solo
 * imprime las credenciales y el guion de verificación.
 *
 * Para borrarlo todo (BD incluida): `npm run teardown`.
 */
async function globalReport(): Promise<void> {
  const seed = tryReadSeed();
  if (seed) {
    printSuiteFooter(seed);
  }
}

export default globalReport;
