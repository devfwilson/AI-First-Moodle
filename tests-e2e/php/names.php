<?php
// This file is part of the Moodle QA technical test (Phase 5 E2E).
//
// Inventario ÚNICO de lo que el entorno E2E crea en Moodle.
//
// Es el contrato entre seed.php y teardown_lib.php: el seeder no crea nada que
// no esté declarado aquí, y el teardown borra exactamente esta lista (más los
// restos de corridas anteriores, ver E2E_LEGACY_*). Si algún día el seeder
// necesita otro artefacto, se declara aquí primero.

defined('MOODLE_INTERNAL') || die();

// --- Curso (uno solo) -------------------------------------------------------
define('E2E_COURSE_SHORTNAME', 'QA-EXAMENES');
define('E2E_COURSE_FULLNAME', 'Curso QA Exámenes');

// --- Usuarios (dos: profesor y estudiante) ----------------------------------
define('E2E_TEACHER_USERNAME', 'profesor1');
define('E2E_STUDENT_USERNAME', 'estudiante1');
define('E2E_PASSWORD', 'Moodle1*');

// --- Exámenes (dos) ---------------------------------------------------------
//
//   1. Examen Demo       → 45 s de límite, prórroga de 60 s, 3 intentos.
//                          Varios tipos de pregunta, INCLUIDO ensayo: es el
//                          que ejercita los 4 cambios del mes y la corrección
//                          manual del flujo 10.
//   2. Examen Restringido→ contraseña + ventana de fechas, sin límite de
//                          tiempo, 3 intentos. Varios tipos, SIN ensayo: así
//                          todo se autocalifica y la nota esperada es exacta.
define('E2E_DEMO_QUIZ_NAME', 'Examen Demo');
define('E2E_LOCKED_QUIZ_NAME', 'Examen con Contraseña');
define('E2E_QUIZ_PASSWORD', 'secreto123');

// Categoría hija de la que tira la pregunta ALEATORIA del examen restringido
// (flujo 3 del scope). Vive aparte de las preguntas fijas a propósito: si el
// sorteo pudiera caer sobre una pregunta que ya está en otra ranura, la nota
// esperada dejaría de ser predecible y el assert de autocalificación tendría
// que aflojarse hasta no probar nada.
define('E2E_RANDOM_CATEGORY_NAME', 'Comodines E2E');

// --- Marca de propiedad -----------------------------------------------------
// Se escribe en el idnumber del curso y de los dos usuarios. El teardown exige
// esta marca ADEMÁS del nombre exacto: si alguien creó a mano un usuario que se
// llame igual, no lleva la marca y no se borra. Es lo que impide que la
// limpieza se lleve por delante datos que el seeder no creó.
define('E2E_MARKER', 'E2E-QA-SEED');

// --- Rastro del seeder en la configuración ----------------------------------
// El seeder solo revierte lo que él mismo activó; esta bandera lo registra.
define('E2E_PLUGIN', 'local_quiz_tools');
define('E2E_SEEDED_CONFIG_FLAG', 'e2eseededconfig');

// --- Plugin del Cambio 4 ----------------------------------------------------
define('E2E_GRACEPENALTY_PLUGIN', 'quizaccess_gracepenalty');
// Margen de cortesía del plugin: por debajo de él NO se penaliza. La suite
// necesita conocerlo para cruzar el límite de verdad y no quedarse dentro.
define('E2E_GRACEPENALTY_DEFAULT_TOLERANCE', 5);

// --- Restos de corridas anteriores (limpieza OPCIONAL) ----------------------
// La fase 5 previa creaba cursos y usuarios con un tag por corrida
// (E2E_20260816204904_hcrd, E2E_DEBUG001, …). Barrerlos por patrón es
// peligroso: un usuario ajeno cuyo nombre empiece por "e2e" caería con ellos.
// Por eso solo se hace con `npm run teardown -- --legacy`, nunca por defecto.
define('E2E_LEGACY_COURSE_LIKE', 'E2E\_%');
define('E2E_LEGACY_USER_LIKE', 'e2e\_%');

/**
 * Ventana de fechas del examen restringido (flujo 12 del scope).
 *
 * Fechas fijas y no relativas a hoy: el enunciado las pide así y una fecha
 * fija es reproducible entre máquinas. La contrapartida es que fuera de esa
 * ventana el examen queda cerrado; el seeder lo avisa en su bitácora y los
 * specs que necesitan entrar se saltan diciendo por qué, en vez de fallar
 * culpando a la contraseña.
 *
 * @return array{0: int, 1: int} [apertura, cierre] en timestamps
 */
function e2e_dates_window(): array {
    return [
        make_timestamp(2026, 8, 17, 0, 0),
        make_timestamp(2026, 8, 30, 23, 59),
    ];
}

/**
 * Nombres de todos los exámenes que crea el seeder.
 *
 * @return string[]
 */
function e2e_quiz_names(): array {
    return [E2E_DEMO_QUIZ_NAME, E2E_LOCKED_QUIZ_NAME];
}

/**
 * Preguntas del banco del Examen Demo (flujo 2 del scope: 6 tipos).
 *
 * Las tres primeras van al examen; las otras tres se quedan en el banco, que
 * es justo lo que pide el flujo 2: poder CREAR preguntas de varios tipos.
 *
 * @return array<string, string> qtype => nombre visible
 */
function e2e_question_names(): array {
    return [
        'truefalse'   => 'TF Tierra',
        'essay'       => 'Ensayo Algoritmo',
        'multichoice' => 'MC Tipado',
        'shortanswer' => 'SA Capital',
        'numerical'   => 'NUM Suma',
        'match'       => 'MATCH Tecnologías',
    ];
}

/**
 * Preguntas del Examen con Contraseña: varios tipos y NINGÚN ensayo.
 *
 * Sin ensayo, el examen se autocalifica entero y el spec puede afirmar la nota
 * EXACTA en vez de conformarse con "hay una tabla".
 *
 * @return array<string, string>
 */
function e2e_locked_question_names(): array {
    return [
        'multichoice' => 'RES Opción Múltiple',
        'shortanswer' => 'RES Respuesta Corta',
        'numerical'   => 'RES Numérica',
    ];
}

/**
 * Comodines: el pozo del que sale la pregunta ALEATORIA.
 *
 * Las dos son verdadero/falso con respuesta correcta "Verdadero". Que
 * coincidan no es pereza: el spec no sabe cuál le va a tocar, así que la única
 * forma de poder afirmar la nota final es que cualquiera de las candidatas se
 * responda igual y valga lo mismo.
 *
 * @return array<string, string>
 */
function e2e_random_pool_names(): array {
    return [
        'agua'  => 'RND Agua hierve',
        'bucle' => 'RND Bucle repite',
    ];
}

/**
 * Pares del emparejamiento, en el orden en que se guardan.
 *
 * @return array<int, array{text: string, answer: string}>
 */
function e2e_match_pairs(): array {
    return [
        ['text' => 'HTML', 'answer' => 'Marcación'],
        ['text' => 'CSS', 'answer' => 'Estilos'],
        ['text' => 'JS', 'answer' => 'Comportamiento'],
    ];
}

/**
 * Opciones de revisión de los dos exámenes.
 *
 * El alumno ve su calificación y puede revisar su intento al terminar, pero NO
 * ve cuál era la respuesta correcta.
 *
 * Se apaga en los TRES momentos, no solo en "inmediatamente después": la
 * ventana de "inmediatamente" dura 2 minutos, así que restringir solo esa
 * haría que el mismo test pasara o fallara según lo cargada que estuviera la
 * máquina. Un test que depende del reloj no es un test.
 *
 * @return array<string, string[]> momento => casillas encendidas
 */
function e2e_review_options(): array {
    $on = ['attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'overallfeedback'];
    // Apagadas en todos los momentos: rightanswer y generalfeedback.
    return ['immediately' => $on, 'open' => $on, 'closed' => $on];
}
