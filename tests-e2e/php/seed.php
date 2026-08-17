<?php
// This file is part of the Moodle QA technical test (Phase 5 E2E).
//
// Seeder CLI. Crea EXACTAMENTE:
//
//   · 1 curso     (QA-EXAMENES)
//   · 2 usuarios  (profesor1 / estudiante1)
//   · 2 exámenes  (ver php/names.php)
//   · 11 preguntas (los 6 tipos del flujo 2 + las del examen restringido)
//
// Todo lo que crea está declarado en names.php y el teardown borra exactamente
// eso. Idempotente: empieza por un teardown total, así dos corridas seguidas no
// acumulan cursos ni usuarios.
//
// SALIDA: el JSON va a STDOUT (lo consume run-seed.ts). La bitácora legible va
// a STDERR, para que se pueda leer en vivo sin romper el JSON. Son dos canales
// distintos a propósito: mezclarlos obliga a parsear con heurísticas y basta
// una llave en un mensaje para tumbar el arranque de la suite.
//
// Uso (dentro del contenedor de Moodle):
//   php /e2e-php/seed.php [--timelimit=45] [--grace=60]
//
// Entorno:
//   API_KEY_GEMINI  opcional; se inyecta en local_quiz_tools si Moodle no la tiene
//   MOODLE_DIRROOT  opcional (por defecto /bitnami/moodle)

define('CLI_SCRIPT', true);

$candidates = [
    getenv('MOODLE_DIRROOT') ? rtrim((string) getenv('MOODLE_DIRROOT'), '/') . '/config.php' : null,
    '/bitnami/moodle/config.php',
];
$config = null;
foreach ($candidates as $candidate) {
    if ($candidate && is_readable($candidate)) {
        $config = $candidate;
        break;
    }
}
if ($config === null) {
    fwrite(STDERR, "No se encontró config.php\n");
    exit(1);
}

require($config);
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/moodlelib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/lib/enrollib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/engine/bank.php');
require_once(__DIR__ . '/names.php');
require_once(__DIR__ . '/teardown_lib.php');

// Contenedor sin MTA: evitar fatales de email_to_user al crear/enrolar usuarios.
$CFG->noemailever = true;

list($options, $unrecognized) = cli_get_params(
    [
        'help'      => false,
        'timelimit' => 45,
        'grace'     => 60,
        'password'  => E2E_PASSWORD,
    ],
    ['h' => 'help']
);

if (!empty($options['help'])) {
    echo <<<EOF
Seeder E2E Moodle quiz tools.

Crea 1 curso, 2 usuarios, 2 exámenes y su banco de preguntas.

Options:
  --timelimit=SEC    Límite de tiempo del Examen Demo (default 45).
  --grace=SEC        Prórroga penalizada del Examen Demo (default 60).
  --password=PASS    Contraseña de profesor1 y estudiante1.
  -h, --help

EOF;
    exit(0);
}

$timelimit = max(15, (int) $options['timelimit']);
$grace = max(15, (int) $options['grace']);
$userpass = (string) $options['password'];

$e2estart = microtime(true);
e2e_banner('SEMBRANDO EL ENTORNO E2E');

// delete_course() y delete_user() necesitan un $USER con permisos.
$admin = get_admin();
\core\session\manager::set_user($admin);

// ---------------------------------------------------------------------------
// 0. Borrón y cuenta nueva.
// ---------------------------------------------------------------------------
e2e_step('0/6  Limpieza previa (el seeder es idempotente)');
// Nunca con --legacy: sembrar no puede implicar barridos por patrón.
$previous = e2e_teardown_all(false, false);
if (array_sum(array_map('intval', array_filter($previous, 'is_int'))) === 0) {
    e2e_log('No había nada de una corrida anterior. Empezamos de cero.');
} else {
    e2e_log(sprintf(
        'Restos de una corrida anterior borrados: %d curso(s), %d usuario(s), %d examen(es), %d intento(s).',
        $previous['coursesDeleted'], $previous['usersDeleted'],
        $previous['quizzesDeleted'], $previous['attemptsDeleted']
    ));
}

// Margen de cortesía configurado en el plugin del Cambio 4 (default 5 s).
$tolerance = (int) get_config(E2E_GRACEPENALTY_PLUGIN, 'tolerance');
if ($tolerance <= 0) {
    $tolerance = E2E_GRACEPENALTY_DEFAULT_TOLERANCE;
}

// ---------------------------------------------------------------------------
// 1. Gemini: inyectar key del entorno si Moodle no la tiene.
//
// Camino normal: la key ya está puesta porque docker-compose.yml la pasa desde
// el .env y docker/moodle/init/20-quiz-tools-webhook.sh la escribe al arrancar.
// Este bloque es la red de seguridad para quien corra el seeder contra una
// instancia levantada antes de ese arreglo.
// ---------------------------------------------------------------------------
e2e_step('1/6  Cambio 1 · credenciales de IA');
$seededsettings = [];
$geminiconfigured = false;
$geminisource = 'ninguna';
$currentkey = (string) get_config(E2E_PLUGIN, 'geminiapikey');
$envkey = trim((string) (getenv('API_KEY_GEMINI') ?: ''));

if ($currentkey !== '') {
    $geminisource = 'ya configurada en Moodle (docker-entrypoint)';
} else if ($envkey !== '') {
    set_config('geminiapikey', $envkey, E2E_PLUGIN);
    $seededsettings[] = 'geminiapikey';
    $currentkey = $envkey;
    $geminisource = 'inyectada por el seeder desde API_KEY_GEMINI';
}

if ($currentkey !== '') {
    foreach (['enableaigrading', 'aiautosuggest'] as $setting) {
        if (get_config(E2E_PLUGIN, $setting) === false) {
            $seededsettings[] = $setting;
        }
        set_config($setting, 1, E2E_PLUGIN);
    }
    $geminiconfigured = true;
    e2e_log(sprintf(
        'API key presente (%d caracteres, termina en ...%s) · origen: %s',
        strlen($currentkey), substr($currentkey, -4), $geminisource
    ));
} else {
    e2e_log('SIN API key: el spec del Cambio 1 comprobará el panel pero no la llamada real.');
    e2e_log('  → rellena API_KEY_GEMINI en el .env de la raíz y relanza docker compose.');
}

if ($seededsettings) {
    set_config(E2E_SEEDED_CONFIG_FLAG, implode(',', $seededsettings), E2E_PLUGIN);
    e2e_log('Ajustes que este seeder tendrá que revertir en el teardown: ' . implode(', ', $seededsettings));
}

// ---------------------------------------------------------------------------
// 2. Usuarios
// ---------------------------------------------------------------------------
e2e_step('2/6  Usuarios');
$teacher = e2e_create_user([
    'username'  => E2E_TEACHER_USERNAME,
    'firstname' => 'Profesor',
    'lastname'  => 'QA',
    'email'     => E2E_TEACHER_USERNAME . '@example.com',
    'password'  => $userpass,
]);
e2e_log(sprintf('Profesor   %s / %s  (id=%d)', $teacher->username, $userpass, $teacher->id));

$student = e2e_create_user([
    'username'  => E2E_STUDENT_USERNAME,
    'firstname' => 'Estudiante',
    'lastname'  => 'QA',
    'email'     => E2E_STUDENT_USERNAME . '@example.com',
    'password'  => $userpass,
]);
e2e_log(sprintf('Estudiante %s / %s  (id=%d)', $student->username, $userpass, $student->id));

// ---------------------------------------------------------------------------
// 3. Curso y matrículas
// ---------------------------------------------------------------------------
e2e_step('3/6  Curso y matrículas');
$categoryid = $DB->get_field_select('course_categories', 'id', 'parent = 0', null, IGNORE_MULTIPLE);
if (!$categoryid) {
    $categoryid = 1;
}

$course = create_course((object) [
    'fullname'      => E2E_COURSE_FULLNAME,
    'shortname'     => E2E_COURSE_SHORTNAME,
    'category'      => $categoryid,
    'visible'       => 1,
    'summary'       => 'Curso del entorno de QA automatizado (mod_quiz + los 4 cambios del mes).',
    'summaryformat' => FORMAT_HTML,
    'idnumber'      => E2E_MARKER,
]);
e2e_log(sprintf('Curso "%s" (%s, id=%d) creado con la marca %s.',
    $course->fullname, $course->shortname, $course->id, E2E_MARKER));

$enrol = enrol_get_plugin('manual');
$manual = null;
foreach (enrol_get_instances($course->id, true) as $instance) {
    if ($instance->enrol === 'manual') {
        $manual = $instance;
        break;
    }
}
if (!$manual) {
    $enrolid = $enrol->add_default_instance($course);
    $manual = $DB->get_record('enrol', ['id' => $enrolid], '*', MUST_EXIST);
}
// Silenciar el mensaje de bienvenida (dispara email_to_user aunque noemailever).
$manual->customint4 = 0;
$DB->update_record('enrol', $manual);

$roleteacher = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
$rolestudent = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
$enrol->enrol_user($manual, $teacher->id, $roleteacher);
$enrol->enrol_user($manual, $student->id, $rolestudent);
e2e_log('Matriculados: profesor1 como editingteacher, estudiante1 como student.');

// ---------------------------------------------------------------------------
// 4. Examen 1 — Demo (los 4 cambios + flujos 1, 5, 8, 9, 10, 11)
//
// En Moodle 5 el banco de preguntas vive en el contexto del módulo, así que el
// examen se crea ANTES que las preguntas.
// ---------------------------------------------------------------------------
e2e_step('4/6  Examen 1 · ' . E2E_DEMO_QUIZ_NAME);
$demoquiz = e2e_create_quiz($course, [
    'name'               => E2E_DEMO_QUIZ_NAME,
    'intro'              => 'Examen de la demo E2E: foco, prórroga penalizada, webhook y calificación con IA.',
    'timelimit'          => $timelimit,
    'overduehandling'    => 'autosubmit',
    'attempts'           => 3,
    'grademethod'        => QUIZ_GRADEHIGHEST,
    'preferredbehaviour' => 'deferredfeedback',
    'grade'              => 10,
    'navmethod'          => QUIZ_NAVMETHOD_FREE,
    // Todas las preguntas en una sola página. Con el cronómetro corriendo, cada
    // cambio de página es un viaje al servidor que se come segundos de examen:
    // el alumno de la demo tiene 45 s para responder y cruzar el límite a
    // propósito, y no puede gastarlos navegando.
    'questionsperpage'   => 0,
]);
e2e_log(sprintf('Creado (id=%d). Límite %ds · 3 intentos · nota más alta · auto-envío al vencer.',
    $demoquiz->id, $timelimit));

$democm = get_coursemodule_from_instance('quiz', $demoquiz->id, $course->id, false, MUST_EXIST);
$democontext = context_module::instance($democm->id);
$democategory = question_get_default_category($democontext->id, true);
if (!$democategory) {
    cli_error('No se pudo crear la categoría por defecto del banco del Examen Demo');
}

// Banco: los 6 tipos del flujo 2 del scope.
$names = e2e_question_names();
$questions = [];
$questions['truefalse'] = e2e_save_truefalse($democategory, $names['truefalse'],
    '¿La Tierra orbita alrededor del Sol?', true, 5.0);
$questions['essay'] = e2e_save_essay($democategory, $names['essay'],
    'Explica en 2–3 oraciones qué es un algoritmo. Menciona entrada, proceso y salida.', 5.0);
$questions['multichoice'] = e2e_save_multichoice($democategory, $names['multichoice'],
    '¿Cuál es un lenguaje tipado estáticamente?',
    ['Python', 'JavaScript', 'TypeScript', 'Ruby'], 2, 1.0);
$questions['shortanswer'] = e2e_save_shortanswer($democategory, $names['shortanswer'],
    '¿Capital de Francia?', 'París', 1.0);
$questions['numerical'] = e2e_save_numerical($democategory, $names['numerical'],
    '¿Cuánto es 2 + 2?', 4, 1.0);
$questions['match'] = e2e_save_match($democategory, $names['match'], e2e_match_pairs(), 1.0);
e2e_log('Banco del flujo 2 con los 6 tipos: ' . implode(', ', array_keys($questions)) . '.');

// Al examen van tres tipos, con el ensayo en la ranura 2 (lo necesita el
// Cambio 1 y la corrección manual del flujo 10).
quiz_add_quiz_question($questions['truefalse']->id, $demoquiz, 0, 5.0);
quiz_add_quiz_question($questions['essay']->id, $demoquiz, 0, 5.0);
quiz_add_quiz_question($questions['multichoice']->id, $demoquiz, 0, 1.0);
quiz_update_sumgrades($demoquiz);
$demoquiz = $DB->get_record('quiz', ['id' => $demoquiz->id], '*', MUST_EXIST);
e2e_log(sprintf('Ranuras: 1 = %s (V/F), 2 = %s (ENSAYO), 3 = %s (opción múltiple).',
    $names['truefalse'], $names['essay'], $names['multichoice']));

// Cambio 4: prórroga con penalización del 10%.
e2e_enable_gracepenalty($demoquiz->id, $grace, 10.0);
e2e_log(sprintf('Cambio 4 activado: prórroga de %ds con penalización del 10%% (cortesía %ds sin penalizar).',
    $grace, $tolerance));

$demogradeitemid = e2e_grade_item_id($course->id, $demoquiz->id);

// ---------------------------------------------------------------------------
// 5. Examen 2 — Restringido por contraseña Y fechas (flujos 3, 4, 6, 8, 9, 12)
//
// Sin ensayo a propósito: así se autocalifica entero y el spec puede afirmar
// la nota EXACTA. Con una pregunta de corrección manual, la nota al entregar
// sería NULL y el assert tendría que aflojarse hasta no probar nada.
// ---------------------------------------------------------------------------
e2e_step('5/6  Examen 2 · ' . E2E_LOCKED_QUIZ_NAME);
list($datesopen, $datesclose) = e2e_dates_window();

$lockedquiz = e2e_create_quiz($course, [
    'name'             => E2E_LOCKED_QUIZ_NAME,
    'intro'            => 'Examen restringido por contraseña y ventana de fechas (flujo 12 del scope).',
    'timelimit'        => 0,
    'attempts'         => 3,
    'grademethod'      => QUIZ_GRADEHIGHEST,
    'grade'            => 10,
    'quizpassword'     => E2E_QUIZ_PASSWORD,
    'timeopen'         => $datesopen,
    'timeclose'        => $datesclose,
    'navmethod'        => QUIZ_NAVMETHOD_FREE,
    // Una pregunta por página: es lo que hace verificable el flujo 6
    // (navegar entre preguntas y marcar para revisar). Aquí no hay cronómetro,
    // así que navegar no cuesta nada.
    'questionsperpage' => 1,
    'shuffleanswers'   => 0,
]);
e2e_log(sprintf('Creado (id=%d). Sin límite de tiempo · 3 intentos · contraseña "%s".',
    $lockedquiz->id, E2E_QUIZ_PASSWORD));
e2e_log(sprintf('Ventana de fechas: %s → %s.',
    userdate($datesopen, '%d/%m/%Y %H:%M'), userdate($datesclose, '%d/%m/%Y %H:%M')));

$now = time();
if ($now < $datesopen || $now > $datesclose) {
    e2e_log('AVISO: hoy queda FUERA de esa ventana, así que el examen está cerrado para el alumno.');
    e2e_log('       Los specs que necesitan entrar se saltarán diciendo exactamente eso.');
}

$lockedcm = get_coursemodule_from_instance('quiz', $lockedquiz->id, $course->id, false, MUST_EXIST);
$lockedcontext = context_module::instance($lockedcm->id);
$lockedcategory = question_get_default_category($lockedcontext->id, true);
if (!$lockedcategory) {
    cli_error('No se pudo crear la categoría por defecto del banco del ' . E2E_LOCKED_QUIZ_NAME);
}

$lockednames = e2e_locked_question_names();
$lockedquestions = [];
$lockedquestions['multichoice'] = e2e_save_multichoice($lockedcategory, $lockednames['multichoice'],
    '¿Cuál de estos lenguajes es de tipado estático?',
    ['Python', 'JavaScript', 'TypeScript', 'Ruby'], 2, 1.0);
$lockedquestions['shortanswer'] = e2e_save_shortanswer($lockedcategory, $lockednames['shortanswer'],
    'Escribe la capital de Francia.', 'París', 1.0);
$lockedquestions['numerical'] = e2e_save_numerical($lockedcategory, $lockednames['numerical'],
    '¿Cuánto es 2 + 2?', 4, 1.0);

$lockedslots = [];
$slotnumber = 0;
foreach (['multichoice', 'shortanswer', 'numerical'] as $qtype) {
    quiz_add_quiz_question($lockedquestions[$qtype]->id, $lockedquiz, 0, 1.0);
    $slotnumber++;
    $lockedslots[] = [
        'slot' => $slotnumber, 'kind' => 'bank', 'qtype' => $qtype,
        'name' => $lockednames[$qtype], 'maxmark' => 1.0,
    ];
}
e2e_log('3 preguntas añadidas DESDE EL BANCO: ' . implode(', ', array_values($lockednames)) . '.');

// Categoría hija sólo para el sorteo, y dos comodines equivalentes dentro.
$randomcategory = e2e_create_child_category(
    $lockedcategory,
    E2E_RANDOM_CATEGORY_NAME,
    'Pozo del que sale la pregunta aleatoria del ' . E2E_LOCKED_QUIZ_NAME . '.'
);
$poolnames = e2e_random_pool_names();
e2e_save_truefalse($randomcategory, $poolnames['agua'],
    '¿El agua hierve a 100 °C a nivel del mar?', true, 1.0);
e2e_save_truefalse($randomcategory, $poolnames['bucle'],
    '¿Un bucle "for" sirve para repetir instrucciones?', true, 1.0);

if (!e2e_add_random_question($lockedquiz, 0, $randomcategory, 1, 1.0)) {
    cli_error(
        'No se pudo añadir la pregunta ALEATORIA al ' . E2E_LOCKED_QUIZ_NAME . ".\n" .
        "El flujo 3 del scope la exige explícitamente, así que el seeder para aquí en vez de\n" .
        "dejar un entorno incompleto que haría fallar el spec por un motivo equivocado."
    );
}
$slotnumber++;
$lockedslots[] = [
    'slot' => $slotnumber, 'kind' => 'random', 'qtype' => 'random',
    'name' => 'Aleatoria (' . E2E_RANDOM_CATEGORY_NAME . ')', 'maxmark' => 1.0,
];

quiz_update_sumgrades($lockedquiz);
$lockedquiz = $DB->get_record('quiz', ['id' => $lockedquiz->id], '*', MUST_EXIST);
e2e_log(sprintf('Ranura %d = pregunta ALEATORIA sorteada de "%s" (%d comodines equivalentes).',
    $slotnumber, E2E_RANDOM_CATEGORY_NAME, count($poolnames)));
e2e_log('Revisión (ambos exámenes): el alumno ve nota y revisión, NO la respuesta correcta.');

// ---------------------------------------------------------------------------
// 6. Salida JSON: la consume run-seed.ts y queda en .runtime/seed.json.
// ---------------------------------------------------------------------------
e2e_step('6/6  Resumen');
$matchpairs = e2e_match_pairs();
$result = [
    'ok' => true,
    'createdAt' => gmdate('c'),
    'moodleUrl' => $CFG->wwwroot,
    'timelimitSeconds' => $timelimit,
    'gracePeriodSeconds' => $grace,
    // Margen de cortesía del Cambio 4: por debajo de él NO se penaliza. La
    // suite lo necesita para cruzar el límite de verdad; si entrega dentro de
    // este margen, la ausencia de penalización es correcta y el test mentiría.
    'toleranceSeconds' => $tolerance,
    'gemini' => [
        'configured' => $geminiconfigured,
        'willSkipLiveCall' => !$geminiconfigured,
        'source' => $geminisource,
    ],
    // Contrato de revisión, común a los dos exámenes. El spec del flujo 4 lo
    // comprueba contra la página real.
    'review' => [
        'marks' => true,
        'correctness' => true,
        'rightAnswer' => false,
        'generalFeedback' => false,
    ],
    'course' => [
        'id' => (int) $course->id,
        'shortname' => $course->shortname,
        'fullname' => $course->fullname,
        'url' => $CFG->wwwroot . '/course/view.php?id=' . $course->id,
    ],
    'teacher' => [
        'id' => (int) $teacher->id,
        'username' => $teacher->username,
        'password' => $userpass,
        'fullname' => 'Profesor QA',
    ],
    'student' => [
        'id' => (int) $student->id,
        'username' => $student->username,
        'password' => $userpass,
        'fullname' => 'Estudiante QA',
    ],
    'demoQuiz' => [
        'id' => (int) $demoquiz->id,
        'cmid' => (int) $democm->id,
        'name' => $demoquiz->name,
        'url' => $CFG->wwwroot . '/mod/quiz/view.php?id=' . $democm->id,
        'attemptsAllowed' => (int) $demoquiz->attempts,
        'gradeMethod' => (int) $demoquiz->grademethod,
        'overdueHandling' => $demoquiz->overduehandling,
        'gradeItemId' => $demogradeitemid,
        'questions' => [$names['truefalse'], $names['essay'], $names['multichoice']],
        // El ensayo va en la segunda ranura. La suite lo necesita para poder
        // abrir su pantalla de calificación manual sin adivinar.
        'essaySlot' => 2,
    ],
    'passwordQuiz' => [
        'id' => (int) $lockedquiz->id,
        'cmid' => (int) $lockedcm->id,
        'name' => $lockedquiz->name,
        'url' => $CFG->wwwroot . '/mod/quiz/view.php?id=' . $lockedcm->id,
        'password' => E2E_QUIZ_PASSWORD,
        'attemptsAllowed' => (int) $lockedquiz->attempts,
        'timeOpen' => (int) $datesopen,
        'timeClose' => (int) $datesclose,
        'opensAt' => userdate($datesopen, '%d/%m/%Y %H:%M'),
        'closesAt' => userdate($datesclose, '%d/%m/%Y %H:%M'),
        'openNow' => ($now >= $datesopen && $now <= $datesclose),
        'slots' => $lockedslots,
        'randomCategory' => E2E_RANDOM_CATEGORY_NAME,
        // Lo que el spec debe contestar. Publicarlo aquí en vez de repetirlo
        // en el spec evita que seeder y prueba se desincronicen en silencio.
        'answers' => [
            'multichoice' => 'TypeScript',
            'shortanswer' => 'París',
            'numerical'   => '4',
            'truefalse'   => 'Verdadero',
            'match'       => $matchpairs,
        ],
        'expectedRawScore' => (float) count($lockedslots),
        'expectedFinalGrade' => (float) $lockedquiz->grade,
    ],
    'questionBank' => array_map(static function ($q) {
        return ['id' => (int) $q->id, 'qtype' => $q->qtype, 'name' => $q->name];
    }, array_values($questions)),
    'audit' => [
        'pgAdmin' => 'http://localhost:5050',
        'pgAdminUser' => 'root@admin.com',
        'pgAdminPass' => 'admin',
        'webhookReceiver' => 'http://localhost:3000/deliveries',
        'tables' => [
            'mdl_local_quiz_tools_focus',
            'mdl_local_quiz_tools_wh_logs',
            'mdl_quizaccess_gracepenalty',
            'mdl_quizaccess_gracepenalty_att',
        ],
    ],
];

$questioncount = count($names) + count($lockednames) + count($poolnames);
e2e_log(sprintf('1 curso · 2 usuarios · 2 exámenes · %d preguntas · %d ranuras en el restringido (1 aleatoria).',
    $questioncount, count($lockedslots)));
e2e_log(sprintf('Tiempo de siembra: %.1f s.', microtime(true) - $e2estart));
e2e_banner('ENTORNO LISTO');

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit(0);

// =============================================================================
// Bitácora (STDERR: no puede contaminar el JSON de STDOUT)
// =============================================================================

/**
 * @param string $msg
 */
function e2e_log(string $msg): void {
    fwrite(STDERR, '  ' . $msg . PHP_EOL);
}

/**
 * @param string $title
 */
function e2e_step(string $title): void {
    fwrite(STDERR, PHP_EOL . '> ' . $title . PHP_EOL);
}

/**
 * @param string $title
 */
function e2e_banner(string $title): void {
    fwrite(STDERR, PHP_EOL . str_repeat('=', 72) . PHP_EOL);
    fwrite(STDERR, '  ' . $title . PHP_EOL);
    fwrite(STDERR, str_repeat('=', 72) . PHP_EOL);
}

// =============================================================================
// Helpers locales
// =============================================================================

/**
 * Las ocho casillas de la matriz de revisión de Moodle.
 *
 * @return string[]
 */
function e2e_review_whats(): array {
    return [
        'attempt', 'correctness', 'maxmarks', 'marks',
        'specificfeedback', 'generalfeedback', 'rightanswer', 'overallfeedback',
    ];
}

/**
 * Bit de la máscara de revisión que corresponde a cada momento.
 *
 * @param string $when
 * @return int
 */
function e2e_review_bit(string $when): int {
    if (class_exists('\mod_quiz\question\display_options')) {
        switch ($when) {
            case 'during':
                return \mod_quiz\question\display_options::DURING;
            case 'immediately':
                return \mod_quiz\question\display_options::IMMEDIATELY_AFTER;
            case 'open':
                return \mod_quiz\question\display_options::LATER_WHILE_OPEN;
            case 'closed':
                return \mod_quiz\question\display_options::AFTER_CLOSE;
        }
    }
    // Respaldo con los valores históricos, por si la clase cambia de sitio.
    $map = ['during' => 0x10000, 'immediately' => 0x01000, 'open' => 0x00100, 'closed' => 0x00010];
    return $map[$when] ?? 0;
}

/**
 * @param array $data
 * @return stdClass
 */
function e2e_create_user(array $data): stdClass {
    global $CFG;
    require_once($CFG->dirroot . '/user/lib.php');

    $user = new stdClass();
    $user->auth = 'manual';
    $user->confirmed = 1;
    $user->mnethostid = $CFG->mnet_localhost_id;
    $user->username = core_text::strtolower($data['username']);
    $user->password = $data['password'];
    $user->firstname = $data['firstname'];
    $user->lastname = $data['lastname'];
    $user->email = $data['email'];
    // La marca de propiedad: es lo que autoriza al teardown a borrarlo.
    // Sin ella, un usuario con este mismo nombre se considera ajeno.
    $user->idnumber = E2E_MARKER;
    $user->lang = 'es';
    $user->maildisplay = 0;
    $user->city = 'QA';
    $user->country = 'ES';

    $userid = user_create_user($user, true, false);
    $created = \core_user::get_user($userid, '*', MUST_EXIST);
    // Garantiza el hash y limpia el flag de "debe cambiar contraseña".
    update_internal_user_password($created, $data['password']);
    foreach ([
        'auth_forcepasswordchange', 'login_failed_count_since_success',
        'login_failed_last', 'login_lockout', 'login_lockout_ignored',
    ] as $pref) {
        unset_user_preference($pref, $userid);
    }

    return \core_user::get_user($userid, '*', MUST_EXIST);
}

/**
 * @param stdClass $course
 * @param array $overrides
 * @return stdClass quiz record
 */
function e2e_create_quiz(stdClass $course, array $overrides): stdClass {
    global $DB, $CFG;

    require_once($CFG->dirroot . '/course/modlib.php');

    $moduleinfo = new stdClass();
    $moduleinfo->modulename = 'quiz';
    $moduleinfo->module = $DB->get_field('modules', 'id', ['name' => 'quiz'], MUST_EXIST);
    $moduleinfo->name = $overrides['name'];
    $moduleinfo->intro = $overrides['intro'] ?? '';
    $moduleinfo->introformat = FORMAT_HTML;
    $moduleinfo->course = $course->id;
    $moduleinfo->section = 1;
    $moduleinfo->visible = 1;
    $moduleinfo->cmidnumber = '';
    $moduleinfo->groupmode = 0;
    $moduleinfo->groupingid = 0;

    $moduleinfo->timeopen = (int) ($overrides['timeopen'] ?? 0);
    $moduleinfo->timeclose = (int) ($overrides['timeclose'] ?? 0);
    $moduleinfo->timelimit = (int) ($overrides['timelimit'] ?? 0);
    $moduleinfo->overduehandling = $overrides['overduehandling'] ?? 'autosubmit';
    $moduleinfo->graceperiod = 0;
    $moduleinfo->attempts = (int) ($overrides['attempts'] ?? 0);
    $moduleinfo->grademethod = $overrides['grademethod'] ?? QUIZ_GRADEHIGHEST;
    $moduleinfo->decimalpoints = 2;
    $moduleinfo->questiondecimalpoints = -1;
    $moduleinfo->preferredbehaviour = $overrides['preferredbehaviour'] ?? 'deferredfeedback';
    $moduleinfo->canredoquestions = 0;
    $moduleinfo->attemptonlast = 0;
    $moduleinfo->shuffleanswers = (int) ($overrides['shuffleanswers'] ?? 1);
    $moduleinfo->sumgrades = 0;
    $moduleinfo->grade = (float) ($overrides['grade'] ?? 10);
    $moduleinfo->quizpassword = $overrides['quizpassword'] ?? '';
    $moduleinfo->subnet = '';
    $moduleinfo->browsersecurity = '-';
    $moduleinfo->delay1 = 0;
    $moduleinfo->delay2 = 0;
    $moduleinfo->showuserpicture = 0;
    $moduleinfo->showblocks = 0;
    $moduleinfo->navmethod = $overrides['navmethod'] ?? QUIZ_NAVMETHOD_FREE;
    $moduleinfo->questionsperpage = (int) ($overrides['questionsperpage'] ?? 1);

    // -----------------------------------------------------------------------
    // Opciones de revisión (flujo 4 del scope).
    //
    // OJO, aquí vivía el fallo de la fase 5: quiz_add_instance() llama a
    // quiz_process_options(), y esa función NO respeta las columnas review* que
    // le pases. Las reconstruye desde cero a partir de los campos del
    // formulario (`attemptimmediately`, `marksopen`, …) mediante
    // quiz_review_option_form_to_db(), y después hace:
    //
    //     $quiz->reviewattempt |= display_options::DURING;
    //
    // Así que asignar $moduleinfo->reviewattempt = <bitmask> era papel mojado:
    // el core lo sobrescribía con 0 y solo le dejaba el bit DURING. El examen
    // quedaba con la revisión prohibida y, al entregar, Moodle respondía
    // "No está autorizado para revisar este cuestionario".
    //
    // La forma correcta de pedirlo desde CLI es hablarle al core en el idioma
    // que entiende: los campos del formulario, uno por casilla.
    // -----------------------------------------------------------------------
    $review = $overrides['review'] ?? e2e_review_options();
    foreach (['immediately', 'open', 'closed'] as $when) {
        foreach (e2e_review_whats() as $what) {
            if (in_array($what, $review[$when] ?? [], true)) {
                $moduleinfo->{$what . $when} = 1;
            }
        }
    }

    $moduleinfo = add_moduleinfo($moduleinfo, $course);
    $quiz = $DB->get_record('quiz', ['id' => $moduleinfo->instance], '*', MUST_EXIST);

    e2e_assert_review_bits($quiz, $review);

    return $quiz;
}

/**
 * Comprueba que la matriz de revisión que pedimos es la que quedó guardada.
 *
 * Red de seguridad con dos motivos:
 *
 *   1. Si una versión futura del core vuelve a dejar el examen sin revisión,
 *      que reviente AQUÍ y con el motivo delante, y no cuarenta segundos más
 *      tarde en un timeout de Playwright buscando un enlace que Moodle no
 *      pensaba pintar.
 *   2. El flujo 4 se apoya en que ALGUNAS casillas estén APAGADAS. Un test que
 *      afirma "el alumno no ve la respuesta correcta" no vale nada si nadie
 *      comprobó que la casilla se guardó apagada de verdad.
 *
 * @param stdClass $quiz
 * @param array<string, string[]> $review
 */
function e2e_assert_review_bits(stdClass $quiz, array $review): void {
    global $DB;

    // Sólo estas cuatro casillas son de vida o muerte: son las que los specs
    // afirman en pantalla. El resto se avisa pero no aborta, porque su nombre
    // de campo ha cambiado entre versiones de Moodle.
    $critical = ['attempt', 'marks', 'correctness', 'rightanswer'];

    $problems = [];
    $warnings = [];
    foreach (['immediately', 'open', 'closed'] as $when) {
        $bit = e2e_review_bit($when);
        foreach (e2e_review_whats() as $what) {
            $column = 'review' . $what;
            if (!$DB->get_manager()->field_exists('quiz', $column)) {
                continue;
            }
            $wanted = in_array($what, $review[$when] ?? [], true);
            $got = ((int) $quiz->{$column} & $bit) !== 0;
            if ($wanted === $got) {
                continue;
            }

            $detail = sprintf('%s/%s: pedido %s, guardado %s',
                $what, $when, $wanted ? 'sí' : 'no', $got ? 'sí' : 'no');
            if (in_array($what, $critical, true)) {
                $problems[] = $detail;
            } else {
                $warnings[] = $detail;
            }
        }
    }

    foreach ($warnings as $warning) {
        e2e_log('AVISO revisión (' . $quiz->name . '): ' . $warning);
    }

    if ($problems) {
        cli_error(sprintf(
            "Las opciones de revisión de '%s' no se guardaron como se pidieron:\n  - %s\n" .
            "Revisa quiz_process_options() / quiz_review_option_form_to_db().",
            $quiz->name, implode("\n  - ", $problems)
        ));
    }
}

/**
 * Id del ítem del libro de notas asociado al examen (lo usa el flujo 11).
 *
 * @param int $courseid
 * @param int $quizid
 * @return int|null
 */
function e2e_grade_item_id(int $courseid, int $quizid): ?int {
    global $DB;

    $id = $DB->get_field('grade_items', 'id', [
        'courseid'     => $courseid,
        'itemtype'     => 'mod',
        'itemmodule'   => 'quiz',
        'iteminstance' => $quizid,
        'itemnumber'   => 0,
    ], IGNORE_MISSING);

    return $id ? (int) $id : null;
}

/**
 * Categoría hija dentro del banco de un examen.
 *
 * @param stdClass $parent
 * @param string $name
 * @param string $info
 * @return stdClass
 */
function e2e_create_child_category(stdClass $parent, string $name, string $info): stdClass {
    global $DB;

    $existing = $DB->get_record('question_categories', [
        'contextid' => $parent->contextid,
        'name'      => $name,
    ]);
    if ($existing) {
        return $existing;
    }

    $category = new stdClass();
    $category->parent = $parent->id;
    $category->contextid = $parent->contextid;
    $category->name = $name;
    $category->info = $info;
    $category->infoformat = FORMAT_HTML;
    $category->stamp = make_unique_id_code();
    $category->sortorder = 999;
    $category->id = $DB->insert_record('question_categories', $category);

    return $category;
}

/**
 * Añade una ranura ALEATORIA que sortea preguntas de una categoría (flujo 3).
 *
 * Moodle ha movido esta API de sitio dos veces:
 *   · ≤4.2  quiz_add_random_questions($quiz, $page, $categoryid, $number, $subcats)
 *   · ≥4.3  mod_quiz\structure::add_random_questions($page, $number, $filtercondition)
 *
 * Se prueba la moderna, luego la antigua, y si ninguna existe se escribe la
 * ranura a mano con las mismas dos filas que crea el core
 * (quiz_slots + question_set_references).
 *
 * @param stdClass $quiz
 * @param int $page página donde colocarla (0 = al final)
 * @param stdClass $category categoría de la que sortear
 * @param int $number cuántas preguntas aleatorias
 * @param float $maxmark puntuación de la ranura
 * @return bool true si quedó añadida y verificada
 */
function e2e_add_random_question(stdClass $quiz, int $page, stdClass $category, int $number, float $maxmark): bool {
    global $DB;

    $before = (int) $DB->count_records('quiz_slots', ['quizid' => $quiz->id]);
    $filtercondition = e2e_random_filtercondition($category);

    // --- Camino 1: API moderna (4.3+) --------------------------------------
    if (class_exists('\mod_quiz\quiz_settings')) {
        try {
            $quizobj = \mod_quiz\quiz_settings::create($quiz->id);
            $structure = $quizobj->get_structure();
            if (method_exists($structure, 'add_random_questions')) {
                $structure->add_random_questions($page, $number, $filtercondition);
                if (e2e_verify_random_slot($quiz->id, $before, $maxmark)) {
                    e2e_log('Ranura aleatoria añadida con mod_quiz\structure::add_random_questions().');
                    return true;
                }
            }
        } catch (Throwable $e) {
            e2e_log('add_random_questions() no sirvió (' . $e->getMessage() . '). Probando la vía antigua.');
        }
    }

    // --- Camino 2: función global de 4.2 y anteriores ----------------------
    if (function_exists('quiz_add_random_questions')) {
        try {
            quiz_add_random_questions($quiz, $page, $category->id, $number, false);
            if (e2e_verify_random_slot($quiz->id, $before, $maxmark)) {
                e2e_log('Ranura aleatoria añadida con quiz_add_random_questions() (API antigua).');
                return true;
            }
        } catch (Throwable $e) {
            e2e_log('quiz_add_random_questions() tampoco (' . $e->getMessage() . '). Voy a escribirla a mano.');
        }
    }

    // --- Camino 3: escribir las dos filas del core -------------------------
    try {
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, MUST_EXIST);
        $modulecontext = context_module::instance($cm->id);

        $maxslot = (int) $DB->get_field_sql(
            'SELECT COALESCE(MAX(slot), 0) FROM {quiz_slots} WHERE quizid = ?', [$quiz->id]
        );
        $maxpage = (int) $DB->get_field_sql(
            'SELECT COALESCE(MAX(page), 0) FROM {quiz_slots} WHERE quizid = ?', [$quiz->id]
        );

        $slot = new stdClass();
        $slot->quizid = $quiz->id;
        $slot->slot = $maxslot + 1;
        $slot->page = $page > 0 ? $page : $maxpage + 1;
        $slot->requireprevious = 0;
        $slot->maxmark = $maxmark;
        foreach (['displaynumber' => null, 'questionid' => null, 'questioncategoryid' => null,
                  'includingsubcategories' => 0] as $field => $value) {
            if ($DB->get_manager()->field_exists('quiz_slots', $field)) {
                $slot->{$field} = $value;
            }
        }
        $slotid = $DB->insert_record('quiz_slots', $slot);

        $reference = new stdClass();
        $reference->usingcontextid = $modulecontext->id;
        $reference->component = 'mod_quiz';
        $reference->questionarea = 'slot';
        $reference->itemid = $slotid;
        $reference->questionscontextid = $category->contextid;
        $reference->filtercondition = json_encode($filtercondition);
        $DB->insert_record('question_set_references', $reference);

        if (e2e_verify_random_slot($quiz->id, $before, $maxmark)) {
            e2e_log('Ranura aleatoria escrita a mano (quiz_slots + question_set_references).');
            return true;
        }
    } catch (Throwable $e) {
        e2e_log('El respaldo manual también falló: ' . $e->getMessage());
    }

    return false;
}

/**
 * Filtro que el core guarda en question_set_references para una aleatoria.
 *
 * @param stdClass $category
 * @return array
 */
function e2e_random_filtercondition(stdClass $category): array {
    $jointype = 1; // JOINTYPE_ANY, el valor por defecto de la condición de categoría.
    if (defined('\core_question\local\bank\condition::JOINTYPE_DEFAULT')) {
        $jointype = \core_question\local\bank\condition::JOINTYPE_DEFAULT;
    }

    return [
        'filter' => [
            'category' => [
                'jointype'      => $jointype,
                'values'        => [(int) $category->id],
                'filteroptions' => ['includesubcategories' => false],
            ],
        ],
        // Claves heredadas que algunas versiones siguen leyendo.
        'qpage' => 0,
        'cat'   => $category->id . ',' . $category->contextid,
    ];
}

/**
 * ¿Se creó de verdad la ranura aleatoria?
 *
 * Comprobar el retorno de la API no basta: en 4.3 devuelve void. Lo que
 * demuestra que la ranura existe es que haya una fila más en quiz_slots Y una
 * referencia de conjunto apuntando a ella.
 *
 * @param int $quizid
 * @param int $slotsbefore
 * @param float $maxmark
 * @return bool
 */
function e2e_verify_random_slot(int $quizid, int $slotsbefore, float $maxmark): bool {
    global $DB;

    $slots = $DB->get_records('quiz_slots', ['quizid' => $quizid], 'slot ASC');
    if (count($slots) <= $slotsbefore) {
        return false;
    }

    $newslot = end($slots);
    if (!$newslot) {
        return false;
    }

    // La ranura aleatoria se distingue por tener referencia de CONJUNTO
    // (question_set_references) en vez de referencia a una pregunta concreta.
    $hasreference = $DB->record_exists('question_set_references', [
        'component'    => 'mod_quiz',
        'questionarea' => 'slot',
        'itemid'       => $newslot->id,
    ]);
    if (!$hasreference) {
        return false;
    }

    if (abs((float) $newslot->maxmark - $maxmark) > 0.001) {
        $newslot->maxmark = $maxmark;
        $DB->update_record('quiz_slots', $newslot);
    }

    return true;
}

/**
 * @param int $quizid
 * @param int $graceperiod
 * @param float $penaltypercent
 */
function e2e_enable_gracepenalty(int $quizid, int $graceperiod, float $penaltypercent): void {
    global $DB;

    if (!$DB->get_manager()->table_exists('quizaccess_gracepenalty')) {
        cli_error('Tabla quizaccess_gracepenalty no existe — ¿está instalado el plugin?');
    }

    $existing = $DB->get_record('quizaccess_gracepenalty', ['quizid' => $quizid]);
    $now = time();
    $record = (object) [
        'quizid' => $quizid,
        'enabled' => 1,
        'graceperiod' => $graceperiod,
        'penaltypercent' => $penaltypercent,
        'penaltymode' => 'fixed',
        'maxpenalty' => 100,
        'usermodified' => 2,
        'timemodified' => $now,
    ];

    if ($existing) {
        $record->id = $existing->id;
        $DB->update_record('quizaccess_gracepenalty', $record);
    } else {
        $record->timecreated = $now;
        $DB->insert_record('quizaccess_gracepenalty', $record);
    }
}

/**
 * @param stdClass $category
 * @param string $name
 * @param string $text
 * @param bool $correct
 * @param float $defaultmark
 * @return stdClass
 */
function e2e_save_truefalse(stdClass $category, string $name, string $text, bool $correct, float $defaultmark): stdClass {
    $form = e2e_base_question_form($category, $name, $text, $defaultmark);
    $form->correctanswer = $correct ? 1 : 0;
    $form->feedbacktrue = ['text' => '', 'format' => FORMAT_HTML];
    $form->feedbackfalse = ['text' => '', 'format' => FORMAT_HTML];

    $q = new stdClass();
    $q->qtype = 'truefalse';
    $q->createdby = $GLOBALS['USER']->id;
    return question_bank::get_qtype('truefalse')->save_question($q, $form);
}

/**
 * @param stdClass $category
 * @param string $name
 * @param string $text
 * @param float $defaultmark
 * @return stdClass
 */
function e2e_save_essay(stdClass $category, string $name, string $text, float $defaultmark): stdClass {
    $form = e2e_base_question_form($category, $name, $text, $defaultmark);
    $form->responseformat = 'editor';
    $form->responserequired = 1;
    $form->responsefieldlines = 10;
    $form->minwordlimit = '';
    $form->maxwordlimit = '';
    $form->attachments = 0;
    $form->attachmentsrequired = 0;
    $form->maxbytes = 0;
    $form->filetypeslist = '';
    $form->graderinfo = ['text' => 'Buscar: entrada, proceso, salida.', 'format' => FORMAT_HTML];
    $form->graderinfoformat = FORMAT_HTML;
    $form->responsetemplate = ['text' => '', 'format' => FORMAT_HTML];
    $form->responsetemplateformat = FORMAT_HTML;

    $q = new stdClass();
    $q->qtype = 'essay';
    $q->createdby = $GLOBALS['USER']->id;
    return question_bank::get_qtype('essay')->save_question($q, $form);
}

/**
 * @param stdClass $category
 * @param string $name
 * @param string $text
 * @param string[] $answers
 * @param int $correctindex
 * @param float $defaultmark
 * @return stdClass
 */
function e2e_save_multichoice(stdClass $category, string $name, string $text, array $answers, int $correctindex, float $defaultmark): stdClass {
    $form = e2e_base_question_form($category, $name, $text, $defaultmark);
    $form->single = 1;
    $form->shuffleanswers = 0;
    $form->answernumbering = 'abc';
    $form->showstandardinstruction = 0;
    $form->answer = [];
    $form->fraction = [];
    $form->feedback = [];
    foreach ($answers as $i => $answer) {
        $form->answer[$i] = ['text' => $answer, 'format' => FORMAT_HTML];
        $form->fraction[$i] = ($i === $correctindex) ? 1.0 : 0.0;
        $form->feedback[$i] = ['text' => '', 'format' => FORMAT_HTML];
    }

    $q = new stdClass();
    $q->qtype = 'multichoice';
    $q->createdby = $GLOBALS['USER']->id;
    return question_bank::get_qtype('multichoice')->save_question($q, $form);
}

/**
 * @param stdClass $category
 * @param string $name
 * @param string $text
 * @param string $answer
 * @param float $defaultmark
 * @return stdClass
 */
function e2e_save_shortanswer(stdClass $category, string $name, string $text, string $answer, float $defaultmark): stdClass {
    $form = e2e_base_question_form($category, $name, $text, $defaultmark);
    $form->usecase = 0;
    $form->answer = [$answer];
    $form->fraction = [1.0];
    $form->feedback = [['text' => '', 'format' => FORMAT_HTML]];

    $q = new stdClass();
    $q->qtype = 'shortanswer';
    $q->createdby = $GLOBALS['USER']->id;
    return question_bank::get_qtype('shortanswer')->save_question($q, $form);
}

/**
 * @param stdClass $category
 * @param string $name
 * @param string $text
 * @param float $answer
 * @param float $defaultmark
 * @return stdClass
 */
function e2e_save_numerical(stdClass $category, string $name, string $text, float $answer, float $defaultmark): stdClass {
    $form = e2e_base_question_form($category, $name, $text, $defaultmark);
    $form->answer = [$answer];
    $form->fraction = [1.0];
    $form->tolerance = [0];
    $form->feedback = [['text' => '', 'format' => FORMAT_HTML]];

    $q = new stdClass();
    $q->qtype = 'numerical';
    $q->createdby = $GLOBALS['USER']->id;
    return question_bank::get_qtype('numerical')->save_question($q, $form);
}

/**
 * @param stdClass $category
 * @param string $name
 * @param array $pairs
 * @param float $defaultmark
 * @return stdClass
 */
function e2e_save_match(stdClass $category, string $name, array $pairs, float $defaultmark): stdClass {
    $form = e2e_base_question_form($category, $name, 'Empareja cada tecnología con su rol.', $defaultmark);
    $form->shuffleanswers = 0;
    $form->subquestions = [];
    $form->subanswers = [];
    foreach ($pairs as $i => $pair) {
        $form->subquestions[$i] = ['text' => $pair['text'], 'format' => FORMAT_HTML];
        $form->subanswers[$i] = $pair['answer'];
    }

    $q = new stdClass();
    $q->qtype = 'match';
    $q->createdby = $GLOBALS['USER']->id;
    return question_bank::get_qtype('match')->save_question($q, $form);
}

/**
 * @param stdClass $category
 * @param string $name
 * @param string $text
 * @param float $defaultmark
 * @return stdClass
 */
function e2e_base_question_form(stdClass $category, string $name, string $text, float $defaultmark): stdClass {
    $form = new stdClass();
    $form->category = $category->id . ',' . $category->contextid;
    $form->name = $name;
    $form->questiontext = ['text' => $text, 'format' => FORMAT_HTML];
    $form->questiontextformat = FORMAT_HTML;
    $form->defaultmark = $defaultmark;
    $form->generalfeedback = ['text' => '', 'format' => FORMAT_HTML];
    $form->generalfeedbackformat = FORMAT_HTML;
    $form->correctfeedback = ['text' => '', 'format' => FORMAT_HTML];
    $form->partiallycorrectfeedback = ['text' => '', 'format' => FORMAT_HTML];
    $form->incorrectfeedback = ['text' => '', 'format' => FORMAT_HTML];
    $form->shownumcorrect = 0;
    $form->status = \core_question\local\bank\question_version_status::QUESTION_STATUS_READY;
    $form->idnumber = '';
    return $form;
}
