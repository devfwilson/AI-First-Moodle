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
 * Admin settings.
 *
 * Ruta en la interfaz: Administracion del sitio > Extensiones > Locales >
 * Quiz Tools  (URL directa: /admin/settings.php?section=local_quiz_tools).
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use local_quiz_tools\ai\gemini_client;
use local_quiz_tools\util;

if ($hassiteconfig) {

    $settings = new admin_settingpage(
        'local_quiz_tools',
        get_string('pluginname', 'local_quiz_tools')
    );
    $ADMIN->add('localplugins', $settings);
}

// Solo construir los controles cuando la página se va a renderizar de verdad:
// sin este guard, ~20 get_string() se ejecutan en CADA carga del admin.
if ($hassiteconfig && $ADMIN->fulltree) {

    // -----------------------------------------------------------------
    // Cambio 2 - pérdida de foco.
    // -----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_quiz_tools/headingfocus',
        get_string('settingsheadingfocus', 'local_quiz_tools'),
        get_string('settingsheadingfocus_desc', 'local_quiz_tools')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_quiz_tools/enablefocustracking',
        get_string('settingenablefocus', 'local_quiz_tools'),
        get_string('settingenablefocus_desc', 'local_quiz_tools'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_quiz_tools/showfocusbadge',
        get_string('settingshowbadge', 'local_quiz_tools'),
        get_string('settingshowbadge_desc', 'local_quiz_tools'),
        1
    ));

    // Umbral a partir del cual el intento se resalta en rojo para el docente.
    // El enunciado pide "más de 3", así que el valor por defecto es 3.
    $settings->add(new admin_setting_configtext(
        'local_quiz_tools/focusthreshold',
        get_string('settingthreshold', 'local_quiz_tools'),
        get_string('settingthreshold_desc', 'local_quiz_tools'),
        util::DEFAULTS['focusthreshold'],
        PARAM_INT
    ));

    // -----------------------------------------------------------------
    // Cambio 1 - calificación con IA.
    // -----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_quiz_tools/headingai',
        get_string('settingsheadingai', 'local_quiz_tools'),
        get_string('settingsheadingai_desc', 'local_quiz_tools')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_quiz_tools/enableaigrading',
        get_string('settingenableai', 'local_quiz_tools'),
        get_string('settingenableai_desc', 'local_quiz_tools'),
        1
    ));

    // Generar sin esperar al clic. Se deja desactivable a proposito: son
    // llamadas de pago que se disparan solas al abrir la pantalla, y un centro
    // con cuota ajustada tiene que poder volver al modo "solo bajo demanda".
    $settings->add(new admin_setting_configcheckbox(
        'local_quiz_tools/aiautosuggest',
        get_string('settingautosuggest', 'local_quiz_tools'),
        get_string('settingautosuggest_desc', 'local_quiz_tools'),
        util::DEFAULTS['aiautosuggest']
    ));

    // configpasswordunmask: se guarda en mdl_config_plugins pero la interfaz
    // no la muestra en claro. La clave NUNCA va al repositorio.
    $settings->add(new admin_setting_configpasswordunmask(
        'local_quiz_tools/geminiapikey',
        get_string('settingapikey', 'local_quiz_tools'),
        get_string('settingapikey_desc', 'local_quiz_tools'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_quiz_tools/geminimodel',
        get_string('settingmodel', 'local_quiz_tools'),
        get_string('settingmodel_desc', 'local_quiz_tools'),
        gemini_client::DEFAULT_MODEL,
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_quiz_tools/geminiendpoint',
        get_string('settingendpoint', 'local_quiz_tools'),
        get_string('settingendpoint_desc', 'local_quiz_tools'),
        gemini_client::DEFAULT_ENDPOINT,
        PARAM_URL
    ));

    // -----------------------------------------------------------------
    // Cambio 3 - webhook de resultados.
    // -----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_quiz_tools/headingwebhook',
        get_string('settingsheadingwebhook', 'local_quiz_tools'),
        get_string('settingsheadingwebhook_desc', 'local_quiz_tools')
    ));

    // PARAM_RAW_TRIMMED y NO PARAM_URL, a propósito.
    //
    // PARAM_URL pasa por validateUrlSyntax(), que exige un nombre de dominio
    // con punto. En nuestro stack el receptor se alcanza por nombre de red de
    // Docker: http://webhook-receiver:3000/webhook. PARAM_URL lo consideraría
    // inválido y guardaría CADENA VACÍA sin decir nada: el admin vería el
    // campo borrarse solo tras pulsar Guardar.
    // La validación real (esquema http/https + host + normalización) vive en
    // \local_quiz_tools\webhook::get_url(), donde sí podemos ser precisos.
    $settings->add(new admin_setting_configtext(
        'local_quiz_tools/webhookurl',
        get_string('settingwebhookurl', 'local_quiz_tools'),
        get_string('settingwebhookurl_desc', 'local_quiz_tools'),
        util::DEFAULTS['webhookurl'],
        PARAM_RAW_TRIMMED
    ));

    // Cota superior del tiempo que la adhoc task puede quedarse bloqueada en
    // un receptor que no responde. Sin esto, un endpoint colgado retiene el
    // slot del cron hasta el límite de PHP.
    $settings->add(new admin_setting_configtext(
        'local_quiz_tools/webhooktimeout',
        get_string('settingwebhooktimeout', 'local_quiz_tools'),
        get_string('settingwebhooktimeout_desc', 'local_quiz_tools'),
        util::DEFAULTS['webhooktimeout'],
        PARAM_INT
    ));
}
