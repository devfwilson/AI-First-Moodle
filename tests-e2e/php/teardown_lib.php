<?php
// This file is part of the Moodle QA technical test (Phase 5 E2E).
//
// Teardown del entorno E2E.
//
// DOS REGLAS, EN ESTE ORDEN DE IMPORTANCIA:
//
//   1. No borrar NUNCA algo que el seeder no haya creado. Cada candidato tiene
//      que cumplir dos condiciones a la vez: nombre exacto Y la marca
//      E2E_MARKER en su idnumber. Un `profesor1` creado a mano no lleva la
//      marca, así que sobrevive. Los barridos por patrón (`e2e%`) quedan detrás
//      de la opción --legacy, porque un patrón no distingue lo propio de lo
//      ajeno y ya se llevó por delante una cuenta que no era suya.
//
//   2. Dentro de ese perímetro, borrar de verdad: incluido lo que
//      delete_course() no toca (tablas de los plugins) y lo que delete_user()
//      deja a medias (la fila de mdl_user, que solo queda marcada deleted=1).
//
// La bitácora va a STDERR igual que la del seeder, para no contaminar el JSON
// del resumen que consume run-teardown.ts.

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/names.php');

/**
 * Escribe una línea de bitácora del teardown.
 *
 * @param string $msg
 */
function e2e_teardown_log(string $msg): void {
    global $E2E_TEARDOWN_VERBOSE;
    if (empty($E2E_TEARDOWN_VERBOSE)) {
        return;
    }
    fwrite(STDERR, '  ' . $msg . PHP_EOL);
}

/**
 * Cabecera de paso del teardown.
 *
 * @param string $title
 */
function e2e_teardown_step(string $title): void {
    global $E2E_TEARDOWN_VERBOSE;
    if (empty($E2E_TEARDOWN_VERBOSE)) {
        return;
    }
    fwrite(STDERR, PHP_EOL . '▸ ' . $title . PHP_EOL);
}

/**
 * Borra lo que el seeder crea.
 *
 * Idempotente: se puede llamar sobre una instancia limpia sin efecto.
 *
 * @param bool $includelegacy además, barrer por patrón los restos de la
 *                            versión anterior (cursos E2E_*, usuarios e2e_*).
 *                            Solo bajo petición explícita: ver regla 1.
 * @param bool $verbose escribir la bitácora paso a paso en STDERR.
 * @return array Resumen de lo borrado, para imprimir en consola.
 */
function e2e_teardown_all(bool $includelegacy = false, bool $verbose = false): array {
    global $DB, $CFG, $E2E_TEARDOWN_VERBOSE;

    $E2E_TEARDOWN_VERBOSE = $verbose;

    require_once($CFG->dirroot . '/user/lib.php');
    require_once($CFG->dirroot . '/course/lib.php');

    $summary = [
        'coursesDeleted'        => 0,
        'usersDeleted'          => 0,
        'quizzesDeleted'        => 0,
        'questionsDeleted'      => 0,
        'attemptsDeleted'       => 0,
        'overridesDeleted'      => 0,
        'gradeRowsDeleted'      => 0,
        'focusRowsDeleted'      => 0,
        'webhookRowsDeleted'    => 0,
        'penaltyRowsDeleted'    => 0,
        'penaltyAttRowsDeleted' => 0,
        'orphanRowsDeleted'     => 0,
        'configReverted'        => false,
        'legacySweep'           => $includelegacy,
    ];

    // ------------------------------------------------------------------
    // 1. Cursos y usuarios del seeder (nombre exacto + marca).
    // ------------------------------------------------------------------
    e2e_teardown_step('1/6  Localizando lo que creó el seeder');
    $courseids = e2e_target_course_ids($includelegacy);
    $userids = e2e_target_user_ids($includelegacy);
    e2e_teardown_log(sprintf('Cursos con shortname="%s" y marca "%s": %d.',
        E2E_COURSE_SHORTNAME, E2E_MARKER, count($courseids)));
    e2e_teardown_log(sprintf('Usuarios %s/%s con la marca: %d.',
        E2E_TEACHER_USERNAME, E2E_STUDENT_USERNAME, count($userids)));
    if ($includelegacy) {
        e2e_teardown_log('Modo --legacy ACTIVO: además se barren por patrón los restos antiguos.');
    }
    if (!$courseids && !$userids) {
        e2e_teardown_log('No hay nada que borrar. (Esto es lo normal si ya se limpió antes.)');
    }

    // ------------------------------------------------------------------
    // 2. Inventario y filas de los plugins ANTES de borrar el curso: una
    //    vez borrado, ya no hay forma de saber qué attemptid pertenecía a
    //    qué examen.
    // ------------------------------------------------------------------
    e2e_teardown_step('2/6  Filas de los plugins y del examen (antes de borrar el curso)');
    $quizids = [];
    $attemptids = [];
    if ($courseids) {
        list($csql, $cparams) = $DB->get_in_or_equal($courseids);
        $quizids = $DB->get_fieldset_select('quiz', 'id', "course $csql", $cparams);
        if ($quizids) {
            list($qsql, $qparams) = $DB->get_in_or_equal($quizids);
            $attemptids = $DB->get_fieldset_select('quiz_attempts', 'id', "quiz $qsql", $qparams);
        }
    }
    $summary['quizzesDeleted'] = count($quizids);
    $summary['attemptsDeleted'] = count($attemptids);
    $summary['questionsDeleted'] = e2e_count_course_questions($courseids);
    e2e_teardown_log(sprintf('%d examen(es), %d intento(s), %d pregunta(s) en el banco.',
        count($quizids), count($attemptids), $summary['questionsDeleted']));

    if ($attemptids) {
        list($asql, $aparams) = $DB->get_in_or_equal($attemptids);
        $summary['focusRowsDeleted'] = e2e_delete_select('local_quiz_tools_focus', "attemptid $asql", $aparams);
        $summary['webhookRowsDeleted'] = e2e_delete_select('local_quiz_tools_wh_logs', "attemptid $asql", $aparams);
        $summary['penaltyAttRowsDeleted'] = e2e_delete_select('quizaccess_gracepenalty_att', "attemptid $asql", $aparams);
        e2e_teardown_log(sprintf('Cambio 2 · focus: %d fila(s). Cambio 3 · wh_logs: %d. Cambio 4 · penalizaciones por intento: %d.',
            $summary['focusRowsDeleted'], $summary['webhookRowsDeleted'], $summary['penaltyAttRowsDeleted']));
    }
    if ($quizids) {
        list($qsql, $qparams) = $DB->get_in_or_equal($quizids);
        $summary['penaltyRowsDeleted'] = e2e_delete_select('quizaccess_gracepenalty', "quizid $qsql", $qparams);
        // Anulaciones de usuario/grupo del flujo 11. delete_course() también se
        // las lleva, pero borrarlas aquí las deja CONTADAS: un resumen que dice
        // "0 anulaciones" cuando la suite creó una es un resumen que miente.
        $summary['overridesDeleted'] = e2e_delete_select('quiz_overrides', "quiz $qsql", $qparams);
        // Notas anuladas a mano en el libro de calificaciones (flujo 11).
        $summary['gradeRowsDeleted'] = e2e_delete_quiz_grade_rows($quizids);
        e2e_teardown_log(sprintf('Cambio 4 · config por examen: %d fila(s). Anulaciones del examen: %d. Filas del libro de notas: %d.',
            $summary['penaltyRowsDeleted'], $summary['overridesDeleted'], $summary['gradeRowsDeleted']));
    }

    // ------------------------------------------------------------------
    // 3. Cursos (arrastra módulos, banco de preguntas, intentos y notas).
    // ------------------------------------------------------------------
    e2e_teardown_step('3/6  Cursos');
    foreach ($courseids as $courseid) {
        $course = $DB->get_record('course', ['id' => $courseid]);
        if ($course && (int) $course->id !== (int) SITEID) {
            e2e_teardown_log(sprintf('Borrando "%s" (%s, id=%d) con sus %d examen(es) y su banco…',
                $course->fullname, $course->shortname, $course->id, count($quizids)));
            delete_course($course, false);
            $summary['coursesDeleted']++;
        }
    }

    // ------------------------------------------------------------------
    // 4. Usuarios: borrado duro. delete_user() deja la fila con deleted=1
    //    y el username reciclado, así que después se elimina de verdad.
    // ------------------------------------------------------------------
    e2e_teardown_step('4/6  Usuarios (borrado duro, no el "deleted=1" de Moodle)');
    foreach ($userids as $userid) {
        $username = (string) $DB->get_field('user', 'username', ['id' => $userid], IGNORE_MISSING);
        if (e2e_delete_user_hard((int) $userid)) {
            $summary['usersDeleted']++;
            e2e_teardown_log(sprintf('Usuario "%s" (id=%d) eliminado de mdl_user, no solo marcado.',
                $username, $userid));
        }
    }

    // ------------------------------------------------------------------
    // 5. Barrido de huérfanos: filas de plugins cuyo intento/examen ya no
    //    existe (quedan si alguien borró un curso a mano desde la UI).
    // ------------------------------------------------------------------
    e2e_teardown_step('5/6  Huérfanos de los plugins');
    $summary['orphanRowsDeleted'] = e2e_delete_orphan_plugin_rows();
    e2e_teardown_log($summary['orphanRowsDeleted'] > 0
        ? sprintf('%d fila(s) apuntaban a intentos o exámenes inexistentes. Fuera.', $summary['orphanRowsDeleted'])
        : 'Ninguna fila huérfana. Las tablas de los plugins quedan limpias.');

    // ------------------------------------------------------------------
    // 6. Configuración que activó el seeder.
    // ------------------------------------------------------------------
    e2e_teardown_step('6/6  Configuración');
    $flag = get_config(E2E_PLUGIN, E2E_SEEDED_CONFIG_FLAG);
    $summary['configReverted'] = e2e_revert_seeded_config();
    if ($summary['configReverted']) {
        e2e_teardown_log('Revertidos los ajustes que activó el seeder: ' . $flag . '.');
        e2e_teardown_log('La key que escribe docker-entrypoint NO se toca: no la puso el seeder.');
    } else {
        e2e_teardown_log('El seeder no había tocado ningún ajuste: no hay nada que revertir.');
    }

    purge_all_caches();
    e2e_teardown_log('Cachés purgadas.');

    return $summary;
}

/**
 * Cuántas preguntas viven en los bancos de los cursos indicados.
 *
 * Sólo para poder decirlo en el resumen: delete_course() se encarga de
 * borrarlas, pero un teardown que no sabe cuántas había no puede afirmar que
 * la instancia quedó como estaba.
 *
 * @param int[] $courseids
 * @return int
 */
function e2e_count_course_questions(array $courseids): int {
    global $DB;

    if (!$courseids) {
        return 0;
    }

    $total = 0;
    foreach ($courseids as $courseid) {
        $contextids = [];
        $coursecontext = class_exists('\core\context\course')
            ? \core\context\course::instance($courseid, IGNORE_MISSING)
            : context_course::instance($courseid, IGNORE_MISSING);
        if ($coursecontext) {
            $contextids[] = $coursecontext->id;
            foreach ($coursecontext->get_child_contexts() as $child) {
                $contextids[] = $child->id;
            }
        }
        if (!$contextids) {
            continue;
        }

        list($insql, $params) = $DB->get_in_or_equal($contextids);
        // La ruta pregunta → categoría cambia de forma entre versiones
        // (question.category antes, question_bank_entries después), así que se
        // cuenta por la tabla que exista.
        if ($DB->get_manager()->table_exists('question_bank_entries')) {
            $total += (int) $DB->count_records_sql(
                "SELECT COUNT(1)
                   FROM {question_bank_entries} qbe
                   JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                  WHERE qc.contextid $insql", $params);
        } else {
            $total += (int) $DB->count_records_sql(
                "SELECT COUNT(1)
                   FROM {question} q
                   JOIN {question_categories} qc ON qc.id = q.category
                  WHERE qc.contextid $insql", $params);
        }
    }

    return $total;
}

/**
 * Filas del libro de notas asociadas a los exámenes sembrados.
 *
 * delete_course() borra los ítems de calificación, pero se cuentan y se borran
 * aquí para que el flujo 11 (anulación de nota) quede explícitamente deshecho
 * y contado en el resumen.
 *
 * @param int[] $quizids
 * @return int
 */
function e2e_delete_quiz_grade_rows(array $quizids): int {
    global $DB;

    if (!$quizids || !$DB->get_manager()->table_exists('grade_items')) {
        return 0;
    }

    list($qsql, $qparams) = $DB->get_in_or_equal($quizids);
    $itemids = $DB->get_fieldset_select(
        'grade_items', 'id',
        "itemtype = 'mod' AND itemmodule = 'quiz' AND iteminstance $qsql", $qparams
    );
    if (!$itemids) {
        return 0;
    }

    list($isql, $iparams) = $DB->get_in_or_equal($itemids);
    return e2e_delete_select('grade_grades', "itemid $isql", $iparams);
}

/**
 * Ids de los cursos a borrar.
 *
 * Condición normal: shortname exacto Y idnumber = E2E_MARKER. Las dos cosas.
 *
 * @param bool $includelegacy añadir el barrido por patrón de la versión vieja
 * @return int[]
 */
function e2e_target_course_ids(bool $includelegacy = false): array {
    global $DB;

    $ids = $DB->get_fieldset_select(
        'course',
        'id',
        'shortname = ? AND idnumber = ?',
        [E2E_COURSE_SHORTNAME, E2E_MARKER]
    );

    if ($includelegacy) {
        $ids = array_merge($ids, $DB->get_fieldset_select(
            'course',
            'id',
            $DB->sql_like('shortname', '?', false, true, false, '\\'),
            [E2E_LEGACY_COURSE_LIKE]
        ));
    }

    $ids = array_values(array_unique(array_map('intval', $ids)));

    // Nunca tocar el curso del sitio, pase lo que pase con los patrones.
    return array_values(array_filter($ids, static fn($id) => $id !== (int) SITEID));
}

/**
 * Ids de los usuarios a borrar.
 *
 * Condición normal: username exacto (profesor1 / estudiante1) Y la marca en el
 * idnumber. Sin la marca no se toca: es exactamente el caso de una cuenta
 * creada a mano por el evaluador antes de sembrar.
 *
 * @param bool $includelegacy añadir el barrido por patrón de la versión vieja
 * @return int[]
 */
function e2e_target_user_ids(bool $includelegacy = false): array {
    global $DB;

    $ids = $DB->get_fieldset_select(
        'user',
        'id',
        '(username = ? OR username = ?) AND idnumber = ?',
        [E2E_TEACHER_USERNAME, E2E_STUDENT_USERNAME, E2E_MARKER]
    );

    if ($includelegacy) {
        $ids = array_merge($ids, $DB->get_fieldset_select(
            'user',
            'id',
            $DB->sql_like('username', '?', false, true, false, '\\'),
            [E2E_LEGACY_USER_LIKE]
        ));
    }

    $ids = array_values(array_unique(array_map('intval', $ids)));

    // Blindaje: jamás el admin ni el guest, por muy raro que sea su username.
    $protected = [(int) get_admin()->id];
    $guestid = (int) $DB->get_field('user', 'id', ['username' => 'guest'], IGNORE_MISSING);
    if ($guestid) {
        $protected[] = $guestid;
    }

    return array_values(array_filter($ids, static fn($id) => !in_array($id, $protected, true)));
}

/**
 * Borrado duro de un usuario: Moodle primero (para que limpie notas, matrículas
 * y ficheros), y después la fila y sus satélites.
 *
 * @param int $userid
 * @return bool true si se borró algo.
 */
function e2e_delete_user_hard(int $userid): bool {
    global $DB;

    $user = $DB->get_record('user', ['id' => $userid]);
    if (!$user) {
        return false;
    }

    if (empty($user->deleted)) {
        // delete_user() se encarga de grade_grades, user_enrolments, blogs,
        // ficheros y eventos. Puede fallar en usuarios ya rotos: no abortar.
        try {
            delete_user($user);
        } catch (Throwable $e) {
            // Se sigue con el borrado manual de abajo.
            debugging('e2e teardown: delete_user falló para ' . $user->username . ': ' . $e->getMessage());
        }
    }

    // Contexto de usuario (deja huérfanas las filas de context si no se borra).
    $context = e2e_user_context($userid);
    if ($context) {
        $context->delete();
    }

    foreach ([
        'user_preferences', 'user_lastaccess', 'user_password_history',
        'user_password_resets', 'user_devices', 'user_enrolments',
        'role_assignments', 'sessions', 'grade_grades', 'quiz_attempts',
        'quiz_grades', 'quiz_overrides', 'external_tokens', 'logstore_standard_log',
    ] as $table) {
        if (!$DB->get_manager()->table_exists($table)) {
            continue;
        }
        try {
            $DB->delete_records($table, ['userid' => $userid]);
        } catch (Throwable $e) {
            debugging("e2e teardown: no se pudo limpiar $table para userid=$userid");
        }
    }

    $DB->delete_records('user', ['id' => $userid]);

    return true;
}

/**
 * Devuelve el contexto de usuario en la clase que exista según la versión.
 *
 * @param int $userid
 * @return context|null
 */
function e2e_user_context(int $userid) {
    if (class_exists('\core\context\user')) {
        return \core\context\user::instance($userid, IGNORE_MISSING) ?: null;
    }
    if (class_exists('context_user')) {
        return context_user::instance($userid, IGNORE_MISSING) ?: null;
    }
    return null;
}

/**
 * Filas de los plugins que apuntan a intentos/exámenes inexistentes.
 *
 * @return int Total borrado.
 */
function e2e_delete_orphan_plugin_rows(): int {
    global $DB;

    $total = 0;
    $byattempt = ['local_quiz_tools_focus', 'local_quiz_tools_wh_logs', 'quizaccess_gracepenalty_att'];
    foreach ($byattempt as $table) {
        $total += e2e_delete_select(
            $table,
            'attemptid IS NOT NULL AND attemptid NOT IN (SELECT id FROM {quiz_attempts})',
            []
        );
    }

    $total += e2e_delete_select(
        'quizaccess_gracepenalty',
        'quizid IS NOT NULL AND quizid NOT IN (SELECT id FROM {quiz})',
        []
    );

    return $total;
}

/**
 * Revierte la configuración que activó el seeder (y solo esa).
 *
 * @return bool
 */
function e2e_revert_seeded_config(): bool {
    $flag = get_config(E2E_PLUGIN, E2E_SEEDED_CONFIG_FLAG);
    if (empty($flag)) {
        return false;
    }

    // El seeder guarda en la bandera qué ajustes tocó, separados por coma.
    foreach (explode(',', (string) $flag) as $setting) {
        $setting = trim($setting);
        if ($setting !== '') {
            unset_config($setting, E2E_PLUGIN);
        }
    }
    unset_config(E2E_SEEDED_CONFIG_FLAG, E2E_PLUGIN);

    return true;
}

/**
 * delete_records_select tolerante: si la tabla no existe (plugin no instalado)
 * devuelve 0 en vez de reventar el teardown.
 *
 * @param string $table
 * @param string $select
 * @param array $params
 * @return int Filas borradas.
 */
function e2e_delete_select(string $table, string $select, array $params): int {
    global $DB;

    if (!$DB->get_manager()->table_exists($table)) {
        return 0;
    }

    $count = $DB->count_records_select($table, $select, $params);
    if ($count > 0) {
        $DB->delete_records_select($table, $select, $params);
    }

    return (int) $count;
}
