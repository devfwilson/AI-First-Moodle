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
 * Event observers.
 *
 * XMLDB declara la FK a quiz_attempts, pero Moodle NO crea constraints reales
 * en la base (sql_generator::$foreign_keys = false), así que no hay ON DELETE
 * CASCADE. Sin el observer de attempt_deleted, al borrar un intento la fila de
 * foco quedaría huérfana y ninguna consulta del provider de privacidad podría
 * alcanzarla: todas hacen JOIN contra quiz_attempts.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\mod_quiz\event\attempt_deleted',
        'callback'  => '\local_quiz_tools\event\observer::attempt_deleted',
    ],

    // Cambio 3. 'internal' => false es LA decisión importante de este observer.
    //
    // Un observer interno se ejecuta en el mismo instante en que se dispara el
    // evento, es decir DENTRO de la transacción que cierra el intento. Si en
    // ese punto encolamos la tarea y la transacción termina revertida, la tarea
    // desaparece con ella; peor aún, cualquier excepción nuestra tumbaría la
    // entrega del examen del alumno.
    // Con internal=false Moodle retiene el evento hasta el COMMIT y lo entrega
    // después: solo encolamos webhooks de intentos que realmente se guardaron.
    [
        'eventname' => '\mod_quiz\event\attempt_submitted',
        'callback'  => '\local_quiz_tools\event\observer::attempt_submitted',
        'internal'  => false,
        'priority'  => 0,
    ],
];
