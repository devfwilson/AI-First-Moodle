<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_quiz_tools;

use core\hook\output\before_footer_html_generation;
use mod_quiz\quiz_attempt;
use moodle_url;

/**
 * Punto único de inyección de JavaScript del plugin.
 *
 * Decide, según la página que se está renderizando, qué módulo AMD encolar.
 * No emite HTML: solo usa $PAGE->requires->js_call_amd(), que el hook permite
 * porque se dispara "before JS is finalized".
 *
 * Mapa de páginas:
 *   mod-quiz-attempt         -> focus_tracker  (Cambio 2, captura)
 *   mod-quiz-review          -> focus_report   (Cambio 2, lectura por intento)
 *   mod-quiz-reviewquestion  -> focus_report   (Cambio 2, lectura por intento)
 *   mod-quiz-report          -> focus_report   (Cambio 2, tabla de intentos)
 *                             + ai_grader      (Cambio 1, informe de calificación)
 *   mod-quiz-comment         -> ai_grader      (Cambio 1, popup de comentario)
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {

    /** @var bool Evita doble inyección si el hook y el callback legacy corren juntos. */
    private static bool $injected = false;

    /**
     * Callback registrado en db/hooks.php (Moodle >= 4.4).
     *
     * @param before_footer_html_generation $hook
     */
    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        self::inject_page_javascript();
    }

    /**
     * Lógica compartida por el hook moderno y el callback legacy de lib.php.
     */
    public static function inject_page_javascript(): void {
        global $PAGE;

        if (self::$injected) {
            return;
        }
        if (during_initial_install() || !isset($PAGE) || !$PAGE->has_set_url()) {
            return;
        }

        // $PAGE->pagetype se deriva del script: /mod/quiz/attempt.php -> mod-quiz-attempt.
        // Ni attempt.php ni report.php llaman a set_pagetype(), así que TODOS los
        // informes del quiz comparten 'mod-quiz-report' (ya no hace falta mirar
        // ?mode=: el JS decide solo, y así seguimos funcionando aunque cambien
        // los parámetros de la URL entre versiones).
        switch ($PAGE->pagetype) {
            case 'mod-quiz-attempt':
                self::$injected = true;
                self::inject_focus_tracker();
                break;

            case 'mod-quiz-review':
            case 'mod-quiz-reviewquestion':
                self::$injected = true;
                self::inject_focus_for_single_attempt();
                break;

            case 'mod-quiz-report':
                self::$injected = true;
                self::inject_focus_for_attempts_table();
                self::inject_ai_grader();
                break;

            case 'mod-quiz-comment':
                self::$injected = true;
                self::inject_ai_grader();
                break;
        }
    }

    /**
     * ¿Estamos en modo desarrollador? Se pasa al JS para que registre trazas.
     *
     * @return bool
     */
    private static function debug_enabled(): bool {
        global $CFG;
        return !empty($CFG->debugdeveloper);
    }

    // ------------------------------------------------------------------
    // Cambio 2 (captura): pérdida de foco durante el intento.
    // ------------------------------------------------------------------

    /**
     * Encola el tracker de foco, solo en un intento vivo y solo para su dueño.
     */
    private static function inject_focus_tracker(): void {
        global $PAGE, $USER;

        if (!util::get_bool('enablefocustracking')) {
            return;
        }

        // attempt.php hace $PAGE->set_url($attemptobj->attempt_url(...)), y
        // attempt_url() siempre mete 'attempt' y 'cmid' en la URL.
        $attemptid = (int) $PAGE->url->get_param('attempt');
        if (!$attemptid) {
            $attemptid = optional_param('attempt', 0, PARAM_INT);
        }
        if (!$attemptid) {
            return;
        }

        try {
            $attemptobj = quiz_attempt::create($attemptid);
        } catch (\moodle_exception $e) {
            return;
        }

        // Solo el alumno que rinde su propio intento.
        if ((int) $attemptobj->get_userid() !== (int) $USER->id) {
            return;
        }
        if ($attemptobj->is_finished()) {
            return;
        }
        // Las vistas previas del docente NO son datos reales, y además quiz
        // las borra periódicamente (quiz_delete_previews()), lo que dejaría
        // filas huérfanas en nuestra tabla.
        if ($attemptobj->is_preview()) {
            return;
        }

        $context = $attemptobj->get_quizobj()->get_context();
        if (!has_capability('local/quiz_tools:trackfocus', $context)) {
            return;
        }

        $PAGE->requires->js_call_amd('local_quiz_tools/focus_tracker', 'init', [[
            'endpoint'  => (new moodle_url('/local/quiz_tools/ajax.php'))->out(false),
            'sesskey'   => sesskey(),
            'attemptid' => $attemptid,
            // Ventana en ms para colapsar blur + visibilitychange en un solo evento.
            'debounce'  => 1000,
            'showbadge' => util::get_bool('showfocusbadge'),
            'debug'     => self::debug_enabled(),
            'initial'   => focus_tracker::get_count($attemptid),
            'strings'   => [
                'badge'   => get_string('focusbadge', 'local_quiz_tools'),
                'warning' => get_string('focuswarning', 'local_quiz_tools'),
            ],
        ]]);
    }

    // ------------------------------------------------------------------
    // Cambio 2 (lectura): mostrar el conteo al profesor.
    // ------------------------------------------------------------------

    /**
     * Strings comunes de las vistas de lectura del conteo de foco.
     *
     * @return array
     */
    private static function focus_report_strings(): array {
        return [
            'label' => get_string('focuscolumn', 'local_quiz_tools'),
            'flag'  => get_string('focusflagged', 'local_quiz_tools'),
            'title' => get_string('focuscolumnhelp', 'local_quiz_tools'),
        ];
    }

    /**
     * review.php / reviewquestion.php: añade una fila a la tabla resumen.
     */
    private static function inject_focus_for_single_attempt(): void {
        global $PAGE, $USER;

        if (!util::get_bool('enablefocustracking')) {
            return;
        }

        $attemptid = (int) $PAGE->url->get_param('attempt');
        if (!$attemptid) {
            $attemptid = optional_param('attempt', 0, PARAM_INT);
        }
        if (!$attemptid) {
            return;
        }

        try {
            $attemptobj = quiz_attempt::create($attemptid);
        } catch (\moodle_exception $e) {
            return;
        }

        $context = $attemptobj->get_quizobj()->get_context();

        // Es una señal PARA EL DOCENTE: el alumno no la ve en su propia revisión.
        if (!has_capability('local/quiz_tools:viewfocus', $context)) {
            return;
        }
        if ((int) $attemptobj->get_userid() === (int) $USER->id
                && !has_capability('mod/quiz:viewreports', $context)) {
            return;
        }

        $PAGE->requires->js_call_amd('local_quiz_tools/focus_report', 'initAttempt', [[
            'count'     => focus_tracker::get_count($attemptid),
            'threshold' => util::focus_threshold(),
            'debug'     => self::debug_enabled(),
            'strings'   => self::focus_report_strings(),
        ]]);
    }

    /**
     * report.php: añade la columna de pérdidas de foco a la tabla de intentos.
     *
     * Los conteos se calculan aquí, en UNA consulta, y viajan al JS dentro de
     * la llamada AMD. Así la tabla no necesita un round-trip extra ni hay
     * riesgo de que la columna aparezca a destiempo.
     */
    private static function inject_focus_for_attempts_table(): void {
        global $PAGE;

        if (!util::get_bool('enablefocustracking')) {
            return;
        }
        if (empty($PAGE->cm) || $PAGE->cm->modname !== 'quiz') {
            return;
        }
        if (!has_capability('local/quiz_tools:viewfocus', $PAGE->context)) {
            return;
        }

        $counts = focus_tracker::get_counts_for_quiz((int) $PAGE->cm->instance);

        $PAGE->requires->js_call_amd('local_quiz_tools/focus_report', 'initTable', [[
            // Se envía como objeto: en JS las claves se leen como strings.
            'counts'    => (object) $counts,
            'threshold' => util::focus_threshold(),
            'debug'     => self::debug_enabled(),
            'strings'   => self::focus_report_strings(),
        ]]);
    }

    // ------------------------------------------------------------------
    // Cambio 1: sugerencia de nota con IA en la calificación manual.
    // ------------------------------------------------------------------

    /**
     * Encola el asistente de calificación en las pantallas de corrección manual.
     *
     * A diferencia de la versión anterior, NO se filtra por ?mode=grading ni por
     * la presencia de ?slot=: esos parámetros no son iguales en report.php y en
     * comment.php, y era la razón por la que el panel no aparecía. El módulo AMD
     * se auto-descarta en cuanto no encuentra un campo de nota manual editable,
     * que es la condición que de verdad importa.
     */
    private static function inject_ai_grader(): void {
        global $PAGE;

        if (!util::get_bool('enableaigrading')) {
            return;
        }

        $context = $PAGE->context;
        if (!has_capability('mod/quiz:grade', $context)
                || !has_capability('local/quiz_tools:useaigrader', $context)) {
            return;
        }

        $PAGE->requires->js_call_amd('local_quiz_tools/ai_grader', 'init', [[
            'endpoint' => (new moodle_url('/local/quiz_tools/ajax.php'))->out(false),
            'sesskey'  => sesskey(),
            'debug'    => self::debug_enabled(),
            // Arrancar solo al abrir la pantalla, sin clic. Configurable:
            // son llamadas de pago que se disparan sin intervencion humana.
            'autosuggest' => util::get_bool('aiautosuggest'),
            'strings'  => [
                'button'     => get_string('aisuggest', 'local_quiz_tools'),
                'regenerate' => get_string('airegenerate', 'local_quiz_tools'),
                'cached'     => get_string('aicached', 'local_quiz_tools'),
                'loading'    => get_string('ailoading', 'local_quiz_tools'),
                'suggested'  => get_string('aisuggested', 'local_quiz_tools'),
                'applymark'  => get_string('aiapplymark', 'local_quiz_tools'),
                'applyfb'    => get_string('aiapplyfeedback', 'local_quiz_tools'),
                'disclaimer' => get_string('aidisclaimer', 'local_quiz_tools'),
                'error'      => get_string('aierror', 'local_quiz_tools'),
            ],
        ]]);
    }
}
