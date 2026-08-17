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
 * Hook callbacks del subplugin.
 *
 * Se usa el hook de salida en vez de un renderer propio porque la tabla
 * resumen de la página de revisión (\mod_quiz\output\attempt_summary_information)
 * solo admite filas extra procedentes del *comportamiento* de las preguntas
 * (quiz_attempt::get_additional_summary_data() delega en el question usage);
 * una regla de acceso no tiene entrada ahí. Inyectar la nota informativa en la
 * parte superior del cuerpo es la vía soportada que no toca el core.
 *
 * Requiere purgar cachés después de crear/modificar este archivo.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook'     => \core\hook\output\before_standard_top_of_body_html_generation::class,
        'callback' => \quizaccess_gracepenalty\hook_callbacks::class . '::before_standard_top_of_body_html_generation',
        'priority' => 0,
    ],
];
