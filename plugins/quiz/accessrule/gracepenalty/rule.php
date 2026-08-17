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

use mod_quiz\form\preflight_check_form;
use mod_quiz\local\access_rule_base;
use mod_quiz\quiz_settings;
use quizaccess_gracepenalty\penalty_manager;
use quizaccess_gracepenalty\settings_manager;

/**
 * Regla de acceso: prórroga penalizada tras el límite de tiempo (Cambio 4).
 *
 * ---------------------------------------------------------------------------
 * QUÉ PROBLEMA RESUELVE, Y POR QUÉ NO VALE EL PERÍODO DE GRACIA NATIVO
 *
 * El período de gracia de Moodle (`overduehandling = graceperiod`) deja al
 * alumno en un limbo: el intento pasa a estado `overdue` y a partir de ahí lo
 * ÚNICO que puede hacer es pulsar "Enviar todo y terminar". No puede responder
 * ni una pregunta más. Y si no pulsa nada, el cron **abandona** el intento: no
 * lo envía (ver `quiz_attempt::handle_if_time_expired()`).
 *
 * Penalizar un 10% por una ventana en la que no se puede trabajar no tiene
 * sentido: al alumno no le aporta nada y se le cobra igual.
 *
 * Lo que implementa este plugin es una **prórroga real**:
 *
 *   |<------- límite de tiempo ------->|<----- gracia ----->|
 *   inicio                          vencimiento          autoenvío
 *                                   nominal
 *   \_____ se responde, sin penalización ____/\__ se SIGUE respondiendo,
 *                                                 con penalización ___/
 *
 *   - Al agotarse el límite, el intento NO se cierra: el alumno sigue
 *     respondiendo durante el período de gracia.
 *   - Entregue cuando entregue dentro de la gracia, se le descuenta el
 *     porcentaje configurado.
 *   - Si se agota también la gracia, el intento **se auto-envía** con la
 *     penalización aplicada. No se abandona: sigue contando.
 *
 * ---------------------------------------------------------------------------
 * CÓMO SE CONSIGUE SIN TOCAR EL CORE
 *
 * `access_manager::get_end_time()` toma el **mínimo** de los `end_time()` de
 * todas las reglas activas, así que no basta con devolver una hora más tardía:
 * `quizaccess_timelimit` seguiría ganando con la suya. La vía soportada es
 * `get_superceded_rules()`, el mecanismo con el que una regla declara que
 * sustituye a otra; el core entonces descarta `quizaccess_timelimit` y solo
 * queda la nuestra.
 *
 * A partir de ahí, el vencimiento efectivo del intento pasa a ser
 * `timestart + timelimit + gracia` en TODA la cadena del core, sin parchear
 * nada:
 *
 *   - `quiz_attempt_save_started()` guarda ese valor en `timecheckstate`, que
 *     es lo que hace que el cron despierte en el momento correcto.
 *   - `quiz_attempt::handle_if_time_expired()` lo consulta para decidir cuándo
 *     cerrar el intento; con `overduehandling = autosubmit`, lo auto-envía.
 *   - `attempt.php` lo usa para el temporizador que ve el alumno.
 *
 * Al heredar la responsabilidad de `quizaccess_timelimit`, esta regla asume
 * también su confirmación previa ("este cuestionario tiene un límite de
 * tiempo"): si no la replicáramos, desaparecería del formulario de inicio.
 *
 * La penalización se mide siempre contra el vencimiento **nominal**
 * (`timestart + timelimit`), no contra el extendido. Ese cálculo vive en
 * penalty_manager.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quizaccess_gracepenalty extends access_rule_base {

    /**
     * Instancia la regla solo si este cuestionario la tiene activada.
     *
     * @param quiz_settings $quizobj
     * @param int $timenow
     * @param bool $canignoretimelimits
     * @return self|null
     */
    public static function make(quiz_settings $quizobj, $timenow, $canignoretimelimits) {
        $quiz = $quizobj->get_quiz();
        $settings = settings_manager::from_quiz_object($quiz);

        if (!$settings->enabled || $settings->graceperiod <= 0) {
            return null;
        }

        // Sin límite de tiempo no hay nada que prorrogar, y superseder a
        // quizaccess_timelimit sería absurdo porque ni siquiera está activa.
        if (empty($quiz->timelimit)) {
            return null;
        }

        // El profesor que puede saltarse los límites de tiempo no tiene
        // vencimiento; extender algo que no existe rompería el temporizador de
        // sus previsualizaciones.
        if ($canignoretimelimits) {
            return null;
        }

        return new self($quizobj, $timenow);
    }

    /**
     * Declara que esta regla sustituye a la del límite de tiempo.
     *
     * Es LA pieza clave del plugin. Sin esto, `access_manager::get_end_time()`
     * seguiría cogiendo el mínimo y el intento se cerraría en el vencimiento
     * nominal: no habría prórroga que penalizar.
     *
     * Al sustituirla heredamos sus dos responsabilidades —el vencimiento y la
     * confirmación previa— y las reimplementamos abajo.
     *
     * @return string[]
     */
    public function get_superceded_rules() {
        return ['timelimit'];
    }

    /**
     * Vencimiento efectivo del intento: límite de tiempo + período de gracia.
     *
     * Es lo que hace que el alumno pueda seguir respondiendo durante la gracia
     * y que el auto-envío ocurra al final de ella, no antes.
     *
     * @param stdClass $attempt fila de quiz_attempts
     * @return int|false
     */
    public function end_time($attempt) {
        $settings = settings_manager::from_quiz_object($this->quiz);

        $timedue = $attempt->timestart + $this->quiz->timelimit + $settings->graceperiod;

        // La fecha de cierre del cuestionario sigue mandando: la prórroga no
        // puede empujar una entrega más allá del cierre del examen.
        if ($this->quiz->timeclose) {
            $timedue = min($timedue, $this->quiz->timeclose);
        }

        return $timedue;
    }

    /**
     * Segundos que el temporizador del alumno muestra como restantes.
     *
     * Devuelve el tiempo hasta el FINAL de la gracia, no hasta el vencimiento
     * nominal, y esto no es negociable: el JS del core envía el intento en
     * cuanto la cuenta atrás llega a cero. Si devolviéramos el tiempo nominal,
     * el navegador entregaría al agotarse el límite y la prórroga no existiría.
     *
     * El aviso de "estás en período de gracia" lo da hook_callbacks al
     * renderizar la página, y el desglose se ve al revisar.
     *
     * @param stdClass $attempt
     * @param int $timenow
     * @return int|false
     */
    public function time_left_display($attempt, $timenow) {
        $endtime = $this->end_time($attempt);

        // Misma salvaguarda que quizaccess_timelimit: en una previsualización
        // ya vencida no se muestra un contador en negativo.
        if ($attempt->preview && $timenow > $endtime) {
            return false;
        }

        return $endtime - $timenow;
    }

    /**
     * Texto que ve el alumno en la página del examen, antes de empezar.
     *
     * Anunciar la penalización ANTES es parte del requisito de visibilidad: una
     * nota que baja sin aviso previo es indefendible. Además sustituye al texto
     * de `quizaccess_timelimit`, que ya no se muestra porque la hemos
     * superseded: el límite de tiempo tiene que seguir apareciendo aquí.
     *
     * @return array|string
     */
    public function description() {
        $settings = settings_manager::from_quiz_object($this->quiz);

        $messages = [];

        // 1. El límite de tiempo, que ya nadie más va a anunciar.
        $messages[] = get_string(
            'quiztimelimit',
            'quizaccess_timelimit',
            format_time((int) $this->quiz->timelimit)
        );

        // 2. La prórroga penalizada.
        $a = (object) [
            'penalty'     => format_float((float) $settings->penaltypercent, 1, true, true),
            'graceperiod' => format_time((int) $settings->graceperiod),
            'maxpenalty'  => format_float((float) $settings->maxpenalty, 1, true, true),
        ];

        $key = $settings->penaltymode === settings_manager::MODE_PROGRESSIVE
            ? 'descriptionprogressive'
            : 'descriptionfixed';

        $messages[] = get_string($key, 'quizaccess_gracepenalty', $a);

        // 3. Solo para quien puede editar el examen: avisar de una
        //    configuración que hace la regla inservible.
        if (($this->quiz->overduehandling ?? '') !== 'autosubmit'
                && has_capability('mod/quiz:manage', $this->quizobj->get_context())) {
            $messages[] = get_string('descriptionmisconfigured', 'quizaccess_gracepenalty');
        }

        return $messages;
    }

    /**
     * Esta regla nunca impide acceder al examen.
     *
     * @return false
     */
    public function prevent_access() {
        return false;
    }

    /**
     * Confirmación antes de iniciar el intento.
     *
     * Heredada de quizaccess_timelimit, a la que sustituimos: sin esto el
     * alumno perdería el aviso de "esto tiene cronómetro" justo antes de
     * arrancar, que es cuando más falta hace.
     *
     * @param int|null $attemptid
     * @return bool
     */
    public function is_preflight_check_required($attemptid) {
        // Solo al empezar un intento nuevo, no al retomar uno en curso.
        return $attemptid === null;
    }

    /**
     * Campos del formulario de confirmación previa.
     *
     * @param preflight_check_form $quizform
     * @param MoodleQuickForm $mform
     * @param int|null $attemptid
     */
    public function add_preflight_check_form_fields(
        preflight_check_form $quizform,
        MoodleQuickForm $mform,
        $attemptid
    ) {
        $settings = settings_manager::from_quiz_object($this->quiz);

        $mform->addElement(
            'header',
            'gracepenaltyheader',
            get_string('confirmstartheader', 'quizaccess_timelimit')
        );
        $mform->addElement(
            'static',
            'gracepenaltytimelimit',
            '',
            get_string('confirmstart', 'quizaccess_timelimit', format_time((int) $this->quiz->timelimit))
        );
        $mform->addElement(
            'static',
            'gracepenaltynotice',
            '',
            get_string('preflightnotice', 'quizaccess_gracepenalty', (object) [
                'penalty'     => format_float((float) $settings->penaltypercent, 1, true, true),
                'graceperiod' => format_time((int) $settings->graceperiod),
            ])
        );
    }

    /**
     * El core avisa aquí de que el intento en curso terminó.
     *
     * NO se usa para aplicar el descuento: el método no recibe el intento
     * (ver \mod_quiz\access_manager::current_attempt_finished()), así que no
     * hay forma de saber sobre qué fila actuar. Además solo se invoca en la
     * petición del alumno, no cuando el cron cierra intentos —que con esta
     * regla es un camino habitual, porque el auto-envío al final de la gracia
     * suele llegar por cron—. El trabajo real lo hace el observer de
     * attempt_graded, que sí trae objectid = attemptid.
     */
    public function current_attempt_finished() {
        // Intencionadamente vacío. Ver la nota del bloque de arriba.
    }

    // ------------------------------------------------------------------
    // Configuración: formulario del cuestionario.
    // ------------------------------------------------------------------

    /**
     * Campos que la regla añade al formulario de ajustes del cuestionario.
     *
     * Los nombres coinciden con los alias de get_settings_sql() porque
     * mod_quiz_mod_form::data_preprocessing() vuelca en el formulario lo que
     * devuelve access_manager::load_settings(), que usa esos alias. Si no
     * coincidieran, el profesor perdería su configuración al guardar.
     *
     * @param mod_quiz_mod_form $quizform
     * @param MoodleQuickForm $mform
     */
    public static function add_settings_form_fields(
        mod_quiz_mod_form $quizform,
        MoodleQuickForm $mform
    ) {
        $mform->addElement(
            'selectyesno',
            'gracepenalty_enabled',
            get_string('gracepenalty_enabled', 'quizaccess_gracepenalty')
        );
        $mform->addHelpButton('gracepenalty_enabled', 'gracepenalty_enabled', 'quizaccess_gracepenalty');
        $mform->setDefault('gracepenalty_enabled', (int) settings_manager::get_site_config('defaultenabled'));
        // Sin límite de tiempo no hay nada que prorrogar.
        $mform->disabledIf('gracepenalty_enabled', 'timelimit[enabled]', 'notchecked');

        $mform->addElement(
            'duration',
            'gracepenalty_graceperiod',
            get_string('gracepenalty_graceperiod', 'quizaccess_gracepenalty')
        );
        $mform->addHelpButton('gracepenalty_graceperiod', 'gracepenalty_graceperiod', 'quizaccess_gracepenalty');
        $mform->setDefault(
            'gracepenalty_graceperiod',
            (int) settings_manager::get_site_config('defaultgraceperiod')
        );
        $mform->disabledIf('gracepenalty_graceperiod', 'gracepenalty_enabled', 'eq', 0);
        $mform->disabledIf('gracepenalty_graceperiod', 'timelimit[enabled]', 'notchecked');

        $mform->addElement(
            'text',
            'gracepenalty_penaltypercent',
            get_string('gracepenalty_penaltypercent', 'quizaccess_gracepenalty'),
            ['size' => 5]
        );
        $mform->setType('gracepenalty_penaltypercent', PARAM_FLOAT);
        $mform->addHelpButton('gracepenalty_penaltypercent', 'gracepenalty_penaltypercent', 'quizaccess_gracepenalty');
        $mform->setDefault('gracepenalty_penaltypercent', (float) settings_manager::get_site_config('defaultpenalty'));
        $mform->disabledIf('gracepenalty_penaltypercent', 'gracepenalty_enabled', 'eq', 0);
        $mform->disabledIf('gracepenalty_penaltypercent', 'timelimit[enabled]', 'notchecked');

        $mform->addElement(
            'select',
            'gracepenalty_penaltymode',
            get_string('gracepenalty_penaltymode', 'quizaccess_gracepenalty'),
            settings_manager::get_modes()
        );
        $mform->addHelpButton('gracepenalty_penaltymode', 'gracepenalty_penaltymode', 'quizaccess_gracepenalty');
        $mform->setDefault('gracepenalty_penaltymode', settings_manager::get_site_config('defaultmode'));
        $mform->disabledIf('gracepenalty_penaltymode', 'gracepenalty_enabled', 'eq', 0);
        $mform->disabledIf('gracepenalty_penaltymode', 'timelimit[enabled]', 'notchecked');

        $mform->addElement(
            'text',
            'gracepenalty_maxpenalty',
            get_string('gracepenalty_maxpenalty', 'quizaccess_gracepenalty'),
            ['size' => 5]
        );
        $mform->setType('gracepenalty_maxpenalty', PARAM_FLOAT);
        $mform->addHelpButton('gracepenalty_maxpenalty', 'gracepenalty_maxpenalty', 'quizaccess_gracepenalty');
        $mform->setDefault('gracepenalty_maxpenalty', (float) settings_manager::get_site_config('defaultmaxpenalty'));
        // El tope solo tiene sentido cuando el descuento se acumula.
        $mform->hideIf('gracepenalty_maxpenalty', 'gracepenalty_penaltymode', 'neq', settings_manager::MODE_PROGRESSIVE);
        $mform->disabledIf('gracepenalty_maxpenalty', 'gracepenalty_enabled', 'eq', 0);
    }

    /**
     * Validación de los campos añadidos arriba.
     *
     * @param array $errors
     * @param array $data
     * @param array $files
     * @param mod_quiz_mod_form $quizform
     * @return array
     */
    public static function validate_settings_form_fields(
        array $errors,
        array $data,
        $files,
        mod_quiz_mod_form $quizform
    ) {
        if (empty($data['gracepenalty_enabled'])) {
            return $errors;
        }

        if (empty($data['timelimit'])) {
            $errors['gracepenalty_enabled'] = get_string('errornotimelimit', 'quizaccess_gracepenalty');
            return $errors;
        }

        // El auto-envío al final de la prórroga lo ejecuta el core, y solo lo
        // hace en modo 'autosubmit'. Con 'graceperiod' añadiría una segunda
        // ventana encima de la nuestra; con 'autoabandon' tiraría el intento a
        // la basura en lugar de enviarlo. Se rechaza en vez de guardar una
        // combinación que se comporta al revés de lo anunciado.
        if (($data['overduehandling'] ?? '') !== 'autosubmit') {
            $errors['gracepenalty_enabled'] = get_string('errorneedsautosubmit', 'quizaccess_gracepenalty');
        }

        if (empty($data['gracepenalty_graceperiod'])) {
            $errors['gracepenalty_graceperiod'] = get_string('errorgraceperiodzero', 'quizaccess_gracepenalty');
        }

        $percent = (float) ($data['gracepenalty_penaltypercent'] ?? 0);
        if ($percent < 0 || $percent > 100) {
            $errors['gracepenalty_penaltypercent'] = get_string('errorpercentrange', 'quizaccess_gracepenalty');
        }

        $max = (float) ($data['gracepenalty_maxpenalty'] ?? 100);
        if ($max < 0 || $max > 100) {
            $errors['gracepenalty_maxpenalty'] = get_string('errorpercentrange', 'quizaccess_gracepenalty');
        }

        return $errors;
    }

    /**
     * Persiste los ajustes al guardar el formulario del cuestionario.
     *
     * Lo llama el core desde quiz_after_add_or_update().
     *
     * Además reconcilia los intentos ya existentes: si el profesor cambia el
     * porcentaje o activa la regla sobre un examen con entregas, lo esperable
     * es que las notas ya registradas se ajusten, no que convivan dos criterios
     * distintos en el mismo examen.
     *
     * @param stdClass $quiz datos del formulario, con $quiz->id
     */
    public static function save_settings($quiz) {
        settings_manager::save_from_form($quiz);
        penalty_manager::reconcile_quiz((int) $quiz->id);
    }

    /**
     * Limpia todo al borrar el cuestionario.
     *
     * @param stdClass $quiz
     */
    public static function delete_settings($quiz) {
        settings_manager::delete_for_quiz($quiz);
    }

    /**
     * SQL para que el access manager cargue nuestros ajustes en su único SELECT.
     *
     * LEFT JOIN a propósito: la inmensa mayoría de los cuestionarios no tendrá
     * fila y deben seguir cargando igual (los alias vendrán a null y
     * settings_manager::from_quiz_object() cae a los defaults).
     *
     * @param int $quizid
     * @return array [fields, joins, params]
     */
    public static function get_settings_sql($quizid) {
        return [
            'gracepenalty.enabled AS gracepenalty_enabled, ' .
            'gracepenalty.graceperiod AS gracepenalty_graceperiod, ' .
            'gracepenalty.penaltypercent AS gracepenalty_penaltypercent, ' .
            'gracepenalty.penaltymode AS gracepenalty_penaltymode, ' .
            'gracepenalty.maxpenalty AS gracepenalty_maxpenalty',
            'LEFT JOIN {quizaccess_gracepenalty} gracepenalty ON gracepenalty.quizid = quiz.id',
            [],
        ];
    }
}
