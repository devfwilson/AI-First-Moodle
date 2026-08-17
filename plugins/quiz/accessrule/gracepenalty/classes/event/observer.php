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

namespace quizaccess_gracepenalty\event;

use core\event\base;
use quizaccess_gracepenalty\penalty_manager;

/**
 * Observadores de eventos de mod_quiz.
 *
 * POR QUÉ EVENTOS Y NO access_rule_base::current_attempt_finished():
 * el core sí avisa a las reglas de acceso cuando termina un intento, pero ese
 * método no recibe NINGÚN argumento (ver \mod_quiz\access_manager línea 418):
 * la regla no tiene forma de saber qué intento se cerró. Los eventos sí traen
 * objectid = attemptid, así que son la única vía limpia para actuar sobre el
 * intento concreto sin tocar el core.
 *
 * TODOS los observers son externos (internal => false en db/events.php): se
 * ejecutan DESPUÉS del commit de la transacción que cierra el intento. Es
 * deliberado. Un observer interno corre dentro de esa transacción y cualquier
 * excepción nuestra tumbaría la entrega del examen del alumno; además
 * escribiríamos sobre una transacción que todavía puede revertirse.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {

    /**
     * El tiempo del intento expiró y entró en período de gracia.
     *
     * Solo deja la marca. Todavía no hay nota que penalizar: en estado overdue
     * el intento no está calificado.
     *
     * @param \mod_quiz\event\attempt_becameoverdue $event
     */
    public static function attempt_becameoverdue(\mod_quiz\event\attempt_becameoverdue $event): void {
        self::guard(function () use ($event) {
            penalty_manager::mark_overdue((int) $event->objectid, (int) $event->timecreated);
        }, $event);
    }

    /**
     * El alumno entregó el intento (o el core lo auto-envió al acabar la gracia).
     *
     * Se observa ADEMÁS de attempt_graded porque ese otro evento no cubre el
     * caso que más importa en este proyecto: si el examen tiene una pregunta de
     * ensayo, al entregar sumgrades es NULL —question_usage::get_total_mark()
     * devuelve null mientras algo esté en needsgrading— y no hay nota que
     * descontar. reconcile() deja entonces el retraso registrado como
     * pendiente, y el descuento se aplica cuando el profesor corrige.
     *
     * reconcile() es idempotente, así que no importa que attempt_graded
     * reconcilie después el mismo intento.
     *
     * @param \mod_quiz\event\attempt_submitted $event
     */
    public static function attempt_submitted(\mod_quiz\event\attempt_submitted $event): void {
        self::guard(function () use ($event) {
            penalty_manager::reconcile((int) $event->objectid);
        }, $event);
    }

    /**
     * El intento se calificó automáticamente al enviarse.
     *
     * Es el momento normal de aplicar el descuento: el core acaba de escribir
     * sumgrades y de empujar la nota al gradebook.
     *
     * @param \mod_quiz\event\attempt_graded $event
     */
    public static function attempt_graded(\mod_quiz\event\attempt_graded $event): void {
        self::guard(function () use ($event) {
            penalty_manager::reconcile((int) $event->objectid);
        }, $event);
    }

    /**
     * Se recalificó el intento completo desde el informe del profesor.
     *
     * El core recalcula sumgrades desde cero a partir de las preguntas, lo que
     * borra nuestro descuento. Hay que volver a aplicarlo.
     *
     * @param \mod_quiz\event\attempt_regraded $event
     */
    public static function attempt_regraded(\mod_quiz\event\attempt_regraded $event): void {
        self::guard(function () use ($event) {
            penalty_manager::reconcile((int) $event->objectid);
        }, $event);
    }

    /**
     * El profesor calificó a mano una pregunta del intento.
     *
     * Este es el enganche crítico con el Cambio 1: cuando el profesor acepta la
     * sugerencia de la IA sobre una pregunta de ensayo, el core recalcula
     * sumgrades y se lleva por delante la penalización. Aquí se reaplica.
     *
     * @param \mod_quiz\event\question_manually_graded $event
     */
    public static function question_manually_graded(\mod_quiz\event\question_manually_graded $event): void {
        self::guard(function () use ($event) {
            penalty_manager::reconcile((int) $event->other['attemptid']);
        }, $event);
    }

    /**
     * Se borró un intento: la bitácora se queda huérfana si no la limpiamos.
     *
     * XMLDB declara la clave ajena a quiz_attempts, pero Moodle NO crea
     * constraints reales en la base (sql_generator::$foreign_keys = false), así
     * que no existe ON DELETE CASCADE.
     *
     * @param \mod_quiz\event\attempt_deleted $event
     */
    public static function attempt_deleted(\mod_quiz\event\attempt_deleted $event): void {
        self::guard(function () use ($event) {
            penalty_manager::delete_for_attempt((int) $event->objectid);
        }, $event);
    }

    /**
     * Ejecuta el callback sin dejar que un fallo nuestro rompa el flujo del quiz.
     *
     * Aunque el observer sea externo, una excepción no capturada aquí aborta la
     * cadena de observers y puede dejar a medias funcionalidades de otros
     * plugins (por ejemplo el webhook del Cambio 3, que observa el mismo
     * intento). Se registra en el log de errores y se sigue.
     *
     * @param callable $callback
     * @param base $event
     */
    private static function guard(callable $callback, base $event): void {
        try {
            $callback();
        } catch (\Throwable $e) {
            debugging(
                'quizaccess_gracepenalty: fallo procesando ' . $event->eventname . ' - ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }
    }
}
