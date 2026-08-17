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

use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;
use stdClass;

/**
 * Motor del Cambio 4: detecta la entrega tardia y aplica el descuento.
 *
 * ---------------------------------------------------------------------------
 * EL MODELO DE TIEMPO, EN UNA LINEA
 *
 *   |<------ limite de tiempo ------>|<----- gracia ----->|
 *   timestart                    vencimiento           autoenvio
 *                                 NOMINAL
 *
 * La regla de acceso (rule.php) extiende el vencimiento efectivo del intento
 * hasta el final de la gracia, de modo que el alumno pueda seguir respondiendo.
 * Esta clase mide el retraso contra el vencimiento **NOMINAL**, no contra el
 * extendido: si no, nunca habria retraso que penalizar, porque para el core el
 * intento siempre llegaria a tiempo.
 *
 * Se penalizan por igual los dos finales posibles:
 *   - el alumno entrega a mano durante la gracia;
 *   - se agota la gracia y el core auto-envia el intento
 *     (quiz_attempt::handle_if_time_expired, rama 'autosubmit').
 *
 * ---------------------------------------------------------------------------
 * POR QUE NO SE USA EL PERIODO DE GRACIA NATIVO (verificado en Moodle 5.0.2)
 *
 *   overduehandling = 'autosubmit'   -> al expirar, envia y califica solo.
 *   overduehandling = 'graceperiod'  -> pasa a OVERDUE. El alumno YA NO puede
 *                                       responder, solo pulsar "Enviar". Si no
 *                                       lo pulsa, el cron lo ABANDONA, no lo
 *                                       envia (process_abandon).
 *   overduehandling = 'autoabandon'  -> abandona directamente.
 *
 * Ninguno de los tres da "seguir respondiendo con penalizacion". De ahi que la
 * prorroga la implemente la regla de acceso y el examen tenga que estar en
 * 'autosubmit': es el unico modo en el que el core cierra el intento
 * enviandolo, que es lo que hace que la entrega tardia siga contando.
 *
 * ---------------------------------------------------------------------------
 * DONDE SE APLICA EL DESCUENTO Y POR QUE AHI
 *
 * Se reescribe quiz_attempts.sumgrades y se llama a
 * grade_calculator::recompute_final_grade(), que recalcula quiz_grades segun
 * el metodo de calificacion del examen (mayor / promedio / primera / ultima) y
 * empuja el resultado al gradebook con quiz_update_grades().
 *
 * La alternativa -dejar sumgrades intacto y sobreescribir solo la nota del
 * gradebook- se descarto: un override manual en el libro de calificaciones
 * queda desconectado del examen, no respeta el metodo de calificacion cuando
 * hay varios intentos, y cualquier recalculo del quiz lo pisa. Tocando
 * sumgrades el descuento viaja solo por toda la cadena (revision, informes,
 * gradebook) sin parchear el core en ningun punto.
 *
 * Coste asumido: la suma de las marcas por pregunta ya no coincide con la nota
 * del intento. Por eso el desglose se le muestra explicitamente al alumno
 * (ver hook_callbacks) y queda registrado en quizaccess_gracepenalty_att.
 *
 * ---------------------------------------------------------------------------
 * IDEMPOTENCIA Y RECALCULOS DEL CORE
 *
 * reconcile() se puede llamar tantas veces como se quiera. La bitacora guarda
 * el valor que dejamos escrito (penalizedsumgrades) y lo usa de centinela:
 *   - si quiz_attempts.sumgrades sigue siendo el nuestro -> no se toca nada;
 *   - si el core lo recalculo (recalificacion, correccion manual de un ensayo,
 *     que es justo lo que hace el Cambio 1) -> ese nuevo valor pasa a ser la
 *     nota bruta y el descuento se vuelve a aplicar sobre ella.
 * Nunca se penaliza dos veces sobre una nota ya penalizada.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class penalty_manager {

    /** @var string Bitácora por intento. */
    public const TABLE = 'quizaccess_gracepenalty_att';

    /** @var float Margen para comparar floats de nota (mismo criterio que grade_calculator). */
    public const ALMOST_ZERO = 0.000005;

    /** @var int Decimales con los que se escribe sumgrades (la columna es number(10,5)). */
    public const GRADE_DECIMALS = 5;

    /**
     * Deja constancia de que un intento entró en período de gracia.
     *
     * Se llama desde el observer de \mod_quiz\event\attempt_becameoverdue.
     * Es la señal *autoritativa* de "este intento agotó su tiempo": no depende
     * de comparar relojes ni de cómo estén configuradas las prórrogas.
     *
     * @param int $attemptid
     * @param int $timestamp momento en que pasó a overdue
     */
    public static function mark_overdue(int $attemptid, int $timestamp): void {
        global $DB;

        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        if (!$attempt || $attempt->preview) {
            return;
        }

        $existing = $DB->get_record(self::TABLE, ['attemptid' => $attemptid]);
        if ($existing) {
            $existing->becameoverdue = $timestamp;
            $DB->update_record(self::TABLE, $existing);
            return;
        }

        $DB->insert_record(self::TABLE, (object) [
            'attemptid'          => $attemptid,
            'quizid'             => $attempt->quiz,
            'userid'             => $attempt->userid,
            'becameoverdue'      => $timestamp,
            'secondslate'        => 0,
            'penaltypercent'     => 0,
            'rawsumgrades'       => null,
            'penalizedsumgrades' => null,
            // 0 = todavía no se aplicó ningún descuento; solo está marcado.
            'timeapplied'        => 0,
        ]);
    }

    /**
     * Punto de entrada único: pone la nota del intento en su valor correcto.
     *
     * Aplica el descuento si toca, lo reaplica si el core recalculó por debajo,
     * y lo revierte si la regla se desactivó. Segura de llamar N veces.
     *
     * @param int $attemptid
     * @return stdClass|null la fila de bitácora resultante, o null si no aplica
     */
    public static function reconcile(int $attemptid): ?stdClass {
        global $DB;

        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        if (!$attempt) {
            // El intento ya no existe: limpiamos la bitácora huérfana.
            $DB->delete_records(self::TABLE, ['attemptid' => $attemptid]);
            return null;
        }

        // Las previsualizaciones del profesor no van al gradebook: no se tocan.
        if ($attempt->preview) {
            return null;
        }

        $log = $DB->get_record(self::TABLE, ['attemptid' => $attemptid]) ?: null;

        // Solo un intento terminado tiene nota que penalizar. Los estados
        // inprogress / overdue / abandoned se ignoran (un abandonado no puntúa).
        if ($attempt->state !== quiz_attempt::FINISHED) {
            return $log;
        }

        $settings = settings_manager::get_quiz_settings((int) $attempt->quiz);

        if (!$settings->enabled) {
            // La regla se apagó después de haber penalizado: devolvemos la nota.
            self::revert($attempt, $log);
            return $DB->get_record(self::TABLE, ['attemptid' => $attemptid]) ?: null;
        }

        $quizobj = quiz_settings::create((int) $attempt->quiz, (int) $attempt->userid);
        $quiz = $quizobj->get_quiz();

        $duedate = self::get_due_date($attempt, $quiz);
        if ($duedate === null) {
            // Examen sin límite de tiempo ni fecha de cierre: no hay retraso posible.
            return $log;
        }

        $secondslate = (int) $attempt->timefinish - $duedate;
        $tolerance = settings_manager::tolerance_seconds();

        // "Llegó tarde" = terminó pasado el vencimiento nominal, más allá del
        // margen de cortesía. Cubre por igual la entrega manual durante la
        // gracia y el auto-envío del core al agotarse.
        //
        // El marcador de overdue se mantiene como señal secundaria: solo se
        // rellena si el examen está en el modo 'graceperiod' nativo, que esta
        // regla desaconseja, pero que alguien puede haber dejado puesto.
        $wasoverdue = $log && (int) $log->becameoverdue > 0;
        $islate = $wasoverdue || $secondslate > $tolerance;

        if (!$islate || $secondslate <= 0) {
            return $log;
        }

        $percent = self::compute_penalty(
            (float) $settings->penaltypercent,
            (string) $settings->penaltymode,
            $secondslate,
            (float) $settings->maxpenalty
        );

        // Nota bruta de referencia: la que el core calculó. Si nosotros ya
        // habíamos escrito el valor actual, la bruta es la que guardamos.
        $current = $attempt->sumgrades === null ? null : (float) $attempt->sumgrades;

        if ($current === null) {
            // ---------------------------------------------------------------
            // TODAVÍA NO HAY NOTA QUE DESCONTAR: el intento espera corrección.
            //
            // question_usage_by_activity::get_total_mark() devuelve NULL en
            // cuanto UNA pregunta queda en estado needsgrading, y
            // process_grade_submission() copia ese NULL a
            // quiz_attempts.sumgrades. Es decir: en todo examen con una
            // pregunta de ensayo —el caso central de este proyecto, por el
            // Cambio 1— al entregar todavía no hay nota.
            //
            // Antes se salía aquí en silencio y el descuento se perdía: el
            // intento se quedaba sin penalizar y sin rastro de por qué. Ahora
            // el retraso y el porcentaje quedan registrados con
            // timeapplied = 0, de modo que:
            //   · la revisión puede avisar de que hay un descuento pendiente;
            //   · cuando el profesor califique el ensayo, el observer de
            //     question_manually_graded vuelve a entrar aquí y esta vez sí
            //     hay nota sobre la que aplicarlo.
            // ---------------------------------------------------------------
            return self::write_log($attempt, $log, [
                'secondslate'        => $secondslate,
                'penaltypercent'     => $percent,
                'rawsumgrades'       => null,
                'penalizedsumgrades' => null,
                'timeapplied'        => 0,
            ]);
        }

        $ourvalueintact = $log
            && (int) $log->timeapplied > 0
            && $log->penalizedsumgrades !== null
            && abs($current - (float) $log->penalizedsumgrades) < self::ALMOST_ZERO;

        $raw = $ourvalueintact ? (float) $log->rawsumgrades : $current;

        $penalized = round(max(0.0, $raw * (1 - $percent / 100)), self::GRADE_DECIMALS);

        // Escribir la nota solo si de verdad cambia algo.
        if (abs($penalized - $current) >= self::ALMOST_ZERO) {
            $DB->set_field('quiz_attempts', 'sumgrades', $penalized, ['id' => $attempt->id]);
            $attempt->sumgrades = $penalized;
            // Y de aquí al gradebook: recompute_final_grade() reevalúa
            // quiz_grades con el método de calificación del examen y llama a
            // quiz_update_grades().
            $quizobj->get_grade_calculator()->recompute_final_grade((int) $attempt->userid);
        }

        $log = self::write_log($attempt, $log, [
            'secondslate'        => $secondslate,
            'penaltypercent'     => $percent,
            'rawsumgrades'       => round($raw, self::GRADE_DECIMALS),
            'penalizedsumgrades' => $penalized,
            'timeapplied'        => time(),
        ]);

        event\penalty_applied::create_from_log($quizobj, $log)->trigger();

        return $log;
    }

    /**
     * Devuelve la nota original de un intento cuyo descuento ya no aplica.
     *
     * Solo revierte si el valor que hay en la base sigue siendo el que
     * escribimos nosotros; si el core lo recalculó por su cuenta, no es nuestro
     * y no lo tocamos.
     *
     * @param stdClass $attempt fila de quiz_attempts
     * @param stdClass|null $log fila de bitácora
     */
    public static function revert(stdClass $attempt, ?stdClass $log): void {
        global $DB;

        if (!$log || (int) $log->timeapplied === 0 || $log->rawsumgrades === null) {
            return;
        }

        $current = $attempt->sumgrades === null ? null : (float) $attempt->sumgrades;
        $ourvalueintact = $current !== null
            && $log->penalizedsumgrades !== null
            && abs($current - (float) $log->penalizedsumgrades) < self::ALMOST_ZERO;

        if ($ourvalueintact && abs((float) $log->rawsumgrades - $current) >= self::ALMOST_ZERO) {
            $DB->set_field('quiz_attempts', 'sumgrades', (float) $log->rawsumgrades, ['id' => $attempt->id]);
            $quizobj = quiz_settings::create((int) $attempt->quiz, (int) $attempt->userid);
            $quizobj->get_grade_calculator()->recompute_final_grade((int) $attempt->userid);
        }

        // La fila se conserva (con timeapplied = 0) para no perder la marca de
        // overdue: si el profesor vuelve a activar la regla, el intento se
        // sigue reconociendo como tardío.
        $log->penaltypercent = 0;
        $log->rawsumgrades = null;
        $log->penalizedsumgrades = null;
        $log->timeapplied = 0;
        $DB->update_record(self::TABLE, $log);
    }

    /**
     * Porcentaje efectivo a descontar.
     *
     *   fixed       -> siempre el mismo porcentaje, se llegue 1 segundo o 1 minuto tarde.
     *   progressive -> $percent por cada minuto EMPEZADO de retraso, con tope $max.
     *
     * @param float $percent porcentaje configurado
     * @param string $mode settings_manager::MODE_*
     * @param int $secondslate segundos de retraso (> 0)
     * @param float $max tope acumulado, solo en modo progresivo
     * @return float porcentaje en [0, 100]
     */
    public static function compute_penalty(float $percent, string $mode, int $secondslate, float $max): float {
        $percent = settings_manager::clamp_percent($percent);

        if ($mode !== settings_manager::MODE_PROGRESSIVE) {
            return $percent;
        }

        $minutes = (int) ceil(max(0, $secondslate) / 60);
        $total = $percent * $minutes;

        return settings_manager::clamp_percent(min($total, settings_manager::clamp_percent($max)));
    }

    /**
     * Vencimiento NOMINAL del intento: cuándo se le acabó el tiempo de verdad.
     *
     * Deliberadamente NO incluye el período de gracia del plugin. La gracia es
     * la ventana penalizada; medir contra ella daría siempre cero retraso.
     *
     * Tampoco se usa quiz_attempt::get_due_date(): ese método lanza
     * coding_exception para cualquier estado que no sea inprogress u overdue, y
     * aquí siempre miramos intentos ya terminados. Y tampoco
     * access_manager::get_end_time(), que devuelve justamente el vencimiento ya
     * extendido por nuestra propia regla.
     *
     * @param stdClass $attempt fila de quiz_attempts
     * @param stdClass $quiz objeto quiz con overrides aplicados
     * @return int|null timestamp del vencimiento nominal, o null si no hay plazo
     */
    public static function get_due_date(stdClass $attempt, stdClass $quiz): ?int {
        $deadlines = [];

        if (!empty($quiz->timelimit)) {
            $deadlines[] = (int) $attempt->timestart + (int) $quiz->timelimit;
        }
        if (!empty($quiz->timeclose)) {
            $deadlines[] = (int) $quiz->timeclose;
        }

        return $deadlines ? min($deadlines) : null;
    }

    /**
     * Inserta o actualiza la fila de bitácora del intento.
     *
     * @param stdClass $attempt
     * @param stdClass|null $log
     * @param array $values campos a escribir
     * @return stdClass la fila resultante
     */
    private static function write_log(stdClass $attempt, ?stdClass $log, array $values): stdClass {
        global $DB;

        if ($log) {
            foreach ($values as $field => $value) {
                $log->$field = $value;
            }
            $DB->update_record(self::TABLE, $log);
            return $log;
        }

        $log = (object) array_merge([
            'attemptid'     => (int) $attempt->id,
            'quizid'        => (int) $attempt->quiz,
            'userid'        => (int) $attempt->userid,
            'becameoverdue' => 0,
        ], $values);

        $log->id = $DB->insert_record(self::TABLE, $log);

        return $log;
    }

    /**
     * Bitácora de un intento, si tiene descuento aplicado.
     *
     * @param int $attemptid
     * @return stdClass|null
     */
    public static function get_applied_penalty(int $attemptid): ?stdClass {
        global $DB;

        $log = $DB->get_record(self::TABLE, ['attemptid' => $attemptid]);
        if (!$log || (int) $log->timeapplied === 0 || (float) $log->penaltypercent <= 0) {
            return null;
        }

        return $log;
    }

    /**
     * Bitácora de un intento tardío al que TODAVÍA no se le pudo aplicar el
     * descuento porque el examen espera corrección manual.
     *
     * Distinguirla de get_applied_penalty() es lo que permite decirle al alumno
     * "esto llegó tarde y va a costar un 10%" en vez de callar hasta que el
     * profesor corrija el ensayo.
     *
     * @param int $attemptid
     * @return stdClass|null
     */
    public static function get_pending_penalty(int $attemptid): ?stdClass {
        global $DB;

        $log = $DB->get_record(self::TABLE, ['attemptid' => $attemptid]);
        if (!$log
                || (int) $log->timeapplied > 0
                || (float) $log->penaltypercent <= 0
                || (int) $log->secondslate <= 0) {
            return null;
        }

        return $log;
    }

    /**
     * Borra la bitácora de un intento eliminado.
     *
     * @param int $attemptid
     */
    public static function delete_for_attempt(int $attemptid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['attemptid' => $attemptid]);
    }

    /**
     * Reaplica el descuento a todos los intentos de un cuestionario.
     *
     * La usa el CLI y también el propio plugin cuando el profesor cambia el
     * porcentaje: sin esto, el cambio solo afectaría a los intentos futuros.
     *
     * @param int $quizid
     * @return int número de intentos revisados
     */
    public static function reconcile_quiz(int $quizid): int {
        global $DB;

        $attemptids = $DB->get_fieldset_select(
            'quiz_attempts',
            'id',
            'quiz = :quizid AND preview = 0 AND state = :state',
            ['quizid' => $quizid, 'state' => quiz_attempt::FINISHED]
        );

        foreach ($attemptids as $attemptid) {
            self::reconcile((int) $attemptid);
        }

        return count($attemptids);
    }
}
