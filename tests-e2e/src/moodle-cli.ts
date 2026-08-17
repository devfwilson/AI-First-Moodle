import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { getConfig, type InspectData } from './config';

export type ExecResult = {
  stdout: string;
  stderr: string;
  status: number | null;
};

export type RunOptions = {
  /**
   * Dejar que el STDERR del proceso salga directo a la terminal.
   *
   * Los scripts PHP del entorno escriben su bitácora en STDERR y el JSON en
   * STDOUT. Con esto la bitácora se ve MIENTRAS corre —sembrar tarda casi un
   * minuto— en vez de aparecer de golpe al final. A cambio, `stderr` vuelve
   * vacío en el resultado: ya se imprimió.
   */
  streamStderr?: boolean;
};

/**
 * Runs a command in the compose project directory (Windows + Unix).
 */
export function runCompose(
  args: string[],
  env: Record<string, string> = {},
  options: RunOptions = {},
): ExecResult {
  const { composeDir } = getConfig();
  const result = spawnSync('docker', ['compose', ...args], {
    cwd: composeDir,
    encoding: 'utf8',
    env: { ...process.env, ...env },
    shell: process.platform === 'win32',
    maxBuffer: 20 * 1024 * 1024,
    stdio: options.streamStderr ? ['ignore', 'pipe', 'inherit'] : undefined,
  });

  return {
    stdout: result.stdout ?? '',
    stderr: result.stderr ?? '',
    status: result.status,
  };
}

/**
 * Executes a PHP CLI script mounted at /e2e-php inside the Moodle container.
 */
export function runMoodlePhp(
  scriptRel: string,
  phpArgs: string[],
  env: Record<string, string> = {},
  options: RunOptions = {},
): ExecResult {
  const script = path.posix.join('/e2e-php', scriptRel.replace(/\\/g, '/'));
  return runCompose(
    ['exec', '-T', '-u', 'daemon', 'moodle', 'php', script, ...phpArgs],
    {
      MOODLE_DIRROOT: '/bitnami/moodle',
      HOME: '/tmp',
      ...env,
    },
    options,
  );
}

/**
 * Lee el estado REAL del entorno desde la base de datos (php/inspect.php).
 *
 * Es la contraparte honesta de los asserts de interfaz: la pantalla puede
 * enseñar una tabla vacía y parecer correcta, pero `state = 'finished'` con
 * `sumGrades = 5` sólo lo escribe Moodle si el flujo ocurrió de verdad.
 *
 * Es de solo lectura: llamarlo tantas veces como haga falta no altera nada.
 */
export function runInspect(): InspectData {
  const result = runMoodlePhp('inspect.php', []);
  if (result.status !== 0) {
    throw new Error(
      `inspect.php falló (exit ${result.status})\nSTDOUT:\n${result.stdout}\nSTDERR:\n${result.stderr}`,
    );
  }

  const data = parseJsonFromStdout<InspectData>(result.stdout);
  if (!data.ok) {
    throw new Error(`inspect.php no encontró el entorno: ${data.reason ?? 'motivo desconocido'}`);
  }
  return data;
}

/** Atajo: el intento con ese id, tal y como está ahora en la base de datos. */
export function inspectAttempt(attemptId: number): InspectData['attempts'][number] | undefined {
  return runInspect().attempts.find((a) => a.id === attemptId);
}

/** Atajo: la configuración efectiva de un examen por su id. */
export function inspectQuiz(quizId: number): InspectData['quizzes'][number] | undefined {
  return runInspect().quizzes.find((q) => q.id === quizId);
}

/**
 * Forces one cron pass so adhoc webhook tasks run promptly.
 */
export function runMoodleCron(): ExecResult {
  return runCompose([
    'exec',
    '-T',
    '-u',
    'daemon',
    'moodle',
    'php',
    '/bitnami/moodle/admin/cli/cron.php',
    '--keep-alive=0',
  ]);
}

/**
 * Reinicia un servicio de compose.
 *
 * Lo usa el teardown con el receptor de webhooks: su historial vive en memoria,
 * así que reiniciarlo lo deja en cero aunque la imagen que esté corriendo sea
 * anterior al endpoint DELETE /deliveries.
 *
 * @param service nombre del servicio en docker-compose.yml
 */
export function restartComposeService(service: string): ExecResult {
  return runCompose(['restart', service]);
}

/**
 * Extracts the last JSON object from CLI stdout (scripts may print notices).
 */
export function parseJsonFromStdout<T>(stdout: string): T {
  const trimmed = stdout.trim();
  const start = trimmed.indexOf('{');
  const end = trimmed.lastIndexOf('}');
  if (start === -1 || end === -1 || end < start) {
    throw new Error(`No JSON en stdout:\n${stdout}\n--- stderr may have details ---`);
  }
  return JSON.parse(trimmed.slice(start, end + 1)) as T;
}

/**
 * Bitnami + CLI-as-root can leave moodledata world-writable or root-owned.
 * Moodle then returns 500 ("Invalid permissions…") or drops sessions on login.
 */
export function ensureMoodleDataPerms(): void {
  const result = runCompose([
    'exec',
    '-T',
    '-u',
    'root',
    'moodle',
    'bash',
    '/e2e-php/fix-dataroot-perms.sh',
  ]);
  if (result.status !== 0) {
    console.warn('[moodle-cli] ensureMoodleDataPerms warning:', result.stderr || result.stdout);
  } else if (result.stdout.trim()) {
    console.log('[moodle-cli] dataroot:', result.stdout.trim().split('\n').pop());
  }
}
