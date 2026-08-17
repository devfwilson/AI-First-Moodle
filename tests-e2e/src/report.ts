import type { SeedData } from './config';

const line = (ch = '─', n = 78) => ch.repeat(n);

/**
 * Mapa de cobertura: los 12 flujos del scope contra quién los ejercita.
 *
 * Se imprime al terminar la suite. El motivo es el entregable 4 de la prueba
 * ("reporte de cobertura contra la lista de scope"): en vez de un documento que
 * envejece a la primera refactorización, la propia corrida dice qué cubre y con
 * qué. Si un fichero se renombra y este mapa no, se nota en la siguiente
 * ejecución.
 */
export const SCOPE_COVERAGE: Array<{ n: number; flow: string; where: string }> = [
  { n: 1, flow: 'Crear y configurar examen (timing, intentos, calificación)', where: '01-quiz-setup' },
  { n: 2, flow: 'Banco de preguntas: 6 tipos', where: '01-quiz-setup' },
  { n: 3, flow: 'Añadir preguntas del banco y aleatorias', where: '01-quiz-setup' },
  { n: 4, flow: 'Opciones de revisión (qué ve el alumno y cuándo)', where: '04-student-attempt' },
  { n: 5, flow: 'Vista previa como profesor', where: '01-quiz-setup' },
  { n: 6, flow: 'Alumno: iniciar, responder, navegar, marcar para revisar', where: '04-student-attempt' },
  { n: 7, flow: 'Alumno: límite de tiempo y auto-envío al expirar', where: '00-demo · 05-timer-autosubmit' },
  { n: 8, flow: 'Alumno: enviar el intento', where: '00-demo · 04-student-attempt' },
  { n: 9, flow: 'Calificación automática y visualización del resultado', where: '04-student-attempt' },
  { n: 10, flow: 'Profesor: ver intentos, calificar a mano, recalificar', where: '00-demo · 06-teacher-grading' },
  { n: 11, flow: 'Profesor: anulaciones e informes', where: '08-overrides-reports' },
  { n: 12, flow: 'Restricciones de acceso: contraseña y ventana de fechas', where: '04-student-attempt' },
];

/** Los 4 cambios del mes, que van además de los 12 flujos. */
export const CHANGE_COVERAGE: Array<{ n: number; change: string; where: string }> = [
  { n: 1, change: 'Sugerencia de nota y feedback con IA en el ensayo', where: '00-demo' },
  { n: 2, change: 'Señal de integridad por pérdida de foco', where: '00-demo' },
  { n: 3, change: 'Notificación del resultado a un sistema externo', where: '00-demo (receptor + wh_logs)' },
  { n: 4, change: 'Penalización por entrega en el período de gracia', where: '00-demo · 06 (tras recalificar)' },
];

export function printSeedReport(seed: SeedData, title = 'ENTORNO E2E SEMBRADO'): void {
  const locked = seed.passwordQuiz;
  const randomSlot = locked.slots.find((s) => s.kind === 'random');

  const rows: Array<[string, string]> = [
    ['Curso', `${seed.course.fullname} (${seed.course.shortname}, id=${seed.course.id})`],
    ['URL curso', seed.course.url],
    ['Profesor', `${seed.teacher.username} / ${seed.teacher.password}`],
    ['Estudiante', `${seed.student.username} / ${seed.student.password}`],
    ['Gemini', seed.gemini.configured
      ? `configurado (${seed.gemini.source ?? 'origen desconocido'})`
      : 'SIN KEY → skip blando del live call'],
    ['Banco (flujo 2)', seed.questionBank.map((q) => q.qtype).join(', ')],
    ['Revisión', 'nota y revisión visibles · respuesta correcta OCULTA'],
  ];

  console.log('');
  console.log(line('═'));
  console.log(`  ${title}`);
  console.log(line('═'));
  for (const [k, v] of rows) {
    console.log(`  ${k.padEnd(18)} ${v}`);
  }

  console.log(line());
  console.log('  Exámenes creados:');
  console.log(`  1. ${seed.demoQuiz.name}`);
  console.log(`     ${seed.demoQuiz.url}`);
  console.log(`     Límite ${seed.timelimitSeconds}s · prórroga ${seed.gracePeriodSeconds}s ` +
    `(cortesía ${seed.toleranceSeconds}s) · ${seed.demoQuiz.attemptsAllowed} intentos · con ENSAYO`);
  console.log(`  2. ${locked.name}`);
  console.log(`     ${locked.url}`);
  console.log(`     Contraseña "${locked.password}" · ventana ${locked.opensAt} → ${locked.closesAt}` +
    `${locked.openNow ? '' : '  ⚠ HOY ESTÁ FUERA DE ESA VENTANA'}`);
  console.log(`     Sin límite · ${locked.attemptsAllowed} intentos · ${locked.slots.length} ranuras ` +
    `(${randomSlot ? '1 ALEATORIA de ' + locked.randomCategory : 'sin aleatoria'}) · nota esperada ${locked.expectedFinalGrade}`);

  console.log(line());
  console.log('  Auditoría manual:');
  console.log(`  • Moodle:   ${seed.moodleUrl}`);
  console.log(`  • pgAdmin:  ${seed.audit.pgAdmin}  (${seed.audit.pgAdminUser} / ${seed.audit.pgAdminPass})`);
  console.log(`  • Webhooks: ${seed.audit.webhookReceiver}`);
  console.log('  Tablas: ' + seed.audit.tables.join(', '));
  console.log(line('═'));
  console.log('');
}

/**
 * Tabla de cobertura contra el scope, impresa al terminar la suite.
 */
export function printCoverageMap(): void {
  console.log('');
  console.log(line('═'));
  console.log('  COBERTURA DEL SCOPE (12 flujos + los 4 cambios del mes)');
  console.log(line('═'));
  for (const row of SCOPE_COVERAGE) {
    console.log(`  ${String(row.n).padStart(2)}. ${row.flow.padEnd(52)} → ${row.where}`);
  }
  console.log(line());
  for (const row of CHANGE_COVERAGE) {
    console.log(`  C${row.n}. ${row.change.padEnd(52)} → ${row.where}`);
  }
  console.log(line());
  console.log('  Cada prueba afirma sobre el estado real en base de datos (php/inspect.php),');
  console.log('  no solo sobre lo que se ve en pantalla.');
  console.log(line('═'));
}

export function printSuiteFooter(seed: SeedData): void {
  printCoverageMap();

  console.log('');
  console.log(line('═'));
  console.log('  SUITE TERMINADA — el entorno SIGUE EN PIE para la verificación humana');
  console.log(line('═'));
  console.log(`  Profesor:    ${seed.teacher.username} / ${seed.teacher.password}`);
  console.log(`  Estudiante:  ${seed.student.username} / ${seed.student.password}`);
  console.log(`  Moodle:      ${seed.moodleUrl}`);
  console.log(`  Examen 1:    ${seed.demoQuiz.url}   (${seed.demoQuiz.name})`);
  console.log(`  Examen 2:    ${seed.passwordQuiz.url}   (${seed.passwordQuiz.name}, clave ${seed.passwordQuiz.password})`);
  console.log('');
  console.log('  Qué comprobar a mano (los minutos que la automatización no sustituye):');
  console.log('  1. Profesor → informe de intentos: Intento 1 marcado por pérdida de foco (>3).');
  console.log('  2. Profesor → calificación manual del ensayo: la sugerencia de IA es RAZONABLE,');
  console.log('     no solo "existe". Eso es criterio humano y no se automatiza.');
  console.log('  3. Estudiante → Intento 1 con penalización del 10% por entregar en prórroga.');
  console.log('  4. Auto-envío con el navegador cerrado: empezá un intento en el Examen Demo,');
  console.log('     cerrá la pestaña y comprobá que el cron lo entrega al vencer la prórroga.');
  console.log('  5. pgAdmin → mdl_local_quiz_tools_focus, mdl_local_quiz_tools_wh_logs,');
  console.log(`     mdl_quizaccess_gracepenalty_att. Webhooks: ${seed.audit.webhookReceiver}`);
  console.log('');
  console.log('  Cuando termines de revisar:  npm run teardown');
  console.log(line('═'));
  console.log('');
}

export function printTeardownReport(
  summary: Record<string, number | boolean>,
  webhooksPurged: number | null,
): void {
  const labels: Record<string, string> = {
    coursesDeleted: 'Cursos borrados',
    usersDeleted: 'Usuarios borrados',
    quizzesDeleted: 'Exámenes borrados',
    questionsDeleted: 'Preguntas borradas',
    attemptsDeleted: 'Intentos borrados',
    overridesDeleted: 'Anulaciones del examen',
    gradeRowsDeleted: 'Filas del libro de notas',
    focusRowsDeleted: 'Filas focus (Cambio 2)',
    webhookRowsDeleted: 'Filas wh_logs (Cambio 3)',
    penaltyRowsDeleted: 'Filas gracepenalty (Cambio 4)',
    penaltyAttRowsDeleted: 'Filas gracepenalty_att',
    orphanRowsDeleted: 'Filas huérfanas',
    configReverted: 'Config revertida',
  };

  console.log('');
  console.log(line('═'));
  console.log('  TEARDOWN COMPLETO — la instancia queda como antes de sembrar');
  console.log(line('═'));
  for (const [key, label] of Object.entries(labels)) {
    if (key in summary) {
      const value = summary[key];
      console.log(`  ${label.padEnd(28)} ${typeof value === 'boolean' ? (value ? 'sí' : 'no') : value}`);
    }
  }
  console.log(
    `  ${'Entregas del receptor'.padEnd(28)} ${
      webhooksPurged === null
        ? 'NO VACIADAS — receptor sin responder (¿docker compose up -d webhook-receiver?)'
        : `${webhooksPurged} vaciadas`
    }`,
  );
  console.log(`  ${'seed.json'.padEnd(28)} borrado`);
  console.log(line());
  console.log('  Lo que NO se toca, a propósito: la API key que escribe el arranque de Docker,');
  console.log('  los plugins instalados y cualquier usuario o curso sin la marca del seeder.');
  console.log(line('═'));
  console.log('');
}
