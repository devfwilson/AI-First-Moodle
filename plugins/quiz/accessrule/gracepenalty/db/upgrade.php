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
 * Pasos de actualización del subplugin.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Función de upgrade.
 *
 * Vacía a propósito: 2026081600 es la primera versión publicada del plugin, así
 * que no hay ninguna instalación anterior desde la que migrar. El archivo existe
 * porque el siguiente cambio de esquema tiene que colgar de aquí, y porque su
 * ausencia obliga a recordar el patrón en el peor momento posible.
 *
 * @param int $oldversion versión instalada actualmente
 * @return bool
 */
function xmldb_quizaccess_gracepenalty_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026081601) {
        // El período de gracia pasa a ser del plugin.
        //
        // La versión 2026081600 se apoyaba en quiz.graceperiod, el período de
        // gracia nativo, en el que el alumno NO puede seguir respondiendo. Con
        // esta versión la prórroga la gestiona la propia regla de acceso
        // (extiende end_time superseding a quizaccess_timelimit), así que
        // necesita su propia duración, independiente de la del core.
        $table = new xmldb_table('quizaccess_gracepenalty');
        $field = new xmldb_field('graceperiod', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '300', 'enabled');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);

            // Migración de datos: a los cuestionarios que ya tuvieran la regla
            // activada se les hereda el quiz.graceperiod nativo que estuvieran
            // usando, para que el comportamiento no cambie de golpe bajo los
            // pies del profesor. Los que tuvieran 0 se quedan con el default.
            $DB->execute("
                UPDATE {quizaccess_gracepenalty}
                   SET graceperiod = (
                       SELECT q.graceperiod FROM {quiz} q WHERE q.id = {quizaccess_gracepenalty}.quizid
                   )
                 WHERE EXISTS (
                       SELECT 1 FROM {quiz} q
                        WHERE q.id = {quizaccess_gracepenalty}.quizid
                          AND q.graceperiod > 0
                 )
            ");
        }

        upgrade_plugin_savepoint(true, 2026081601, 'quizaccess', 'gracepenalty');
    }

    return true;
}
