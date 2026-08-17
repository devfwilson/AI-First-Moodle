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

/**
 * Event observers del subplugin.
 *
 * internal => false en todos: Moodle retiene el evento hasta el COMMIT de la
 * transacción que lo generó y lo entrega después. Es lo que queremos, porque
 * quiz_attempt::process_grade_submission() cierra el intento dentro de una
 * transacción: si escribiéramos ahí dentro y algo la revirtiera, quedaría una
 * bitácora que habla de una nota que nunca existió; y una excepción nuestra
 * tumbaría la entrega del alumno.
 *
 * priority => 0 a propósito: no dependemos del orden respecto a otros plugins.
 * El observer del webhook (local_quiz_tools, Cambio 3) escucha
 * attempt_submitted, que se dispara ANTES de attempt_graded, así que el
 * webhook nunca compite con nosotros por la misma nota; encola una adhoc task
 * que lee la nota cuando corre.
 *
 * Requiere purgar cachés después de crear/modificar este archivo.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    // Expiró el tiempo: el intento entra en período de gracia. Solo se marca.
    [
        'eventname' => '\mod_quiz\event\attempt_becameoverdue',
        'callback'  => '\quizaccess_gracepenalty\event\observer::attempt_becameoverdue',
        'internal'  => false,
        'priority'  => 0,
    ],

    // Entrega del intento. Se observa ADEMÁS de attempt_graded porque este
    // último no basta cuando el examen tiene preguntas de corrección manual:
    // al entregar, sumgrades viene NULL (question_usage::get_total_mark()
    // devuelve null si algo está en needsgrading) y no hay nota que descontar.
    // attempt_submitted sí se dispara siempre, y permite dejar registrado el
    // retraso para avisar al alumno y aplicar el descuento al corregir.
    [
        'eventname' => '\mod_quiz\event\attempt_submitted',
        'callback'  => '\quizaccess_gracepenalty\event\observer::attempt_submitted',
        'internal'  => false,
        'priority'  => 0,
    ],

    // Calificación automática al enviar: momento normal de aplicar el descuento.
    [
        'eventname' => '\mod_quiz\event\attempt_graded',
        'callback'  => '\quizaccess_gracepenalty\event\observer::attempt_graded',
        'internal'  => false,
        'priority'  => 0,
    ],

    // Recalificación completa del intento: el core recalcula sumgrades y borra
    // el descuento. Se reaplica.
    [
        'eventname' => '\mod_quiz\event\attempt_regraded',
        'callback'  => '\quizaccess_gracepenalty\event\observer::attempt_regraded',
        'internal'  => false,
        'priority'  => 0,
    ],

    // Corrección manual de una pregunta (el ensayo del Cambio 1). Mismo efecto
    // que la recalificación: hay que reaplicar.
    [
        'eventname' => '\mod_quiz\event\question_manually_graded',
        'callback'  => '\quizaccess_gracepenalty\event\observer::question_manually_graded',
        'internal'  => false,
        'priority'  => 0,
    ],

    // Limpieza de la bitácora al borrar un intento.
    [
        'eventname' => '\mod_quiz\event\attempt_deleted',
        'callback'  => '\quizaccess_gracepenalty\event\observer::attempt_deleted',
        'internal'  => false,
        'priority'  => 0,
    ],
];
