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
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'quizaccess_gracepenalty';
$plugin->version   = 2026081705;
// Moodle 5.0 (2025041400). En 4.2 el core movió la clase base a
// \mod_quiz\local\access_rule_base y en 4.4 aparecieron los hooks de salida:
// por debajo de 5.0 este plugin no carga, así que lo exigimos explícitamente.
$plugin->requires  = 2025041400;
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '0.3.3 (Cambio 4: aviso vivo y recolocado tambien en la revision, descuento que sobrevive a la correccion manual)';
