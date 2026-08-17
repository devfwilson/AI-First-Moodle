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

namespace quizaccess_gracepenalty;

use core\hook\output\before_standard_top_of_body_html_generation;
use core\output\notification;
use mod_quiz\quiz_attempt;
use question_display_options;

/**
 * Visibilidad de la penalización para el alumno (y para el profesor).
 *
 * Tres momentos, tres mensajes:
 *
 *   mod-quiz-attempt   (respondiendo)
 *       El temporizador del core cuenta hasta el final de la prórroga, porque
 *       la regla de acceso extendió el vencimiento del intento. Para el alumno
 *       eso es un único plazo indiferenciado: no puede saber en qué segundo su
 *       nota empieza a costarle un porcentaje. Aquí se pinta un aviso con
 *       cuenta atrás propia que distingue las dos fases, y que el módulo AMD
 *       `grace_notice` mantiene vivo sin recargar la página.
 *
 *   mod-quiz-summary   (resumen del intento, antes de enviar)
 *       Mismo aviso justo antes de pulsar "Enviar todo y terminar".
 *
 *   mod-quiz-review    (revisión del intento, después de enviar)
 *       Desglose: nota bruta, descuento aplicado y nota final. Es
 *       imprescindible porque, al descontar sobre sumgrades, la suma de las
 *       marcas por pregunta deja de cuadrar con la nota del intento; sin este
 *       desglose el alumno vería una resta inexplicable.
 *
 * POR QUÉ SERVIDOR *Y* JAVASCRIPT: el HTML que se pinta aquí ya es correcto en
 * el instante del render y funciona con JS desactivado, pero se queda congelado.
 * El módulo AMD lo actualiza cada segundo y marca el temporizador del core al
 * entrar en la prórroga. Si el JS falla, el alumno conserva el aviso estático:
 * degradación, no pantalla en blanco.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {

    /** @var string[] Páginas en las que este plugin tiene algo que decir. */
    private const PAGETYPES = [
        'mod-quiz-attempt',
        'mod-quiz-summary',
        'mod-quiz-review',
    ];

    /** @var string Id del contenedor que refresca el módulo AMD. */
    private const LIVE_ID = 'quizaccess-gracepenalty-live';

    /** @var string Id del aviso de la página de revisión. */
    private const REVIEW_ID = 'quizaccess-gracepenalty-review';

    /**
     * Callback registrado en db/hooks.php.
     *
     * @param before_standard_top_of_body_html_generation $hook
     */
    public static function before_standard_top_of_body_html_generation(
        before_standard_top_of_body_html_generation $hook
    ): void {
        global $PAGE;

        if (during_initial_install() || !isset($PAGE) || !$PAGE->has_set_url()) {
            return;
        }

        // Este hook corre en TODAS las páginas del sitio. Lo primero es el
        // descarte más barato posible: comparar una cadena ya calculada.
        // $PAGE->pagetype se deriva del script: /mod/quiz/review.php -> mod-quiz-review.
        if (!in_array($PAGE->pagetype, self::PAGETYPES, true)) {
            return;
        }

        if (!settings_manager::show_notice_to_student()) {
            return;
        }

        $html = '';
        try {
            if ($PAGE->pagetype === 'mod-quiz-review') {
                $html = self::review_notice();
            } else {
                $html = self::in_progress_notice();
            }
        } catch (\Throwable $e) {
            // Nunca romper el render de una página del examen por un aviso.
            debugging('quizaccess_gracepenalty: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return;
        }

        if ($html !== '') {
            $hook->add_html($html);
        }
    }

    /**
     * Aviso durante el intento, en sus dos fases.
     *
     * Se pinta desde el primer segundo del intento, no solo al entrar en la
     * prórroga: saber de antemano cuándo empieza a correr el descuento es parte
     * de que la penalización sea defendible.
     *
     * @return string HTML, o cadena vacía si no aplica
     */
    private static function in_progress_notice(): string {
        global $PAGE;

        $attemptid = optional_param('attempt', 0, PARAM_INT);
        if (!$attemptid) {
            return '';
        }

        $attemptobj = quiz_attempt::create($attemptid);

        // Solo al dueño del intento, y solo si sigue abierto.
        if (!$attemptobj->is_own_attempt() || $attemptobj->is_preview()) {
            return '';
        }
        if (!in_array($attemptobj->get_state(), [quiz_attempt::IN_PROGRESS, quiz_attempt::OVERDUE], true)) {
            return '';
        }

        $settings = settings_manager::get_quiz_settings((int) $attemptobj->get_quizid());
        if (!$settings->enabled || (float) $settings->penaltypercent <= 0) {
            return '';
        }

        // ¿Cuándo empieza a correr la penalización? En el vencimiento NOMINAL,
        // no en el que marca el temporizador del core (que ya está extendido).
        $attempt = $attemptobj->get_attempt();
        $duedate = penalty_manager::get_due_date($attempt, $attemptobj->get_quiz());
        if ($duedate === null) {
            return '';
        }

        $now = time();
        $tolerance = settings_manager::tolerance_seconds();
        $graceend = $duedate + (int) $settings->graceperiod;
        $progressive = $settings->penaltymode === settings_manager::MODE_PROGRESSIVE;
        $penalty = format_float((float) $settings->penaltypercent, 1, true, true);

        // Estado en el momento del render. El AMD lo recalcula cada segundo;
        // esto es lo que se ve si el JS no llega a arrancar.
        $ingrace = $now > $duedate + $tolerance;

        if ($ingrace) {
            $message = get_string(
                $progressive ? 'ingracewarningprogressive' : 'ingracewarning',
                'quizaccess_gracepenalty',
                (object) [
                    'penalty' => $penalty,
                    'late'    => format_time($now - $duedate),
                    'left'    => format_time(max(0, $graceend - $now)),
                ]
            );
        } else {
            $message = get_string(
                $progressive ? 'beforegracenoticeprogressive' : 'beforegracenotice',
                'quizaccess_gracepenalty',
                (object) [
                    'penalty'     => $penalty,
                    'left'        => format_time(max(0, $duedate - $now)),
                    'graceperiod' => format_time((int) $settings->graceperiod),
                ]
            );
        }

        // El módulo mantiene vivo el contador y marca el temporizador del core
        // en cuanto empieza la prórroga.
        $PAGE->requires->js_call_amd('quizaccess_gracepenalty/grace_notice', 'init', [[
            'containerId' => self::LIVE_ID,
            'serverNow'   => $now,
            'dueDate'     => $duedate,
            'graceEnd'    => $graceend,
            'tolerance'   => $tolerance,
            'progressive' => $progressive,
            'penalty'     => $penalty,
            'graceperiod' => format_time((int) $settings->graceperiod),
        ]]);

        return self::render(
            $ingrace ? notification::NOTIFY_WARNING : notification::NOTIFY_INFO,
            $message,
            [
                'id' => self::LIVE_ID,
                'data-gracepenalty-state' => $ingrace ? 'grace' : 'normal',
            ]
        );
    }

    /**
     * Desglose de la penalización en la página de revisión.
     *
     * @return string HTML, o cadena vacía si no hay nada que mostrar
     */
    private static function review_notice(): string {
        global $CFG;

        // quiz_rescale_grade() vive en locallib.php, que no está autoloaded.
        // En la práctica review.php ya lo incluyó, pero el hook también corre en
        // peticiones donde no podemos darlo por hecho.
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $attemptid = optional_param('attempt', 0, PARAM_INT);
        if (!$attemptid) {
            return '';
        }

        // ------------------------------------------------------------------
        // Autocuración antes de leer la bitácora.
        //
        // El camino normal es el observer de eventos, pero depender solo de él
        // deja huecos reales: db/events.php únicamente se relee al actualizar el
        // plugin (una instalación que no haya corrido el upgrade se queda con
        // los observers viejos), y attempt_graded no es fiable cuando el examen
        // espera corrección manual. El síntoma es el peor posible: una entrega
        // tardía que se queda sin descuento y sin ninguna señal de por qué.
        //
        // reconcile() es idempotente y no escribe nada si no hay nada que
        // cambiar, así que llamarlo al abrir la revisión sale gratis en el caso
        // normal y repara el estado en el que no lo es. La nota que se ve aquí
        // es siempre la correcta, venga de donde venga.
        // ------------------------------------------------------------------
        penalty_manager::reconcile($attemptid);

        $log = penalty_manager::get_applied_penalty($attemptid);
        $pending = $log ? null : penalty_manager::get_pending_penalty($attemptid);
        if (!$log && !$pending) {
            return '';
        }

        $attemptobj = quiz_attempt::create($attemptid);

        // Quien no puede revisar el intento no debería ver ni el aviso.
        if (!$attemptobj->is_own_attempt() && !$attemptobj->has_capability('mod/quiz:viewreports')) {
            return '';
        }

        // Entregó tarde, pero el examen espera corrección manual: todavía no hay
        // nota que descontar. Callar hasta que el profesor corrija dejaría al
        // alumno sin saber que su entrega ya le va a costar un porcentaje.
        if ($pending) {
            self::reposition_review_notice();
            return self::render(
                notification::NOTIFY_WARNING,
                get_string('reviewnoticepending', 'quizaccess_gracepenalty', (object) [
                    'penalty' => format_float((float) $pending->penaltypercent, 1, true, true),
                    'late'    => format_time((int) $pending->secondslate),
                ]),
                ['id' => self::REVIEW_ID, 'data-gracepenalty-state' => 'pending']
            );
        }

        $quiz = $attemptobj->get_quiz();
        $options = $attemptobj->get_display_options(true);

        $a = (object) [
            'penalty' => format_float((float) $log->penaltypercent, 1, true, true),
            'late'    => format_time((int) $log->secondslate),
        ];

        // Las cifras solo si el alumno tiene permitido ver notas ahora mismo;
        // si las opciones de revisión las ocultan, se explica el descuento sin
        // filtrar la calificación.
        if ($options->marks >= question_display_options::MARK_AND_MAX && quiz_has_grades($quiz)) {
            $a->rawgrade = quiz_rescale_grade((float) $log->rawsumgrades, $quiz, true);
            $a->finalgrade = quiz_rescale_grade((float) $log->penalizedsumgrades, $quiz, true);
            $a->maxgrade = quiz_format_grade($quiz, $quiz->grade);
            $message = get_string('reviewnoticewithgrades', 'quizaccess_gracepenalty', $a);
        } else {
            $message = get_string('reviewnotice', 'quizaccess_gracepenalty', $a);
        }

        self::reposition_review_notice();

        return self::render(notification::NOTIFY_WARNING, $message, [
            'id' => self::REVIEW_ID,
            'data-gracepenalty-state' => 'applied',
        ]);
    }

    /**
     * Baja el aviso de la revisión al cuerpo de la página.
     *
     * Mismo problema que durante el intento: el hook inyecta al principio del
     * <body>, por encima de la cabecera, y en la pantalla de revisión —que
     * arranca ya desplazada hacia la tabla de resultados— el aviso queda
     * cortado en el borde superior. El JS lo recoloca junto al contenido; sin
     * JS se queda donde estaba, que es exactamente el comportamiento de antes.
     */
    private static function reposition_review_notice(): void {
        global $PAGE;

        $PAGE->requires->js_call_amd(
            'quizaccess_gracepenalty/grace_notice',
            'reposition',
            [self::REVIEW_ID]
        );
    }

    /**
     * Envuelve el mensaje en la notificación estándar de Moodle.
     *
     * Se usa $OUTPUT->render() en vez de construir el HTML a mano para heredar
     * el tema, los colores de estado y la accesibilidad (role="alert").
     *
     * El texto va en un hijo marcado con data-region para que el AMD pueda
     * reemplazarlo sin volver a construir la notificación entera.
     *
     * @param string $type notification::NOTIFY_*
     * @param string $message
     * @param array $attributes atributos extra del contenedor
     * @return string
     */
    private static function render(string $type, string $message, array $attributes = []): string {
        global $OUTPUT;

        $notification = new notification(
            \html_writer::span($message, '', ['data-region' => 'gracepenalty-message']),
            $type
        );
        $notification->set_show_closebutton(false);

        return \html_writer::div(
            $OUTPUT->render($notification),
            'quizaccess-gracepenalty-notice',
            $attributes
        );
    }
}
