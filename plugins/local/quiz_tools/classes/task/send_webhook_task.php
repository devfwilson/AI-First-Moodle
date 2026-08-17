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

namespace local_quiz_tools\task;

use core\task\adhoc_task;
use curl;
use local_quiz_tools\webhook;
use moodle_exception;

/**
 * Adhoc task que envía el resultado de un intento al webhook externo.
 *
 * Se encola desde \local_quiz_tools\event\observer::attempt_submitted y la
 * ejecuta el cron de Moodle, fuera de la petición del alumno.
 *
 * CONTRATO DE REINTENTOS
 * ----------------------
 * Moodle reintenta una adhoc task cuando execute() lanza una excepción, con
 * backoff exponencial (1m, 2m, 4m... hasta 24h) gestionado por
 * \core\task\manager::adhoc_task_failed(). Por lo tanto, "lanzar o no lanzar"
 * es la única palanca que tenemos y hay que usarla con criterio:
 *
 *   - Fallo de transporte (timeout, DNS, conexión rechazada) -> excepción.
 *   - HTTP 5xx, 408, 429 -> excepción. El receptor está mal AHORA.
 *   - HTTP 4xx (400, 401, 404, 422...) -> NO excepción. Reintentar un payload
 *     que el receptor rechaza por su contenido, o una URL que no existe, es
 *     quemar cron cada pocos minutos durante 24h para obtener siempre el mismo
 *     error. Se registra como fallo en la bitácora y se cierra la tarea.
 *   - Intento borrado / vista previa / sin URL -> NO excepción, no hay nada que
 *     enviar.
 *
 * En todos los casos se escribe primero en local_quiz_tools_wh_logs y sólo
 * después se lanza: la bitácora no puede depender de que la tarea termine bien.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_webhook_task extends adhoc_task {

    /** @var int[] Códigos HTTP que sí merecen reintento pese a no ser 5xx. */
    private const RETRYABLE_4XX = [408, 425, 429];

    /**
     * Nombre visible en Administración > Servidor > Tareas.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskwebhook', 'local_quiz_tools');
    }

    /**
     * Punto de entrada de la tarea.
     *
     * @throws moodle_exception cuando el fallo es transitorio y debe reintentarse.
     */
    public function execute(): void {
        global $CFG;

        // La clase curl de Moodle vive en filelib.php. En cron no está cargada.
        require_once($CFG->libdir . '/filelib.php');

        // 1. Sacar el attemptid del customdata.
        $data = $this->get_custom_data();
        $attemptid = (int) ($data->attemptid ?? 0);

        if ($attemptid <= 0) {
            // customdata corrupto: reintentar no lo va a arreglar.
            mtrace('local_quiz_tools: customdata sin attemptid válido, se descarta la tarea.');
            return;
        }

        $url = webhook::get_url();
        if ($url === '') {
            mtrace("local_quiz_tools: webhook sin URL configurada, no se envía el intento {$attemptid}.");
            return;
        }

        // 2. ¿Están las notas ya calculadas?
        //
        // En Moodle 5.0 el envío de un intento son DOS transacciones: la
        // primera marca 'submitted' y dispara attempt_submitted; la segunda
        // califica y deja el intento en 'finished'. Ver el docblock de
        // webhook::get_attempt_state(). Enviar entre medias publicaría un
        // resultado con notas a cero y lo registraría como 'success', que es
        // peor que no enviar nada.
        $state = webhook::get_attempt_state($attemptid);

        if ($state === null) {
            mtrace("local_quiz_tools: el intento {$attemptid} ya no existe, no se envía.");
            return;
        }

        if ($state !== webhook::STATE_FINISHED) {
            if ($this->get_fail_delay() >= DAYSECS) {
                mtrace("local_quiz_tools: el intento {$attemptid} lleva 24h en estado '{$state}' " .
                       'sin llegar a calificarse. Se abandona el envío.');
                return;
            }

            // Fallo transitorio de manual: la calificación llega en la misma
            // petición web, así que el siguiente pase del cron ya la ve.
            mtrace("local_quiz_tools: el intento {$attemptid} está en estado '{$state}', " .
                   'todavía sin calificar. Se reintenta en la siguiente pasada del cron.');

            throw new moodle_exception('errorwebhooknotgraded', 'local_quiz_tools', '', (object) [
                'attemptid' => $attemptid,
                'state'     => $state,
            ]);
        }

        // 3. Construir el payload consultando la base de datos.
        $payload = webhook::build_payload($attemptid);

        if ($payload === null) {
            mtrace("local_quiz_tools: el intento {$attemptid} ya no existe o es una vista previa, no se envía.");
            return;
        }

        // JSON_UNESCAPED_UNICODE para que "Pérez" viaje como "Pérez" y no como
        // "Pérez": el receptor y los logs quedan legibles.
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            webhook::log($attemptid, '', webhook::STATUS_FAILED, 0, 'json_encode: ' . json_last_error_msg());
            mtrace("local_quiz_tools: no se pudo serializar el payload del intento {$attemptid}.");
            return;
        }

        mtrace("local_quiz_tools: enviando intento {$attemptid} a {$url}");

        // 4. POST con la clase curl nativa de Moodle (respeta proxy, timeouts y
        //    las reglas de seguridad de cURL del sitio).
        $timeout = webhook::get_timeout();

        $curl = new curl();
        $curl->setHeader([
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
            'User-Agent: MoodleWebhook/local_quiz_tools',
            // Permite al receptor correlacionar reintentos del mismo intento.
            'X-Moodle-Attempt-Id: ' . $attemptid,
        ]);

        $response = $curl->post($url, $json, [
            'CURLOPT_TIMEOUT'        => $timeout,
            'CURLOPT_CONNECTTIMEOUT' => min(10, $timeout),
            // Un 30x hacia otro host no es una entrega: preferimos fallar.
            'CURLOPT_FOLLOWLOCATION' => 0,
        ]);

        $info = $curl->get_info();
        $httpcode = (int) ($info['http_code'] ?? 0);
        $errno = (int) $curl->get_errno();
        // $curl->error también se rellena cuando el helper de seguridad de cURL
        // del sitio bloquea la URL, caso en el que errno sigue siendo 0.
        $transporterror = (string) $curl->error;

        $success = ($errno === 0 && $transporterror === '' && $httpcode >= 200 && $httpcode < 300);

        // 5. Bitácora. SIEMPRE, y antes de cualquier throw.
        $detail = $success
            ? (string) $response
            : trim($transporterror . ' ' . (string) $response);

        webhook::log(
            $attemptid,
            $json,
            $success ? webhook::STATUS_SUCCESS : webhook::STATUS_FAILED,
            $httpcode,
            $detail
        );

        if ($success) {
            mtrace("local_quiz_tools: intento {$attemptid} entregado (HTTP {$httpcode}).");
            return;
        }

        // 6. Resiliencia: decidir si este fallo merece reintento.
        $message = $transporterror !== ''
            ? $transporterror
            : 'HTTP ' . $httpcode . ' ' . \core_text::substr((string) $response, 0, 200);

        if (!$this->is_retryable($httpcode, $errno, $transporterror)) {
            mtrace("local_quiz_tools: fallo PERMANENTE en el intento {$attemptid} ({$message}). " .
                   'Queda registrado en local_quiz_tools_wh_logs y no se reintenta.');
            return;
        }

        // Moodle capa el backoff en 24h. Al llegar ahí damos el envío por
        // perdido en lugar de reintentarlo una vez al día para siempre: la
        // bitácora ya tiene todas las evidencias del fallo.
        if ($this->get_fail_delay() >= DAYSECS) {
            mtrace("local_quiz_tools: el intento {$attemptid} lleva 24h de reintentos fallidos " .
                   "({$message}). Se abandona; revisar local_quiz_tools_wh_logs.");
            return;
        }

        mtrace("local_quiz_tools: fallo TRANSITORIO en el intento {$attemptid} ({$message}). " .
               'Se lanza excepción para que el cron reintente.');

        throw new moodle_exception('errorwebhookfailed', 'local_quiz_tools', '', (object) [
            'attemptid' => $attemptid,
            'code'      => $httpcode,
            'error'     => $message,
        ]);
    }

    /**
     * ¿Este fallo puede resolverse solo con esperar?
     *
     * @param int    $httpcode Código HTTP (0 si no hubo respuesta).
     * @param int    $errno Código de error de cURL.
     * @param string $transporterror Mensaje de error de transporte.
     * @return bool
     */
    private function is_retryable(int $httpcode, int $errno, string $transporterror): bool {
        // Nunca llegamos a hablar con el receptor: timeout, DNS, conexión
        // rechazada, TLS. El caso típico de "el servicio se está reiniciando".
        if ($errno !== 0 || $transporterror !== '' || $httpcode === 0) {
            return true;
        }

        if ($httpcode >= 500) {
            return true;
        }

        return in_array($httpcode, self::RETRYABLE_4XX, true);
    }
}
