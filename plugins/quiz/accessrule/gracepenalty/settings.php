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
 * Ajustes de sitio del subplugin.
 *
 * Moodle inyecta aquí un $settings ya creado y lo cuelga solo, porque es un
 * subplugin de mod_quiz. Ruta en la interfaz:
 *   Administración del sitio > Extensiones > Módulos de actividad >
 *   Cuestionario > Penalización por período de gracia
 * URL directa: /admin/settings.php?section=modsettingsquizcatgracepenalty
 *
 * Estos valores son los DEFAULTS que verá el profesor al crear un examen; la
 * configuración que manda es siempre la del cuestionario.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use quizaccess_gracepenalty\settings_manager;

if ($hassiteconfig) {

    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_gracepenalty/defaultenabled',
        get_string('settingdefaultenabled', 'quizaccess_gracepenalty'),
        get_string('settingdefaultenabled_desc', 'quizaccess_gracepenalty'),
        settings_manager::DEFAULTS['defaultenabled']
    ));

    $settings->add(new admin_setting_configduration(
        'quizaccess_gracepenalty/defaultgraceperiod',
        get_string('settingdefaultgraceperiod', 'quizaccess_gracepenalty'),
        get_string('settingdefaultgraceperiod_desc', 'quizaccess_gracepenalty'),
        settings_manager::DEFAULTS['defaultgraceperiod']
    ));

    $settings->add(new admin_setting_configtext(
        'quizaccess_gracepenalty/defaultpenalty',
        get_string('settingdefaultpenalty', 'quizaccess_gracepenalty'),
        get_string('settingdefaultpenalty_desc', 'quizaccess_gracepenalty'),
        settings_manager::DEFAULTS['defaultpenalty'],
        PARAM_FLOAT
    ));

    $settings->add(new admin_setting_configselect(
        'quizaccess_gracepenalty/defaultmode',
        get_string('settingdefaultmode', 'quizaccess_gracepenalty'),
        get_string('settingdefaultmode_desc', 'quizaccess_gracepenalty'),
        settings_manager::DEFAULTS['defaultmode'],
        [
            settings_manager::MODE_FIXED       => get_string('modefixed', 'quizaccess_gracepenalty'),
            settings_manager::MODE_PROGRESSIVE => get_string('modeprogressive', 'quizaccess_gracepenalty'),
        ]
    ));

    $settings->add(new admin_setting_configtext(
        'quizaccess_gracepenalty/defaultmaxpenalty',
        get_string('settingdefaultmaxpenalty', 'quizaccess_gracepenalty'),
        get_string('settingdefaultmaxpenalty_desc', 'quizaccess_gracepenalty'),
        settings_manager::DEFAULTS['defaultmaxpenalty'],
        PARAM_FLOAT
    ));

    $settings->add(new admin_setting_configtext(
        'quizaccess_gracepenalty/tolerance',
        get_string('settingtolerance', 'quizaccess_gracepenalty'),
        get_string('settingtolerance_desc', 'quizaccess_gracepenalty'),
        settings_manager::DEFAULTS['tolerance'],
        PARAM_INT
    ));

    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_gracepenalty/shownoticetostudent',
        get_string('settingshownotice', 'quizaccess_gracepenalty'),
        get_string('settingshownotice_desc', 'quizaccess_gracepenalty'),
        settings_manager::DEFAULTS['shownoticetostudent']
    ));
}
