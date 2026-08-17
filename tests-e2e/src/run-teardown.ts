import { runTeardown } from './run-seed';

/**
 * Comando independiente: `npm run teardown`.
 *
 * No depende de .runtime/seed.json — los nombres son fijos, así que limpia
 * igual aunque el fichero se haya perdido o la suite haya reventado a medias.
 */
runTeardown().catch((err) => {
  console.error(err);
  process.exit(1);
});
