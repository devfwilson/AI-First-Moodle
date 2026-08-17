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

namespace quizaccess_gracepenalty\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\writer;
use mod_quiz\quiz_settings;
use quizaccess_gracepenalty\penalty_manager;
use quizaccess_gracepenalty\settings_manager;
use stdClass;

/**
 * Proveedor de privacidad del subplugin.
 *
 * La tabla de ajustes por cuestionario no guarda datos personales (es
 * configuración del examen), así que no se declara. La bitácora por intento sí:
 * relaciona un usuario con un retraso y una nota, y por eso implementa los dos
 * interfaces de subplugin que expone mod_quiz.
 *
 * Nota sobre el borrado: NO se restaura la nota original al borrar los datos de
 * privacidad. Sería tentador, pero cambiaría una calificación académica como
 * efecto colateral de una solicitud de RGPD. Se borra el rastro personal y la
 * nota vigente se queda como está; el intento entero lo borra mod_quiz cuando
 * corresponde, y nuestro observer de attempt_deleted limpia detrás.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \mod_quiz\privacy\quizaccess_provider,
    \mod_quiz\privacy\quizaccess_user_provider {

    /**
     * Describe los datos que almacena el plugin.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            penalty_manager::TABLE,
            [
                'userid'             => 'privacy:metadata:quizaccess_gracepenalty_att:userid',
                'attemptid'          => 'privacy:metadata:quizaccess_gracepenalty_att:attemptid',
                'becameoverdue'      => 'privacy:metadata:quizaccess_gracepenalty_att:becameoverdue',
                'secondslate'        => 'privacy:metadata:quizaccess_gracepenalty_att:secondslate',
                'penaltypercent'     => 'privacy:metadata:quizaccess_gracepenalty_att:penaltypercent',
                'rawsumgrades'       => 'privacy:metadata:quizaccess_gracepenalty_att:rawsumgrades',
                'penalizedsumgrades' => 'privacy:metadata:quizaccess_gracepenalty_att:penalizedsumgrades',
                'timeapplied'        => 'privacy:metadata:quizaccess_gracepenalty_att:timeapplied',
            ],
            'privacy:metadata:quizaccess_gracepenalty_att'
        );

        return $collection;
    }

    /**
     * Exporta los datos del usuario en un cuestionario.
     *
     * El core espera un stdClass con los ajustes de la regla; el detalle por
     * intento se escribe aparte, colgando del contexto del cuestionario.
     *
     * @param quiz_settings $quiz
     * @param stdClass $user
     * @return stdClass
     */
    public static function export_quizaccess_user_data(quiz_settings $quiz, stdClass $user): stdClass {
        global $DB;

        $settings = settings_manager::get_quiz_settings((int) $quiz->get_quizid());

        $records = $DB->get_records(penalty_manager::TABLE, [
            'quizid' => $quiz->get_quizid(),
            'userid' => $user->id,
        ], 'attemptid ASC');

        if ($records) {
            $data = [];
            foreach ($records as $record) {
                $data[] = (object) [
                    'attemptid'          => (int) $record->attemptid,
                    'becameoverdue'      => $record->becameoverdue
                        ? \core_privacy\local\request\transform::datetime((int) $record->becameoverdue) : null,
                    'secondslate'        => (int) $record->secondslate,
                    'penaltypercent'     => (float) $record->penaltypercent,
                    'rawsumgrades'       => $record->rawsumgrades,
                    'penalizedsumgrades' => $record->penalizedsumgrades,
                    'timeapplied'        => $record->timeapplied
                        ? \core_privacy\local\request\transform::datetime((int) $record->timeapplied) : null,
                ];
            }

            writer::with_context($quiz->get_context())->export_data(
                [get_string('pluginname', 'quizaccess_gracepenalty')],
                (object) ['penalties' => $data]
            );
        }

        return (object) [
            'gracepenaltyenabled'    => (int) $settings->enabled,
            'gracepenaltypercent'    => (float) $settings->penaltypercent,
            'gracepenaltymode'       => (string) $settings->penaltymode,
        ];
    }

    /**
     * Borra la bitácora de todos los usuarios de un cuestionario.
     *
     * @param quiz_settings $quiz
     */
    public static function delete_quizaccess_data_for_all_users_in_context(quiz_settings $quiz) {
        global $DB;
        $DB->delete_records(penalty_manager::TABLE, ['quizid' => $quiz->get_quizid()]);
    }

    /**
     * Borra la bitácora de un usuario en un cuestionario.
     *
     * @param quiz_settings $quiz
     * @param stdClass $user
     */
    public static function delete_quizaccess_data_for_user(quiz_settings $quiz, stdClass $user) {
        global $DB;
        $DB->delete_records(penalty_manager::TABLE, [
            'quizid' => $quiz->get_quizid(),
            'userid' => $user->id,
        ]);
    }

    /**
     * Borra la bitácora de una lista aprobada de usuarios.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_quizaccess_data_for_users(approved_userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }

        $cm = get_coursemodule_from_id('quiz', $context->instanceid);
        if (!$cm) {
            return;
        }

        $userids = $userlist->get_userids();
        if (!$userids) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params = array_merge(['quizid' => $cm->instance], $inparams);

        $DB->delete_records_select(
            penalty_manager::TABLE,
            "quizid = :quizid AND userid $insql",
            $params
        );
    }
}
