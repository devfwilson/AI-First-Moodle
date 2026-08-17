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
 * Código que corre una única vez, al instalar el subplugin.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use quizaccess_gracepenalty\settings_manager;

/**
 * Escribe los defaults de sitio en mdl_config_plugins.
 *
 * admin_apply_default_settings() ya suele hacerlo, pero solo si el árbol de
 * administración se construye correctamente durante la instalación. Hacerlo
 * aquí garantiza que get_config() devuelva valores reales desde el minuto uno,
 * incluso en una instalación desatendida por CLI como la del docker-compose.
 *
 * @return bool
 */
function xmldb_quizaccess_gracepenalty_install() {
    settings_manager::apply_defaults();
    return true;
}
