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
 * Instrucciones de restauración del subplugin.
 *
 * @package    quizaccess_gracepenalty
 * @category   backup
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/backup/moodle2/restore_mod_quiz_access_subplugin.class.php');

/**
 * Restauración de quizaccess_gracepenalty.
 *
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_quizaccess_gracepenalty_subplugin extends restore_mod_quiz_access_subplugin {

    /**
     * Rutas XML de los ajustes del cuestionario.
     *
     * @return restore_path_element[]
     */
    protected function define_quiz_subplugin_structure() {
        return [
            new restore_path_element(
                'quizaccess_gracepenalty',
                $this->get_pathfor('/quizaccess_gracepenalty')
            ),
        ];
    }

    /**
     * Rutas XML de la bitácora por intento.
     *
     * @return restore_path_element[]
     */
    protected function define_attempt_subplugin_structure() {
        return [
            new restore_path_element(
                'quizaccess_gracepenalty_att',
                $this->get_pathfor('/quizaccess_gracepenalty_att')
            ),
        ];
    }

    /**
     * Inserta los ajustes restaurados apuntando al nuevo cuestionario.
     *
     * @param array|stdClass $data
     */
    public function process_quizaccess_gracepenalty($data) {
        global $DB, $USER;

        $data = (object) $data;
        $data->quizid = $this->get_new_parentid('quiz');
        unset($data->id);
        $data->usermodified = $USER->id;
        $data->timecreated = $data->timemodified = time();

        $DB->insert_record('quizaccess_gracepenalty', $data);
    }

    /**
     * Inserta la bitácora restaurada apuntando al nuevo intento.
     *
     * Si la copia no traía datos de usuario, este método sencillamente no se
     * invoca. Si el usuario no se pudo mapear (restauración en otro sitio sin
     * ese usuario), se descarta la fila: una bitácora sin dueño no sirve para
     * nada y rompería la exportación de privacidad.
     *
     * @param array|stdClass $data
     */
    public function process_quizaccess_gracepenalty_att($data) {
        global $DB;

        $data = (object) $data;
        $data->attemptid = $this->get_new_parentid('quiz_attempt');
        $data->quizid = $this->get_new_parentid('quiz');
        $data->userid = $this->get_mappingid('user', $data->userid);

        if (empty($data->userid) || empty($data->attemptid)) {
            return;
        }

        unset($data->id);

        $DB->insert_record('quizaccess_gracepenalty_att', $data);
    }
}
