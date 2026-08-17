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
 * Cadenas en español para local_quiz_tools.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Herramientas de Examen';

// Capacidades.
$string['quiz_tools:trackfocus'] = 'Reportar sus propias pérdidas de foco durante un intento';
$string['quiz_tools:viewfocus'] = 'Ver el conteo de pérdidas de foco en los informes del examen';
$string['quiz_tools:useaigrader'] = 'Solicitar sugerencias de calificación por IA en preguntas de ensayo';

// Ajustes - pérdida de foco.
$string['settingsheadingfocus'] = 'Detección de pérdida de foco (Cambio 2)';
$string['settingsheadingfocus_desc'] = 'Cuenta cuántas veces el estudiante sale de la pestaña o ventana del examen durante un intento.';
$string['settingenablefocus'] = 'Activar detección de foco';
$string['settingenablefocus_desc'] = 'Inyecta el detector en mod/quiz/attempt.php para los intentos en curso.';
$string['settingshowbadge'] = 'Mostrar el contador al estudiante';
$string['settingshowbadge_desc'] = 'Muestra un contador en vivo durante el intento. Recomendado: la transparencia hace defendible la medición.';
$string['settingthreshold'] = 'Umbral de alerta';
$string['settingthreshold_desc'] = 'Los intentos con MÁS de este número de pérdidas de foco se resaltan en rojo para el docente. El enunciado pide más de 3.';

// Ajustes - calificación IA.
$string['settingsheadingai'] = 'Asistente de calificación con IA (Cambio 1)';
$string['settingsheadingai_desc'] = 'Sugiere una nota y retroalimentación para las preguntas de ensayo en la pantalla de calificación manual.';
$string['settingenableai'] = 'Activar calificación con IA';
$string['settingenableai_desc'] = 'Agrega un panel de sugerencia a cada pregunta de ensayo en el informe de calificación manual.';
$string['settingautosuggest'] = 'Generar automáticamente';
$string['settingautosuggest_desc'] = 'Genera la sugerencia al abrir la pantalla de calificación, sin que el docente pulse nada. Las peticiones se encolan de una en una y solo se piden las de las preguntas que llegan a verse. Desactivalo si preferís que cada llamada sea a petición del docente.';
$string['settingapikey'] = 'API key de Gemini';
$string['settingapikey_desc'] = 'Generá una en <a href="https://aistudio.google.com/apikey" target="_blank" rel="noreferrer">aistudio.google.com/apikey</a>. Se guarda en la base de datos, nunca en el repositorio.';
$string['settingmodel'] = 'Modelo';
$string['settingmodel_desc'] = 'Identificador del modelo, por ejemplo gemini-3.6-flash.';
$string['settingendpoint'] = 'Endpoint de la API';
$string['settingendpoint_desc'] = 'Endpoint de la Interactions API. Cambialo solo si usás un endpoint legacy o un proxy.';

// Ajustes - webhook de resultados (Cambio 3).
$string['settingsheadingwebhook'] = 'Webhook de resultados (Cambio 3)';
$string['settingsheadingwebhook_desc'] = 'Cuando un estudiante envía un intento, el resultado se publica como JSON en un endpoint externo. El envío ocurre en segundo plano (adhoc task), así que el estudiante nunca espera por él, y cada envío queda registrado en la tabla <code>local_quiz_tools_wh_logs</code>.';
$string['settingwebhookurl'] = 'URL del webhook';
$string['settingwebhookurl_desc'] = 'URL completa del receptor, por ejemplo <code>http://webhook-receiver:3000/webhook</code>. Dejala vacía para desactivar la funcionalidad: sin URL no se encola ninguna tarea.';
$string['settingwebhooktimeout'] = 'Timeout (segundos)';
$string['settingwebhooktimeout_desc'] = 'Tiempo máximo de espera al receptor. Un timeout cuenta como fallo transitorio y la tarea se reintenta en la siguiente pasada del cron. Rango permitido: 2 a 120.';

// Tareas programadas.
$string['taskwebhook'] = 'Enviar el resultado del examen al webhook externo';

// API de privacidad - webhook.
$string['privacy:metadata:local_quiz_tools_wh_logs'] = 'Bitácora de cada intento de entrega de un resultado al webhook externo, conservada para que el administrador pueda auditar los envíos.';
$string['privacy:metadata:local_quiz_tools_wh_logs:attemptid'] = 'El intento de examen cuyo resultado se envió.';
$string['privacy:metadata:local_quiz_tools_wh_logs:payload'] = 'El cuerpo JSON enviado, que incluye el nombre del estudiante, su correo, el nombre del examen y las notas.';
$string['privacy:metadata:local_quiz_tools_wh_logs:status'] = 'Si la entrega fue exitosa o falló.';
$string['privacy:metadata:local_quiz_tools_wh_logs:http_code'] = 'Código HTTP devuelto por el receptor.';
$string['privacy:metadata:local_quiz_tools_wh_logs:response'] = 'Cuerpo de la respuesta o error de transporte devuelto por el receptor.';
$string['privacy:metadata:local_quiz_tools_wh_logs:timecreated'] = 'Cuándo se intentó la entrega.';
$string['privacy:metadata:resultwebhook'] = 'El resultado de cada intento enviado se transmite al endpoint externo configurado por el administrador.';
$string['privacy:metadata:resultwebhook:fullname'] = 'El nombre completo del estudiante que envió el intento.';
$string['privacy:metadata:resultwebhook:email'] = 'La dirección de correo del estudiante.';
$string['privacy:metadata:resultwebhook:quizname'] = 'El nombre del examen enviado.';
$string['privacy:metadata:resultwebhook:grade'] = 'La nota del intento y la nota final del examen.';
$string['privacy:metadata:resultwebhook:timestamp'] = 'El momento en que se envió el intento.';
$string['privacy:path:webhook'] = 'Envíos del webhook de resultados';

// Interfaz del informe de foco (vista del docente).
$string['focuscolumn'] = 'Cambios de pestaña';
$string['focuscolumnhelp'] = 'Veces que el estudiante salió de la pestaña o ventana durante el intento. No afecta la nota.';
$string['focusflagged'] = 'Revisar';

// Interfaz del detector de foco.
$string['focusbadge'] = 'Cambios de pestaña: {count}';
$string['focuswarning'] = 'Salir de esta pestaña durante el examen queda registrado y es visible para tu docente.';

// Interfaz del asistente de IA.
$string['aisuggest'] = 'Sugerir nota con IA';
$string['ailoading'] = 'Consultando al modelo...';
$string['aisuggested'] = 'Nota sugerida:';
$string['aiapplymark'] = 'Aplicar nota';
$string['aiapplyfeedback'] = 'Insertar retroalimentación';
$string['aidisclaimer'] = 'Sugerencia generada por IA. La nota final siempre la decide el docente.';
$string['aierror'] = 'No se pudo obtener la sugerencia.';
$string['airegenerate'] = 'Volver a generar';
$string['aicached'] = 'en caché';

// Errores.
$string['errornoapikey'] = 'No hay una API key de Gemini configurada en local_quiz_tools.';
$string['errorapitransport'] = 'No se pudo contactar al proveedor de IA: {$a}';
$string['errorapistatus'] = 'El proveedor de IA devolvió HTTP {$a->status}: {$a->message}';
$string['errorapicalls'] = 'Ninguna variante de la API de IA respondió correctamente. Detalle: {$a}';
$string['errorbadaiformat'] = 'No se pudo interpretar la respuesta de la IA: {$a}';
$string['errorunknownaction'] = 'Acción desconocida: {$a}';
$string['errorfeaturedisabled'] = 'Esta funcionalidad está desactivada en los ajustes del plugin.';
$string['errornotyourattempt'] = 'Solo podés reportar eventos de tu propio intento.';
$string['errorattemptfinished'] = 'Este intento ya está finalizado.';
$string['errorpreviewattempt'] = 'Las vistas previas no se contabilizan.';
$string['errornotessay'] = 'La calificación con IA solo está disponible para preguntas de ensayo.';
$string['erroremptyresponse'] = 'El estudiante no escribió una respuesta para esta pregunta.';
$string['errorwebhookfailed'] = 'Falló la entrega del webhook para el intento {$a->attemptid} (HTTP {$a->code}): {$a->error}. La tarea se reintentará en la siguiente pasada del cron.';
$string['errorwebhooknotgraded'] = 'El intento {$a->attemptid} sigue en estado «{$a->state}», así que sus notas todavía no son definitivas. Desde Moodle 5.0 el envío y la calificación de un intento ocurren en dos transacciones separadas. La tarea se reintentará en la siguiente pasada del cron.';

// API de privacidad.
$string['privacy:metadata:local_quiz_tools_focus'] = 'Cantidad de veces que un estudiante salió de la pestaña del examen durante un intento.';
$string['privacy:metadata:local_quiz_tools_focus:attemptid'] = 'El intento de examen al que pertenecen los eventos.';
$string['privacy:metadata:local_quiz_tools_focus:focus_losses'] = 'Cuántos eventos de pérdida de foco se registraron.';
$string['privacy:metadata:local_quiz_tools_focus:timecreated'] = 'Cuándo se registró la primera pérdida de foco.';
$string['privacy:metadata:geminiapi'] = 'El enunciado de la pregunta de ensayo y la respuesta del estudiante se envían a la API de Google Gemini para obtener una sugerencia de calificación.';
$string['privacy:metadata:geminiapi:questiontext'] = 'El texto de la pregunta de ensayo que se está calificando.';
$string['privacy:metadata:geminiapi:responsetext'] = 'La respuesta escrita por el estudiante.';
$string['privacy:path:focus'] = 'Detección de pérdida de foco';
