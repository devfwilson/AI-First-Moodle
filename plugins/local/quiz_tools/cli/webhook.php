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
 * Diagnóstico y prueba del webhook de resultados (Cambio 3) desde CLI.
 *
 * POR QUÉ EXISTE: depurar este cambio a través de la interfaz obliga a entregar
 * un examen y esperar al cron para ver un único mensaje de error. Con esto se
 * prueba el camino completo —configuración, payload, POST y bitácora— en un
 * segundo y sin tocar el navegador.
 *
 * Uso:
 *   php local/quiz_tools/cli/webhook.php                    Estado y últimos envíos.
 *   php local/quiz_tools/cli/webhook.php --last             Payload del último intento entregado.
 *   php local/quiz_tools/cli/webhook.php --attempt=3        Payload de ese intento.
 *   php local/quiz_tools/cli/webhook.php --last --send      Además, lo envía de verdad.
 *   php local/quiz_tools/cli/webhook.php --last --queue     Encola la adhoc task.
 *   php local/quiz_tools/cli/webhook.php --requeue          Quita el backoff de las tareas pendientes.
 *   php local/quiz_tools/cli/webhook.php --logs=20          Últimas N filas de la bitácora.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// OJO: __DIR__ resuelve los enlaces simbólicos. En este docker-compose el
// plugin vive en /plugins/local/quiz_tools y se enlaza a
// /bitnami/moodle/local/quiz_tools, así que __DIR__ acaba en /plugins/... y
// subir tres niveles NO llega al dirroot de Moodle. Mismo bootstrap que
// cli/diagnose.php.
$lqtcandidates = [];

$lqtscript = $_SERVER['SCRIPT_FILENAME'] ?? '';
if ($lqtscript !== '') {
    if ($lqtscript[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $lqtscript)) {
        $lqtscript = getcwd() . DIRECTORY_SEPARATOR . $lqtscript;
    }
    $lqtcandidates[] = dirname($lqtscript, 4) . '/config.php';
}

$lqtcandidates[] = dirname(__DIR__, 3) . '/config.php';

if (getenv('MOODLE_DIRROOT')) {
    $lqtcandidates[] = rtrim((string) getenv('MOODLE_DIRROOT'), '/') . '/config.php';
}
$lqtcandidates[] = '/bitnami/moodle/config.php';

$lqtconfig = null;
foreach ($lqtcandidates as $lqtcandidate) {
    if (is_readable($lqtcandidate)) {
        $lqtconfig = $lqtcandidate;
        break;
    }
}

if ($lqtconfig === null) {
    fwrite(STDERR, 'No se encontro config.php. Rutas probadas:' . PHP_EOL
        . '  ' . implode(PHP_EOL . '  ', $lqtcandidates) . PHP_EOL
        . 'Puedes forzarla con MOODLE_DIRROOT=/ruta/a/moodle' . PHP_EOL);
    exit(1);
}

require($lqtconfig);
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->libdir . '/ddllib.php');

use local_quiz_tools\task\send_webhook_task;
use local_quiz_tools\webhook;

[$options, $unrecognised] = cli_get_params(
    [
        'help'    => false,
        'attempt' => 0,
        'last'    => false,
        'send'    => false,
        'queue'   => false,
        'requeue' => false,
        'logs'    => 0,
    ],
    ['h' => 'help']
);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognised)));
}

if ($options['help']) {
    echo "Diagnostico del webhook de resultados (Cambio 3)

Opciones:
  --attempt=<id>   Trabaja sobre ese quiz_attempts.id.
  --last           Usa el ultimo intento entregado (state = finished).
  --send           Envia el payload AHORA y escribe en la bitacora.
  --queue          Encola la adhoc task en vez de enviar directamente.
  --requeue        Pone nextruntime=0 y faildelay=0 en las tareas pendientes.
  --logs=<n>       Muestra las ultimas n filas de la bitacora (por defecto 10).
  -h, --help       Esta ayuda.
";
    exit(0);
}

/**
 * Imprime una linea de resultado.
 *
 * @param bool $ok
 * @param string $label
 * @param string $detail
 */
function lqtwh_line(bool $ok, string $label, string $detail = ''): void {
    echo str_pad($ok ? '[ OK ]' : '[FALLA]', 8) . $label
        . ($detail !== '' ? ' -> ' . $detail : '') . PHP_EOL;
}

echo PHP_EOL . '=== Configuracion ===' . PHP_EOL;

$rawurl = (string) get_config('local_quiz_tools', 'webhookurl');
$url = webhook::get_url();

lqtwh_line($rawurl !== '', 'Ajuste webhookurl', $rawurl !== '' ? $rawurl : 'VACIO');
lqtwh_line($url !== '', 'URL valida y activa', $url !== '' ? $url : 'la URL no pasa la validacion');
lqtwh_line(true, 'Timeout', webhook::get_timeout() . 's');

$dbman = $DB->get_manager();
$tableok = $dbman->table_exists(new xmldb_table(webhook::TABLE));
lqtwh_line($tableok, 'Tabla ' . webhook::TABLE, $tableok ? 'existe' : 'NO existe: falta correr admin/cli/upgrade.php');

$observerok = class_exists('\local_quiz_tools\event\observer')
    && method_exists('\local_quiz_tools\event\observer', 'attempt_submitted');
lqtwh_line($observerok, 'Observer attempt_submitted', $observerok ? 'registrado' : 'clase o metodo ausente');

$taskok = class_exists('\local_quiz_tools\task\send_webhook_task');
lqtwh_line($taskok, 'Clase de la adhoc task', $taskok ? 'cargable' : 'no se autocarga');

// Comprobacion clave: la funcion que rompio el cron la primera vez.
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
lqtwh_line(function_exists('quiz_rescale_grade'), 'quiz_rescale_grade()', 'desde mod/quiz/locallib.php');

// ---------------------------------------------------------------------------
// Cola de tareas pendientes.
// ---------------------------------------------------------------------------
echo PHP_EOL . '=== Cola de adhoc tasks ===' . PHP_EOL;

$pending = $DB->get_records('task_adhoc', ['classname' => '\local_quiz_tools\task\send_webhook_task'], 'id ASC');

if (!$pending) {
    echo 'No hay tareas pendientes de este plugin.' . PHP_EOL;
} else {
    foreach ($pending as $task) {
        printf(
            "  id=%-4d customdata=%-24s faildelay=%-6d proxima=%s%s",
            $task->id,
            $task->customdata,
            $task->faildelay,
            $task->nextruntime ? userdate($task->nextruntime, '%H:%M:%S') : 'ya',
            PHP_EOL
        );
    }
}

if ($options['requeue'] && $pending) {
    $DB->execute(
        "UPDATE {task_adhoc} SET nextruntime = 0, faildelay = 0 WHERE classname = :cn",
        ['cn' => '\local_quiz_tools\task\send_webhook_task']
    );
    echo PHP_EOL . 'Backoff eliminado: la proxima pasada del cron las ejecuta de inmediato.' . PHP_EOL;
}

// ---------------------------------------------------------------------------
// Intento objetivo.
// ---------------------------------------------------------------------------
$attemptid = (int) $options['attempt'];

if ($options['last'] && $attemptid === 0) {
    $attemptid = (int) $DB->get_field_sql(
        "SELECT id FROM {quiz_attempts}
          WHERE state = :state AND preview = 0
       ORDER BY timefinish DESC, id DESC",
        ['state' => 'finished'],
        IGNORE_MULTIPLE
    );

    if ($attemptid === 0) {
        echo PHP_EOL . 'No hay ningun intento entregado todavia. Entrega un examen y volve a correr esto.' . PHP_EOL;
    }
}

if ($attemptid > 0) {
    echo PHP_EOL . "=== Payload del intento {$attemptid} ===" . PHP_EOL;

    $payload = webhook::build_payload($attemptid);

    if ($payload === null) {
        lqtwh_line(false, 'build_payload', 'devolvio null: el intento no existe o es una vista previa');
    } else {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        echo $json . PHP_EOL;

        if ($options['queue']) {
            $task = new send_webhook_task();
            $task->set_custom_data(['attemptid' => $attemptid]);
            $task->set_component('local_quiz_tools');
            \core\task\manager::queue_adhoc_task($task, true);
            echo PHP_EOL . 'Tarea encolada. Ejecutala con: php admin/cli/cron.php' . PHP_EOL;
        }

        if ($options['send']) {
            echo PHP_EOL . '=== Envio directo ===' . PHP_EOL;

            if ($url === '') {
                lqtwh_line(false, 'Envio', 'no hay URL configurada');
            } else {
                $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $curl = new curl();
                $curl->setHeader([
                    'Content-Type: application/json; charset=utf-8',
                    'Accept: application/json',
                    'User-Agent: MoodleWebhook/local_quiz_tools',
                    'X-Moodle-Attempt-Id: ' . $attemptid,
                ]);

                $response = $curl->post($url, $body, [
                    'CURLOPT_TIMEOUT'        => webhook::get_timeout(),
                    'CURLOPT_CONNECTTIMEOUT' => 5,
                    'CURLOPT_FOLLOWLOCATION' => 0,
                ]);

                $info = $curl->get_info();
                $httpcode = (int) ($info['http_code'] ?? 0);
                $errno = (int) $curl->get_errno();
                $error = (string) $curl->error;
                $ok = ($errno === 0 && $error === '' && $httpcode >= 200 && $httpcode < 300);

                lqtwh_line($ok, 'POST ' . $url, 'HTTP ' . $httpcode
                    . ($error !== '' ? ' | error: ' . $error : '')
                    . ($errno !== 0 ? ' | errno: ' . $errno : ''));

                if (!$ok && $error !== '') {
                    echo PHP_EOL . 'Pistas segun el error:' . PHP_EOL
                        . '  "Could not resolve host"  -> la URL usa localhost; tiene que ser webhook-receiver' . PHP_EOL
                        . '  "Connection refused"      -> el contenedor webhook-receiver esta parado' . PHP_EOL
                        . '  "blocked"                 -> el bloqueo de cURL del sitio; revisa Seguridad HTTP' . PHP_EOL;
                }

                webhook::log(
                    $attemptid,
                    $body,
                    $ok ? webhook::STATUS_SUCCESS : webhook::STATUS_FAILED,
                    $httpcode,
                    trim($error . ' ' . (string) $response)
                );

                echo 'Respuesta: ' . \core_text::substr((string) $response, 0, 500) . PHP_EOL;
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Bitacora.
// ---------------------------------------------------------------------------
$limit = (int) $options['logs'] ?: 10;

echo PHP_EOL . "=== Ultimos {$limit} envios registrados ===" . PHP_EOL;

if (!$tableok) {
    echo 'La tabla no existe todavia.' . PHP_EOL;
} else {
    $logs = $DB->get_records(webhook::TABLE, null, 'id DESC', 'id, attemptid, status, http_code, response, timecreated', 0, $limit);

    if (!$logs) {
        echo 'Sin registros.' . PHP_EOL;
    } else {
        printf("  %-5s %-9s %-8s %-6s %-19s %s%s", 'id', 'intento', 'estado', 'http', 'cuando', 'detalle', PHP_EOL);
        foreach ($logs as $log) {
            printf(
                "  %-5d %-9d %-8s %-6d %-19s %s%s",
                $log->id,
                $log->attemptid,
                $log->status,
                $log->http_code,
                userdate($log->timecreated, '%Y-%m-%d %H:%M:%S'),
                \core_text::substr(str_replace(["\n", "\r"], ' ', (string) $log->response), 0, 60),
                PHP_EOL
            );
        }
    }
}

echo PHP_EOL;
exit(0);
