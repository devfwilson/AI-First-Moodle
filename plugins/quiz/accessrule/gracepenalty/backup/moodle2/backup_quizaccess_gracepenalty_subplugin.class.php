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
 * Instrucciones de copia de seguridad del subplugin.
 *
 * Dos estructuras separadas, como manda backup_mod_quiz_access_subplugin:
 *   define_quiz_subplugin_structure()    -> ajustes del examen (siempre)
 *   define_attempt_subplugin_structure() -> bitácora por intento (solo si la
 *                                           copia incluye datos de usuario)
 *
 * Sin esto, duplicar un curso perdería la configuración de la penalización y
 * restaurar un examen con intentos dejaría notas ya descontadas sin ninguna
 * fila que explicara por qué. Peor todavía: al no existir el centinela
 * penalizedsumgrades, la primera recalificación volvería a descontar sobre una
 * nota ya penalizada.
 *
 * @package    quizaccess_gracepenalty
 * @category   backup
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/backup/moodle2/backup_mod_quiz_access_subplugin.class.php');

/**
 * Copia de seguridad de quizaccess_gracepenalty.
 *
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_quizaccess_gracepenalty_subplugin extends backup_mod_quiz_access_subplugin {

    /**
     * Ajustes de la regla para este cuestionario.
     *
     * @return void
     */
    protected function define_quiz_subplugin_structure() {
        $quizid = backup::VAR_ACTIVITYID;

        $subplugin = $this->get_subplugin_element();
        $subpluginwrapper = new backup_nested_element($this->get_recommended_name());

        $settings = new backup_nested_element('quizaccess_gracepenalty', null, [
            'enabled',
            'penaltypercent',
            'penaltymode',
            'maxpenalty',
        ]);

        $subplugin->add_child($subpluginwrapper);
        $subpluginwrapper->add_child($settings);

        $settings->set_source_table('quizaccess_gracepenalty', ['quizid' => $quizid]);
    }

    /**
     * Bitácora de penalizaciones de este intento.
     *
     * El core solo recorre esta rama cuando la copia lleva datos de usuario, así
     * que no hace falta comprobarlo aquí.
     *
     * @return void
     */
    protected function define_attempt_subplugin_structure() {
        $attemptid = backup::VAR_PARENTID;

        $subplugin = $this->get_subplugin_element();
        $subpluginwrapper = new backup_nested_element($this->get_recommended_name());

        $penalty = new backup_nested_element('quizaccess_gracepenalty_att', null, [
            'userid',
            'becameoverdue',
            'secondslate',
            'penaltypercent',
            'rawsumgrades',
            'penalizedsumgrades',
            'timeapplied',
        ]);

        $subplugin->add_child($subpluginwrapper);
        $subpluginwrapper->add_child($penalty);

        $penalty->set_source_table('quizaccess_gracepenalty_att', ['attemptid' => $attemptid]);
        $penalty->annotate_ids('user', 'userid');
    }
}
