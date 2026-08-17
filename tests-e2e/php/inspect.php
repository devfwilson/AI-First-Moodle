<?php
// This file is part of the Moodle QA technical test (Phase 5 E2E).
//
// Inspector CLI: fotografía en JSON del estado REAL del entorno sembrado.
//
// POR QUÉ EXISTE. Una suite e2e que solo mira el HTML demuestra que la interfaz
// dice algo, no que haya pasado. "La tabla del informe es visible" pasa igual
// con la tabla vacía. Este script lee la base de datos y publica lo que de
// verdad quedó escrito —estado del intento, sumgrades, notas del libro,
// anulaciones, banderas de "marcar para revisar", filas de los tres cambios—
// para que cada spec pueda afirmar sobre hechos y no sobre píxeles.
//
// Es de SOLO LECTURA: no crea, no modifica y no borra nada. Por eso el teardown
// no tiene que saber que existe.
//
// Uso (dentro del contenedor de Moodle):
//   php /e2e-php/inspect.php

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
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once(__DIR__ . '/names.php');

$admin = get_admin();
\core\session\manager::set_user($admin);

$course = $DB->get_record('course', [
    'shortname' => E2E_COURSE_SHORTNAME,
    'idnumber'  => E2E_MARKER,
]);

if (!$course) {
    echo json_encode([
        'ok' => false,
        'reason' => 'No hay curso sembrado (' . E2E_COURSE_SHORTNAME . '). Ejecutá npm run seed.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}

$quizzes = $DB->get_records('quiz', ['course' => $course->id], 'id ASC');
$quizids = array_keys($quizzes);

// ---------------------------------------------------------------------------
// Exámenes: configuración efectiva + ranuras.
// ---------------------------------------------------------------------------
$quizout = [];
foreach ($quizzes as $quiz) {
    $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, IGNORE_MISSING);
    $quizout[] = [
        'id'                 => (int) $quiz->id,
        'cmid'               => $cm ? (int) $cm->id : null,
        'name'               => $quiz->name,
        'timeLimit'          => (int) $quiz->timelimit,
        'timeOpen'           => (int) $quiz->timeopen,
        'timeClose'          => (int) $quiz->timeclose,
        'attemptsAllowed'    => (int) $quiz->attempts,
        'gradeMethod'        => (int) $quiz->grademethod,
        'overdueHandling'    => $quiz->overduehandling,
        'preferredBehaviour' => $quiz->preferredbehaviour,
        'questionsPerPage'   => (int) $quiz->questionsperpage,
        'sumGrades'          => $quiz->sumgrades === null ? null : (float) $quiz->sumgrades,
        'grade'              => (float) $quiz->grade,
        // La contraseña del examen vive en quiz.password (el campo del
        // formulario se llama quizpassword, que no es lo mismo). Nunca se
        // publica su valor: sólo si hay o no.
        'hasPassword'        => trim((string) ($quiz->password ?? '')) !== '',
        'review'             => e2e_review_matrix($quiz),
        'slots'              => e2e_slots($quiz),
        'gracePenalty'       => e2e_grace_config((int) $quiz->id),
    ];
}

// ---------------------------------------------------------------------------
// Intentos: lo que de verdad pasó.
// ---------------------------------------------------------------------------
$attemptsout = [];
if ($quizids) {
    list($qsql, $qparams) = $DB->get_in_or_equal($quizids);
    $attempts = $DB->get_records_select('quiz_attempts', "quiz $qsql", $qparams, 'id ASC');

    foreach ($attempts as $attempt) {
        $user = \core_user::get_user($attempt->userid, 'id, username, firstname, lastname', IGNORE_MISSING);
        $attemptsout[] = [
            'id'            => (int) $attempt->id,
            'quizId'        => (int) $attempt->quiz,
            'quizName'      => $quizzes[$attempt->quiz]->name ?? null,
            'userId'        => (int) $attempt->userid,
            'username'      => $user->username ?? null,
            'attemptNumber' => (int) $attempt->attempt,
            'state'         => $attempt->state,
            'preview'       => (int) $attempt->preview === 1,
            'timeStart'     => (int) $attempt->timestart,
            'timeFinish'    => (int) $attempt->timefinish,
            // Cuánto duró de verdad. Es el número que demuestra el auto-envío
            // del flujo 7: si el intento se cerró solo al vencer el límite,
            // esto vale ≈ timelimit y no "lo que tardó el navegador en algo".
            'durationSeconds' => $attempt->timefinish > 0
                ? (int) $attempt->timefinish - (int) $attempt->timestart
                : null,
            'sumGrades'     => $attempt->sumgrades === null ? null : (float) $attempt->sumgrades,
            'flaggedSlots'  => e2e_flagged_slots($attempt),
            'needsGrading'  => e2e_needs_grading_slots($attempt),
            'focusLosses'   => e2e_focus_losses((int) $attempt->id),
            'webhookLogs'   => e2e_webhook_logs((int) $attempt->id),
            'penalty'       => e2e_penalty_row((int) $attempt->id),
        ];
    }
}

// ---------------------------------------------------------------------------
// Notas, anulaciones y ajustes.
// ---------------------------------------------------------------------------
$quizgrades = [];
$gradegrades = [];
$overrides = [];
if ($quizids) {
    list($qsql, $qparams) = $DB->get_in_or_equal($quizids);

    foreach ($DB->get_records_select('quiz_grades', "quiz $qsql", $qparams) as $row) {
        $user = \core_user::get_user($row->userid, 'id, username', IGNORE_MISSING);
        $quizgrades[] = [
            'quizId'   => (int) $row->quiz,
            'quizName' => $quizzes[$row->quiz]->name ?? null,
            'username' => $user->username ?? null,
            'grade'    => (float) $row->grade,
        ];
    }

    foreach ($DB->get_records_select('quiz_overrides', "quiz $qsql", $qparams) as $row) {
        $user = $row->userid ? \core_user::get_user($row->userid, 'id, username', IGNORE_MISSING) : null;
        $overrides[] = [
            'id'        => (int) $row->id,
            'quizId'    => (int) $row->quiz,
            'quizName'  => $quizzes[$row->quiz]->name ?? null,
            'username'  => $user->username ?? null,
            'groupId'   => $row->groupid === null ? null : (int) $row->groupid,
            'attempts'  => $row->attempts === null ? null : (int) $row->attempts,
            'timeLimit' => $row->timelimit === null ? null : (int) $row->timelimit,
            'timeOpen'  => $row->timeopen === null ? null : (int) $row->timeopen,
            'timeClose' => $row->timeclose === null ? null : (int) $row->timeclose,
            'hasPassword' => trim((string) ($row->password ?? '')) !== '',
        ];
    }

    $itemids = $DB->get_fieldset_select(
        'grade_items', 'id',
        "itemtype = 'mod' AND itemmodule = 'quiz' AND iteminstance $qsql", $qparams
    );
    if ($itemids) {
        list($isql, $iparams) = $DB->get_in_or_equal($itemids);
        $items = $DB->get_records_select('grade_items', "id $isql", $iparams);
        foreach ($DB->get_records_select('grade_grades', "itemid $isql", $iparams) as $row) {
            $user = \core_user::get_user($row->userid, 'id, username', IGNORE_MISSING);
            $item = $items[$row->itemid] ?? null;
            $gradegrades[] = [
                'gradeItemId' => (int) $row->itemid,
                'quizId'      => $item ? (int) $item->iteminstance : null,
                'quizName'    => $item && isset($quizzes[$item->iteminstance])
                    ? $quizzes[$item->iteminstance]->name : null,
                'username'    => $user->username ?? null,
                'rawGrade'    => $row->rawgrade === null ? null : (float) $row->rawgrade,
                'finalGrade'  => $row->finalgrade === null ? null : (float) $row->finalgrade,
                // >0 significa "un humano puso esta nota a mano": es
                // exactamente lo que el flujo 11 tiene que demostrar.
                'overridden'  => (int) $row->overridden,
                'excluded'    => (int) $row->excluded,
            ];
        }
    }
}

// ---------------------------------------------------------------------------
// Ajustes de los plugins (la key NUNCA en claro).
// ---------------------------------------------------------------------------
$lqt = (array) get_config(E2E_PLUGIN);
$apikey = (string) ($lqt['geminiapikey'] ?? '');
$settings = [
    'local_quiz_tools' => [
        'enablefocustracking' => $lqt['enablefocustracking'] ?? null,
        'showfocusbadge'      => $lqt['showfocusbadge'] ?? null,
        'focusthreshold'      => isset($lqt['focusthreshold']) ? (int) $lqt['focusthreshold'] : null,
        'enableaigrading'     => $lqt['enableaigrading'] ?? null,
        'aiautosuggest'       => $lqt['aiautosuggest'] ?? null,
        'geminiApiKeySet'     => $apikey !== '',
        'geminiApiKeyLength'  => strlen($apikey),
        'geminiApiKeyTail'    => $apikey !== '' ? substr($apikey, -4) : null,
        'geminimodel'         => $lqt['geminimodel'] ?? null,
        'webhookurl'          => $lqt['webhookurl'] ?? null,
        'webhooktimeout'      => $lqt['webhooktimeout'] ?? null,
        'seededByE2E'         => $lqt[E2E_SEEDED_CONFIG_FLAG] ?? null,
    ],
    'quizaccess_gracepenalty' => (array) get_config(E2E_GRACEPENALTY_PLUGIN),
];

echo json_encode([
    'ok'          => true,
    'generatedAt' => gmdate('c'),
    'course'      => [
        'id'        => (int) $course->id,
        'shortname' => $course->shortname,
        'fullname'  => $course->fullname,
    ],
    'quizzes'     => $quizout,
    'attempts'    => $attemptsout,
    'quizGrades'  => $quizgrades,
    'gradeGrades' => $gradegrades,
    'overrides'   => $overrides,
    'settings'    => $settings,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit(0);

// =============================================================================
// Helpers
// =============================================================================

/**
 * Decodifica la máscara de bits de las opciones de revisión.
 *
 * Moodle las guarda como un entero por casilla (reviewmarks, reviewrightanswer,
 * …) con un bit por momento. Leerlas en crudo es ilegible; el spec del flujo 4
 * necesita poder decir "rightAnswer.immediately debe ser false".
 *
 * @param stdClass $quiz
 * @return array<string, array<string, bool>>
 */
function e2e_review_matrix(stdClass $quiz): array {
    global $DB;

    $bits = ['during' => 0x10000, 'immediately' => 0x01000, 'open' => 0x00100, 'closed' => 0x00010];
    if (class_exists('\mod_quiz\question\display_options')) {
        $bits = [
            'during'      => \mod_quiz\question\display_options::DURING,
            'immediately' => \mod_quiz\question\display_options::IMMEDIATELY_AFTER,
            'open'        => \mod_quiz\question\display_options::LATER_WHILE_OPEN,
            'closed'      => \mod_quiz\question\display_options::AFTER_CLOSE,
        ];
    }

    $whats = [
        'attempt', 'correctness', 'maxmarks', 'marks',
        'specificfeedback', 'generalfeedback', 'rightanswer', 'overallfeedback',
    ];

    $matrix = [];
    foreach ($bits as $when => $bit) {
        $row = [];
        foreach ($whats as $what) {
            $column = 'review' . $what;
            if (!$DB->get_manager()->field_exists('quiz', $column)) {
                continue;
            }
            $row[$what] = ((int) $quiz->{$column} & $bit) !== 0;
        }
        $matrix[$when] = $row;
    }

    return $matrix;
}

/**
 * Ranuras del examen, distinguiendo las fijas de las ALEATORIAS.
 *
 * La distinción es lo que demuestra el flujo 3: una ranura aleatoria no apunta
 * a una pregunta concreta sino a un filtro guardado en
 * question_set_references. Si sólo contáramos ranuras, un examen con cinco
 * preguntas fijas pasaría el test igual.
 *
 * @param stdClass $quiz
 * @return array<int, array>
 */
function e2e_slots(stdClass $quiz): array {
    global $DB;

    $slots = $DB->get_records('quiz_slots', ['quizid' => $quiz->id], 'slot ASC');
    $structure = e2e_question_structure($quiz);

    $out = [];
    foreach ($slots as $slot) {
        $israndom = $DB->record_exists('question_set_references', [
            'component'    => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid'       => $slot->id,
        ]);

        $info = $structure[$slot->slot] ?? null;
        $out[] = [
            'slot'    => (int) $slot->slot,
            'page'    => (int) $slot->page,
            'maxMark' => (float) $slot->maxmark,
            'kind'    => $israndom ? 'random' : 'question',
            'qtype'   => $info->qtype ?? null,
            'name'    => $info->name ?? null,
        ];
    }

    return $out;
}

/**
 * Estructura de preguntas por ranura, con la API que exista.
 *
 * @param stdClass $quiz
 * @return array<int, stdClass>
 */
function e2e_question_structure(stdClass $quiz): array {
    try {
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, IGNORE_MISSING);
        if (!$cm) {
            return [];
        }
        $context = context_module::instance($cm->id);
        if (class_exists('\mod_quiz\question\bank\qbank_helper')
                && method_exists('\mod_quiz\question\bank\qbank_helper', 'get_question_structure')) {
            return \mod_quiz\question\bank\qbank_helper::get_question_structure($quiz->id, $context);
        }
    } catch (Throwable $e) {
        // El nombre de la pregunta es un extra: sin él, kind/qtype siguen
        // valiendo y ningún assert del scope depende del texto.
        return [];
    }

    return [];
}

/**
 * Configuración del Cambio 4 para un examen.
 *
 * @param int $quizid
 * @return array|null
 */
function e2e_grace_config(int $quizid): ?array {
    global $DB;

    if (!$DB->get_manager()->table_exists('quizaccess_gracepenalty')) {
        return null;
    }
    $row = $DB->get_record('quizaccess_gracepenalty', ['quizid' => $quizid]);
    if (!$row) {
        return null;
    }

    return [
        'enabled'        => (int) $row->enabled === 1,
        'gracePeriod'    => (int) $row->graceperiod,
        'penaltyPercent' => (float) $row->penaltypercent,
        'penaltyMode'    => $row->penaltymode,
        'maxPenalty'     => (float) $row->maxpenalty,
    ];
}

/**
 * Ranuras que el alumno marcó "para revisar" (flujo 6).
 *
 * La bandera vive en question_attempts.flagged, colgando del question usage del
 * intento. Es la única prueba de que el clic hizo algo: en pantalla la bandera
 * es un icono que cambia de color por JavaScript.
 *
 * @param stdClass $attempt
 * @return int[]
 */
function e2e_flagged_slots(stdClass $attempt): array {
    global $DB;

    if (!$DB->get_manager()->table_exists('question_attempts')) {
        return [];
    }

    $slots = $DB->get_fieldset_select(
        'question_attempts', 'slot',
        'questionusageid = ? AND flagged = 1', [$attempt->uniqueid]
    );

    return array_values(array_map('intval', $slots));
}

/**
 * Ranuras pendientes de calificación manual (flujo 10).
 *
 * @param stdClass $attempt
 * @return int[]
 */
function e2e_needs_grading_slots(stdClass $attempt): array {
    global $DB;

    if (!$DB->get_manager()->table_exists('question_attempt_steps')) {
        return [];
    }

    $sql = "SELECT DISTINCT qa.slot
              FROM {question_attempts} qa
              JOIN {question_attempt_steps} qas ON qas.questionattemptid = qa.id
             WHERE qa.questionusageid = ?
               AND qas.state = 'needsgrading'
               AND qas.sequencenumber = (
                     SELECT MAX(s2.sequencenumber)
                       FROM {question_attempt_steps} s2
                      WHERE s2.questionattemptid = qa.id
                   )";

    try {
        return array_values(array_map('intval', $DB->get_fieldset_sql($sql, [$attempt->uniqueid])));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Pérdidas de foco registradas para un intento (Cambio 2).
 *
 * @param int $attemptid
 * @return int
 */
function e2e_focus_losses(int $attemptid): int {
    global $DB;

    if (!$DB->get_manager()->table_exists('local_quiz_tools_focus')) {
        return 0;
    }

    return (int) $DB->get_field('local_quiz_tools_focus', 'focus_losses',
        ['attemptid' => $attemptid], IGNORE_MISSING);
}

/**
 * Bitácora de envíos del webhook para un intento (Cambio 3).
 *
 * Se devuelven TODAS las filas, no sólo la última: el enunciado pide que un
 * fallo se reintente y que cada envío quede registrado, así que el número de
 * filas es parte de lo que hay que poder afirmar.
 *
 * @param int $attemptid
 * @return array<int, array>
 */
function e2e_webhook_logs(int $attemptid): array {
    global $DB;

    if (!$DB->get_manager()->table_exists('local_quiz_tools_wh_logs')) {
        return [];
    }

    $rows = $DB->get_records('local_quiz_tools_wh_logs', ['attemptid' => $attemptid], 'timecreated ASC');
    $out = [];
    foreach ($rows as $row) {
        $out[] = [
            'status'   => $row->status,
            'httpCode' => (int) $row->http_code,
            'at'       => (int) $row->timecreated,
        ];
    }

    return $out;
}

/**
 * Fila de penalización de un intento (Cambio 4).
 *
 * @param int $attemptid
 * @return array|null
 */
function e2e_penalty_row(int $attemptid): ?array {
    global $DB;

    if (!$DB->get_manager()->table_exists('quizaccess_gracepenalty_att')) {
        return null;
    }
    $row = $DB->get_record('quizaccess_gracepenalty_att', ['attemptid' => $attemptid]);
    if (!$row) {
        return null;
    }

    return [
        'secondsLate'        => (int) $row->secondslate,
        'penaltyPercent'     => (float) $row->penaltypercent,
        'rawSumGrades'       => $row->rawsumgrades === null ? null : (float) $row->rawsumgrades,
        'penalizedSumGrades' => $row->penalizedsumgrades === null ? null : (float) $row->penalizedsumgrades,
        // 0 = la fila existe pero todavía no se descontó nada (el intento está
        // pendiente de corrección manual). Distinguirlo de "aplicado" es lo que
        // permite al spec afirmar el estado correcto en cada momento.
        'appliedAt'          => (int) $row->timeapplied,
        'applied'            => (int) $row->timeapplied > 0,
    ];
}
