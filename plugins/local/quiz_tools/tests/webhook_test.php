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

namespace local_quiz_tools;

/**
 * Tests del servicio del webhook de resultados (Cambio 3).
 *
 * Se cubre todo lo que NO requiere red: validación de la configuración y
 * escritura de la bitácora. La petición HTTP en sí se valida de extremo a
 * extremo contra el receptor Express, no aquí.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_quiz_tools\webhook
 */
final class webhook_test extends \advanced_testcase {

    /**
     * Sin URL configurada el webhook está apagado y el observer no encola nada.
     */
    public function test_disabled_when_no_url(): void {
        $this->resetAfterTest();

        set_config('webhookurl', '', 'local_quiz_tools');

        $this->assertSame('', webhook::get_url());
        $this->assertFalse(webhook::is_enabled());
    }

    /**
     * Se aceptan hosts sin punto (nombres de red de Docker) y puertos.
     *
     * Este es justo el caso que PARAM_URL descartaría, y el motivo por el que
     * el ajuste usa PARAM_RAW_TRIMMED con validación propia.
     *
     * @dataProvider url_provider
     * @param string $configured Valor guardado por el admin.
     * @param string $expected   URL que debe usar la tarea ('' = desactivado).
     */
    public function test_url_validation(string $configured, string $expected): void {
        $this->resetAfterTest();

        set_config('webhookurl', $configured, 'local_quiz_tools');

        $this->assertSame($expected, webhook::get_url());
    }

    /**
     * Casos de URL.
     *
     * @return array<string, array{string, string}>
     */
    public static function url_provider(): array {
        return [
            'host docker con puerto' => [
                'http://webhook-receiver:3000/webhook',
                'http://webhook-receiver:3000/webhook',
            ],
            'https con dominio real' => [
                'https://api.ejemplo.com/moodle/webhook',
                'https://api.ejemplo.com/moodle/webhook',
            ],
            'localhost con puerto' => [
                'http://localhost:3000/webhook',
                'http://localhost:3000/webhook',
            ],
            'sin esquema se rechaza' => [
                'webhook-receiver:3000/webhook',
                '',
            ],
            'esquema no http se rechaza' => [
                'ftp://webhook-receiver/webhook',
                '',
            ],
            'basura se rechaza' => [
                'no soy una url',
                '',
            ],
        ];
    }

    /**
     * El timeout se acota a un rango sensato pase lo que pase en el ajuste.
     */
    public function test_timeout_is_clamped(): void {
        $this->resetAfterTest();

        set_config('webhooktimeout', 0, 'local_quiz_tools');
        $this->assertSame(webhook::MIN_TIMEOUT, webhook::get_timeout());

        set_config('webhooktimeout', 99999, 'local_quiz_tools');
        $this->assertSame(webhook::MAX_TIMEOUT, webhook::get_timeout());

        set_config('webhooktimeout', 15, 'local_quiz_tools');
        $this->assertSame(15, webhook::get_timeout());
    }

    /**
     * Cada envío deja una fila; los reintentos NO pisan la fila anterior.
     */
    public function test_log_keeps_one_row_per_delivery(): void {
        global $DB;
        $this->resetAfterTest();

        $attemptid = 4242;

        webhook::log($attemptid, '{"a":1}', webhook::STATUS_FAILED, 0, 'Connection refused');
        webhook::log($attemptid, '{"a":1}', webhook::STATUS_FAILED, 503, 'Service Unavailable');
        webhook::log($attemptid, '{"a":1}', webhook::STATUS_SUCCESS, 200, '{"ok":true}');

        $this->assertSame(3, $DB->count_records(webhook::TABLE, ['attemptid' => $attemptid]));

        $logs = array_values(webhook::get_logs($attemptid));

        // Orden descendente: el más reciente primero.
        $this->assertSame(webhook::STATUS_SUCCESS, $logs[0]->status);
        $this->assertSame(200, (int) $logs[0]->http_code);
        $this->assertSame(1, $DB->count_records(webhook::TABLE, [
            'attemptid' => $attemptid,
            'status'    => webhook::STATUS_SUCCESS,
        ]));
    }

    /**
     * Un status desconocido nunca se guarda como éxito.
     */
    public function test_unknown_status_falls_back_to_failed(): void {
        $this->resetAfterTest();

        $id = webhook::log(1, '{}', 'lo-que-sea', 200, '');

        global $DB;
        $record = $DB->get_record(webhook::TABLE, ['id' => $id]);

        $this->assertSame(webhook::STATUS_FAILED, $record->status);
    }

    /**
     * La respuesta se trunca para no llenar la tabla con un HTML de error.
     */
    public function test_response_is_truncated(): void {
        global $DB;
        $this->resetAfterTest();

        $id = webhook::log(1, '{}', webhook::STATUS_FAILED, 500, str_repeat('x', 5000));
        $record = $DB->get_record(webhook::TABLE, ['id' => $id]);

        $this->assertSame(webhook::MAX_RESPONSE_LENGTH, \core_text::strlen($record->response));
    }

    /**
     * Un intento inexistente devuelve null: no hay nada que enviar y la tarea
     * debe cerrarse sin reintentar.
     */
    public function test_build_payload_returns_null_for_missing_attempt(): void {
        $this->resetAfterTest();

        $this->assertNull(webhook::build_payload(999999));
    }

    /**
     * Borrar el intento limpia la bitácora (lo hace el observer).
     */
    public function test_delete_for_attempt(): void {
        global $DB;
        $this->resetAfterTest();

        webhook::log(77, '{}', webhook::STATUS_SUCCESS, 200, 'ok');
        $this->assertSame(1, $DB->count_records(webhook::TABLE, ['attemptid' => 77]));

        webhook::delete_for_attempt(77);

        $this->assertSame(0, $DB->count_records(webhook::TABLE, ['attemptid' => 77]));
    }
}
