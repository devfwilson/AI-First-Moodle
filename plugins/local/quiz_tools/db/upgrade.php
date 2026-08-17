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
 * Upgrade script.
 *
 * POR QUE ESTE ARCHIVO ES OBLIGATORIO EN EL CAMBIO 3:
 * db/install.xml SOLO se ejecuta en la instalación limpia del plugin. En un
 * Moodle donde local_quiz_tools YA está instalado (que es exactamente nuestro
 * caso: la Fase 2 quedó instalada), agregar una tabla al install.xml no crea
 * nada. La tabla local_quiz_tools_wh_logs no existiría, la adhoc task fallaría
 * con dml_exception en cada ejecución del cron y el síntoma sería
 * "el webhook no envía nada y no hay logs".
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Aplica los cambios de esquema entre versiones del plugin.
 *
 * @param int $oldversion Versión instalada actualmente.
 * @return bool
 */
function xmldb_local_quiz_tools_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    // -----------------------------------------------------------------
    // 2026081605 - Cambio 3: bitácora de envíos del webhook.
    // -----------------------------------------------------------------
    if ($oldversion < 2026081605) {

        $table = new xmldb_table('local_quiz_tools_wh_logs');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('payload', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'failed');
        $table->add_field('http_code', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('response', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_attemptid', XMLDB_KEY_FOREIGN, ['attemptid'], 'quiz_attempts', ['id']);

        $table->add_index('idx_timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);
        $table->add_index('idx_status', XMLDB_INDEX_NOTUNIQUE, ['status']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Los ajustes nuevos (timeout) necesitan su fila en config_plugins.
        // La URL NO se autocompleta: es una decisión explícita del admin.
        \local_quiz_tools\util::apply_defaults();

        upgrade_plugin_savepoint(true, 2026081605, 'local', 'quiz_tools');
    }

    return true;
}
