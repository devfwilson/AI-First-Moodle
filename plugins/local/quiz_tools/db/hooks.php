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
 * Hook callbacks.
 *
 * OJO: al existir este archivo, Moodle 5.0 IGNORA silenciosamente el callback
 * legacy local_quiz_tools_before_footer() de lib.php (ver
 * \core\hook\manager::is_deprecating_hook_present). lib.php se mantiene solo
 * como compatibilidad con Moodle < 4.4.
 *
 * Requiere purgar cachés después de crear/modificar este archivo.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook'     => \core\hook\output\before_footer_html_generation::class,
        'callback' => \local_quiz_tools\hook_callbacks::class . '::before_footer_html_generation',
        'priority' => 0,
    ],
];
