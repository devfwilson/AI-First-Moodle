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

namespace local_quiz_tools\privacy;

use context;
use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API implementation.
 *
 * Un plugin que guarda datos ligados a un usuario y no declara provider hace
 * fallar el chequeo de privacidad del sitio y bloquea las solicitudes RGPD.
 * Aquí se declaran tres cosas: las dos tablas propias y los dos envíos a
 * terceros (Google Gemini en el Cambio 1, el webhook de resultados en el
 * Cambio 3).
 *
 * Las dos tablas comparten forma —una FK a quiz_attempts y nada más— así que
 * todas las consultas se generan a partir de esa plantilla en lugar de estar
 * duplicadas cinco veces. Agregar una tercera tabla sería añadir una entrada a
 * self::TABLES.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider {

    /** @var string[] Tablas del plugin que cuelgan de quiz_attempts.id. */
    private const TABLES = [
        'local_quiz_tools_focus',
        'local_quiz_tools_wh_logs',
    ];

    /**
     * Describe qué datos guarda o transmite el plugin.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'local_quiz_tools_focus',
            [
                'attemptid'    => 'privacy:metadata:local_quiz_tools_focus:attemptid',
                'focus_losses' => 'privacy:metadata:local_quiz_tools_focus:focus_losses',
                'timecreated'  => 'privacy:metadata:local_quiz_tools_focus:timecreated',
            ],
            'privacy:metadata:local_quiz_tools_focus'
        );

        // Cambio 3. La bitácora guarda el payload íntegro, que contiene nombre
        // y correo del alumno: hay que declararla campo por campo.
        $collection->add_database_table(
            'local_quiz_tools_wh_logs',
            [
                'attemptid'   => 'privacy:metadata:local_quiz_tools_wh_logs:attemptid',
                'payload'     => 'privacy:metadata:local_quiz_tools_wh_logs:payload',
                'status'      => 'privacy:metadata:local_quiz_tools_wh_logs:status',
                'http_code'   => 'privacy:metadata:local_quiz_tools_wh_logs:http_code',
                'response'    => 'privacy:metadata:local_quiz_tools_wh_logs:response',
                'timecreated' => 'privacy:metadata:local_quiz_tools_wh_logs:timecreated',
            ],
            'privacy:metadata:local_quiz_tools_wh_logs'
        );

        // Transmisión a un tercero: hay que declararla explícitamente.
        $collection->add_external_location_link(
            'geminiapi',
            [
                'questiontext' => 'privacy:metadata:geminiapi:questiontext',
                'responsetext' => 'privacy:metadata:geminiapi:responsetext',
            ],
            'privacy:metadata:geminiapi'
        );

        // Cambio 3: el webhook es, literalmente, una salida de datos personales
        // hacia un sistema que el administrador elige. Omitirlo aquí sería el
        // agujero de cumplimiento más obvio de todo el plugin.
        $collection->add_external_location_link(
            'resultwebhook',
            [
                'fullname'  => 'privacy:metadata:resultwebhook:fullname',
                'email'     => 'privacy:metadata:resultwebhook:email',
                'quizname'  => 'privacy:metadata:resultwebhook:quizname',
                'grade'     => 'privacy:metadata:resultwebhook:grade',
                'timestamp' => 'privacy:metadata:resultwebhook:timestamp',
            ],
            'privacy:metadata:resultwebhook'
        );

        return $collection;
    }

    /**
     * SQL común: une una tabla del plugin con el contexto de módulo del examen.
     *
     * @param string $table Tabla del plugin (alias t).
     * @param string $select Lista de campos a devolver.
     * @param string $extrawhere Condición adicional, ya con placeholders.
     * @return string
     */
    private static function build_sql(string $table, string $select, string $extrawhere = ''): string {
        $where = $extrawhere === '' ? '' : " AND {$extrawhere}";

        return "SELECT {$select}
                  FROM {" . $table . "} t
                  JOIN {quiz_attempts} qa ON qa.id = t.attemptid
                  JOIN {modules} m ON m.name = :modname
                  JOIN {course_modules} cm ON cm.instance = qa.quiz AND cm.module = m.id
                 WHERE 1 = 1 {$where}";
    }

    /**
     * Contextos (módulos quiz) en los que este usuario tiene datos.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        foreach (self::TABLES as $table) {
            $sql = "SELECT ctx.id
                      FROM {" . $table . "} t
                      JOIN {quiz_attempts} qa ON qa.id = t.attemptid
                      JOIN {modules} m ON m.name = :modname
                      JOIN {course_modules} cm ON cm.instance = qa.quiz AND cm.module = m.id
                      JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                     WHERE qa.userid = :userid";

            $contextlist->add_from_sql($sql, [
                'modname'      => 'quiz',
                'contextlevel' => CONTEXT_MODULE,
                'userid'       => $userid,
            ]);
        }

        return $contextlist;
    }

    /**
     * Usuarios con datos en un contexto dado.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();

        if (!$context instanceof context_module) {
            return;
        }

        foreach (self::TABLES as $table) {
            $sql = self::build_sql($table, 'qa.userid', 'cm.id = :cmid');

            $userlist->add_from_sql('userid', $sql, [
                'modname' => 'quiz',
                'cmid'    => $context->instanceid,
            ]);
        }
    }

    /**
     * Exporta los datos del usuario.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_module) {
                continue;
            }

            $params = [
                'modname' => 'quiz',
                'cmid'    => $context->instanceid,
                'userid'  => $userid,
            ];

            // --- Cambio 2: conteo de pérdidas de foco. ---
            $records = $DB->get_records_sql(
                self::build_sql(
                    'local_quiz_tools_focus',
                    't.id, t.attemptid, t.focus_losses, t.timecreated',
                    'cm.id = :cmid AND qa.userid = :userid'
                ),
                $params
            );

            if ($records) {
                $data = [];
                foreach ($records as $record) {
                    $data[] = (object) [
                        'attemptid'    => $record->attemptid,
                        'focus_losses' => $record->focus_losses,
                        'timecreated'  => transform::datetime($record->timecreated),
                    ];
                }

                writer::with_context($context)->export_data(
                    [get_string('privacy:path:focus', 'local_quiz_tools')],
                    (object) ['attempts' => $data]
                );
            }

            // --- Cambio 3: bitácora de envíos del webhook. ---
            $records = $DB->get_records_sql(
                self::build_sql(
                    'local_quiz_tools_wh_logs',
                    't.id, t.attemptid, t.payload, t.status, t.http_code, t.response, t.timecreated',
                    'cm.id = :cmid AND qa.userid = :userid'
                ),
                $params
            );

            if ($records) {
                $data = [];
                foreach ($records as $record) {
                    $data[] = (object) [
                        'attemptid'   => $record->attemptid,
                        'payload'     => $record->payload,
                        'status'      => $record->status,
                        'http_code'   => $record->http_code,
                        'response'    => $record->response,
                        'timecreated' => transform::datetime($record->timecreated),
                    ];
                }

                writer::with_context($context)->export_data(
                    [get_string('privacy:path:webhook', 'local_quiz_tools')],
                    (object) ['deliveries' => $data]
                );
            }
        }
    }

    /**
     * Borra todo lo del plugin en un contexto.
     *
     * @param context $context
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        global $DB;

        if (!$context instanceof context_module) {
            return;
        }

        foreach (self::TABLES as $table) {
            $ids = $DB->get_fieldset_sql(
                self::build_sql($table, 't.id', 'cm.id = :cmid'),
                ['modname' => 'quiz', 'cmid' => $context->instanceid]
            );

            if ($ids) {
                $DB->delete_records_list($table, 'id', $ids);
            }
        }
    }

    /**
     * Borra los datos de un usuario en los contextos aprobados.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_module) {
                continue;
            }

            foreach (self::TABLES as $table) {
                $ids = $DB->get_fieldset_sql(
                    self::build_sql($table, 't.id', 'cm.id = :cmid AND qa.userid = :userid'),
                    [
                        'modname' => 'quiz',
                        'cmid'    => $context->instanceid,
                        'userid'  => $userid,
                    ]
                );

                if ($ids) {
                    $DB->delete_records_list($table, 'id', $ids);
                }
            }
        }
    }

    /**
     * Borra los datos de una lista de usuarios en un contexto.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if (!$context instanceof context_module) {
            return;
        }

        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'usr');

        foreach (self::TABLES as $table) {
            $params = $inparams;
            $params['modname'] = 'quiz';
            $params['cmid'] = $context->instanceid;

            $ids = $DB->get_fieldset_sql(
                self::build_sql($table, 't.id', "cm.id = :cmid AND qa.userid {$insql}"),
                $params
            );

            if ($ids) {
                $DB->delete_records_list($table, 'id', $ids);
            }
        }
    }
}
