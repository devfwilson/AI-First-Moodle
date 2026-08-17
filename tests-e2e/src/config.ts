import fs from 'node:fs';
import path from 'node:path';
import dotenv from 'dotenv';

const rootDir = path.resolve(__dirname, '..');
const repoRoot = path.resolve(rootDir, '..');

dotenv.config({ path: path.join(repoRoot, '.env') });
dotenv.config({ path: path.join(rootDir, '.env') });

/** Una ranura del examen: fija (traída del banco) o aleatoria. */
export type SeedSlot = {
  slot: number;
  kind: 'bank' | 'random';
  qtype: string;
  name: string;
  maxmark: number;
};

/** Respuestas correctas que el seeder publica para que el spec no las repita. */
export type SeedAnswers = {
  multichoice: string;
  shortanswer: string;
  numerical: string;
  truefalse: string;
  match: Array<{ text: string; answer: string }>;
};

/**
 * Lo que el seeder deja en .runtime/seed.json.
 *
 * No hay tag por corrida: los nombres son fijos (ver php/names.php), así que
 * cada corrida reemplaza a la anterior en vez de acumular cursos y usuarios.
 */
export type SeedData = {
  ok: boolean;
  createdAt: string;
  moodleUrl: string;
  timelimitSeconds: number;
  gracePeriodSeconds: number;
  /**
   * Margen de cortesía de quizaccess_gracepenalty: entregar dentro de él NO
   * penaliza, por diseño. La suite tiene que superarlo para que la entrega
   * cuente como tardía; si no, el test verde no probaría nada.
   */
  toleranceSeconds: number;
  gemini: { configured: boolean; willSkipLiveCall: boolean; source?: string };
  /**
   * Contrato de las opciones de revisión, común a los dos exámenes: el alumno
   * ve su calificación y puede revisar, pero NO cuál era la respuesta correcta.
   */
  review: {
    marks: boolean;
    correctness: boolean;
    rightAnswer: boolean;
    generalFeedback: boolean;
  };
  course: { id: number; shortname: string; fullname: string; url: string };
  teacher: { id: number; username: string; password: string; fullname: string };
  student: { id: number; username: string; password: string; fullname: string };
  demoQuiz: {
    id: number;
    cmid: number;
    name: string;
    url: string;
    attemptsAllowed: number;
    gradeMethod: number;
    overdueHandling: string;
    /** Ítem del libro de notas: lo necesita la anulación de nota (flujo 11). */
    gradeItemId: number | null;
    questions: string[];
    /** Ranura de la pregunta de ensayo dentro del examen (TF = 1, ensayo = 2). */
    essaySlot: number;
  };
  /**
   * Examen restringido: contraseña + ventana de fechas (flujo 12), preguntas
   * del banco más una ranura ALEATORIA (flujo 3), y sin ensayo, para que se
   * autocalifique entero y la nota esperada sea exacta (flujo 9).
   *
   * El seeder publica aquí las respuestas correctas y la nota esperada. Así el
   * spec no lleva números mágicos: si mañana el seeder cambia una pregunta, la
   * prueba se adapta sola en vez de fallar por desincronización.
   */
  passwordQuiz: {
    id: number;
    cmid: number;
    name: string;
    url: string;
    password: string;
    attemptsAllowed: number;
    timeOpen: number;
    timeClose: number;
    opensAt: string;
    closesAt: string;
    /** ¿Hoy cae dentro de la ventana? Si no, los specs que entran se saltan. */
    openNow: boolean;
    slots: SeedSlot[];
    randomCategory: string;
    answers: SeedAnswers;
    expectedRawScore: number;
    expectedFinalGrade: number;
  };
  questionBank: Array<{ id: number; qtype: string; name: string }>;
  audit: {
    pgAdmin: string;
    pgAdminUser: string;
    pgAdminPass: string;
    webhookReceiver: string;
    tables: string[];
  };
};

/**
 * Fotografía del estado real en base de datos (php/inspect.php).
 *
 * Existe para que los asserts hablen de hechos y no de píxeles: "el intento
 * quedó en finished con sumgrades 5" es verificable; "la tabla es visible" no
 * distingue una tabla llena de una vacía.
 */
export type InspectData = {
  ok: boolean;
  reason?: string;
  generatedAt: string;
  course: { id: number; shortname: string; fullname: string };
  quizzes: Array<{
    id: number;
    cmid: number | null;
    name: string;
    timeLimit: number;
    timeOpen: number;
    timeClose: number;
    attemptsAllowed: number;
    gradeMethod: number;
    overdueHandling: string;
    preferredBehaviour: string;
    questionsPerPage: number;
    sumGrades: number | null;
    grade: number;
    hasPassword: boolean;
    review: Record<string, Record<string, boolean>>;
    slots: Array<{
      slot: number;
      page: number;
      maxMark: number;
      kind: 'random' | 'question';
      qtype: string | null;
      name: string | null;
    }>;
    gracePenalty: {
      enabled: boolean;
      gracePeriod: number;
      penaltyPercent: number;
      penaltyMode: string;
      maxPenalty: number;
    } | null;
  }>;
  attempts: Array<{
    id: number;
    quizId: number;
    quizName: string | null;
    userId: number;
    username: string | null;
    attemptNumber: number;
    state: string;
    preview: boolean;
    timeStart: number;
    timeFinish: number;
    durationSeconds: number | null;
    sumGrades: number | null;
    flaggedSlots: number[];
    needsGrading: number[];
    focusLosses: number;
    webhookLogs: Array<{ status: string; httpCode: number; at: number }>;
    penalty: {
      secondsLate: number;
      penaltyPercent: number;
      rawSumGrades: number | null;
      penalizedSumGrades: number | null;
      appliedAt: number;
      applied: boolean;
    } | null;
  }>;
  quizGrades: Array<{ quizId: number; quizName: string | null; username: string | null; grade: number }>;
  gradeGrades: Array<{
    gradeItemId: number;
    quizId: number | null;
    quizName: string | null;
    username: string | null;
    rawGrade: number | null;
    finalGrade: number | null;
    overridden: number;
    excluded: number;
  }>;
  overrides: Array<{
    id: number;
    quizId: number;
    quizName: string | null;
    username: string | null;
    groupId: number | null;
    attempts: number | null;
    timeLimit: number | null;
    timeOpen: number | null;
    timeClose: number | null;
    hasPassword: boolean;
  }>;
  settings: {
    local_quiz_tools: Record<string, unknown> & {
      geminiApiKeySet: boolean;
      geminiApiKeyLength: number;
      geminiApiKeyTail: string | null;
    };
    quizaccess_gracepenalty: Record<string, unknown>;
  };
};

export function getConfig() {
  return {
    moodleUrl: process.env.MOODLE_URL ?? 'http://localhost:8080',
    adminUser: process.env.MOODLE_ADMIN_USER ?? 'admin',
    adminPassword: process.env.MOODLE_ADMIN_PASSWORD ?? 'Admin*2026',
    webhookUrl: process.env.WEBHOOK_URL ?? 'http://localhost:3000',
    composeDir: path.resolve(rootDir, process.env.COMPOSE_PROJECT_DIR ?? '..'),
    timeLimitSeconds: Number(process.env.QUIZ_TIME_LIMIT_SECONDS ?? 45),
    gracePeriodSeconds: Number(process.env.QUIZ_GRACE_PERIOD_SECONDS ?? 60),
    webhookPollIntervalMs: Number(process.env.WEBHOOK_POLL_INTERVAL_MS ?? 5000),
    webhookPollTimeoutMs: Number(process.env.WEBHOOK_POLL_TIMEOUT_MS ?? 60000),
    geminiApiKey: (process.env.API_KEY_GEMINI ?? '').trim(),
    runtimeDir: path.join(rootDir, '.runtime'),
    seedPath: path.join(rootDir, '.runtime', 'seed.json'),
  };
}

export function ensureRuntimeDir(): string {
  const { runtimeDir } = getConfig();
  fs.mkdirSync(runtimeDir, { recursive: true });
  return runtimeDir;
}

export function writeSeed(data: SeedData): void {
  ensureRuntimeDir();
  fs.writeFileSync(getConfig().seedPath, JSON.stringify(data, null, 2), 'utf8');
}

export function readSeed(): SeedData {
  const { seedPath } = getConfig();
  if (!fs.existsSync(seedPath)) {
    throw new Error(`No hay seed.json en ${seedPath}. Ejecutá npm run seed primero.`);
  }
  return JSON.parse(fs.readFileSync(seedPath, 'utf8')) as SeedData;
}

export function tryReadSeed(): SeedData | null {
  try {
    return readSeed();
  } catch {
    return null;
  }
}

export function clearSeedFile(): void {
  const { seedPath } = getConfig();
  if (fs.existsSync(seedPath)) {
    fs.unlinkSync(seedPath);
  }
  clearDemoState();
}

/**
 * Estado que los specs se pasan de un test al siguiente.
 *
 * POR QUÉ EN DISCO Y NO EN UNA VARIABLE DEL MÓDULO: Playwright **descarta el
 * worker y arranca otro en cuanto un test falla**, para que ningún estado
 * contaminado sobreviva. Eso se lleva por delante cualquier variable de módulo,
 * así que un fallo en mitad del spec dejaba a los tests siguientes sin la URL
 * del intento tardío y se saltaban con un motivo que no era el real ("depende
 * del Intento 1", cuando el Intento 1 había pasado). Un fichero en .runtime
 * sobrevive al reinicio y el diagnóstico deja de mentir.
 */
export type DemoState = {
  /** Revisión del intento entregado dentro de la prórroga. */
  lateReviewUrl?: string;
  /** ¿Se llegó a corregir su pregunta de ensayo? */
  essayGraded?: boolean;
  /** Id del intento del alumno en el examen restringido (flujos 3/4/6/9). */
  lockedAttemptId?: number;
};

function demoStatePath(): string {
  return path.join(getConfig().runtimeDir, 'demo-state.json');
}

export function readDemoState(): DemoState {
  try {
    return JSON.parse(fs.readFileSync(demoStatePath(), 'utf8')) as DemoState;
  } catch {
    return {};
  }
}

export function writeDemoState(patch: DemoState): void {
  ensureRuntimeDir();
  fs.writeFileSync(demoStatePath(), JSON.stringify({ ...readDemoState(), ...patch }, null, 2), 'utf8');
}

export function clearDemoState(): void {
  const file = demoStatePath();
  if (fs.existsSync(file)) {
    fs.unlinkSync(file);
  }
}
