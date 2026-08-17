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
 * Plugin version and other meta-data.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_quiz_tools';
$plugin->version   = 2026081701;
// El plugin usa \mod_quiz\quiz_attempt y observa eventos de mod_quiz.
$plugin->dependencies = [
    'mod_quiz' => ANY_VERSION,
];
// Moodle 5.0 (2025041400). Los hooks de salida existen desde 4.4, pero el
// plugin se prueba contra 5.0.2, que es lo que levanta el docker-compose.
$plugin->requires  = 2025041400;
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '0.5.0 (Cambio 3: webhook de resultados via adhoc task con reintentos y bitacora)';
