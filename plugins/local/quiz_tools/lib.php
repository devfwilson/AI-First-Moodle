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
 * Library / legacy callbacks.
 *
 * IMPORTANTE - por que este archivo existe y por que casi no hace nada:
 *
 * Hasta Moodle 4.3 la unica forma de inyectar JS en cualquier pagina era el
 * callback legacy <plugin>_before_footer(), definido aqui. Moodle 4.4
 * lo deprecó a favor del hook \core\hook\output\before_footer_html_generation,
 * y en 5.0 sigue disparándose pero emite un aviso DEBUG_DEVELOPER:
 *
 *   "Callback before_footer in local_quiz_tools component should be migrated
 *    to new hook callback for core\hook\output\before_footer_html_generation"
 *
 * ...SALVO que el plugin también declare db/hooks.php. En ese caso
 * \core\hook\manager::is_deprecating_hook_present() detecta la suscripción al
 * hook y descarta el callback legacy sin ruido (moodlelib.php, closure
 * $filtermigrated dentro de get_plugins_with_function()).
 *
 * Resultado: en Moodle 5.0 se ejecuta SOLO el hook; en Moodle 4.2/4.3 se
 * ejecuta SOLO esta función. Un único plugin sirve a las dos generaciones y
 * nunca inyecta el JS dos veces.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Legacy before_footer callback (Moodle < 4.4).
 *
 * @return string HTML extra para el footer (siempre vacío: solo encolamos JS).
 */
function local_quiz_tools_before_footer(): string {
    \local_quiz_tools\hook_callbacks::inject_page_javascript();
    return '';
}
