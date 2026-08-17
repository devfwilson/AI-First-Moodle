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

use local_quiz_tools\ai\gemini_client;

/**
 * Tests del parseo de respuestas del proveedor de IA.
 *
 * Son los puntos que más se rompen cuando el proveedor cambia el formato,
 * y se pueden probar sin tocar la red.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_quiz_tools\ai\gemini_client
 */
final class gemini_client_test extends \advanced_testcase {

    /**
     * Formato actual: Interactions API.
     */
    public function test_extract_text_interactions_format(): void {
        $body = [
            'id'    => 'v1_abc',
            'model' => 'gemini-3.6-flash',
            'steps' => [
                ['type' => 'model_output', 'content' => [
                    ['type' => 'text', 'text' => '{"mark": 7.5}'],
                ]],
            ],
        ];

        $this->assertSame('{"mark": 7.5}', gemini_client::extract_text($body));
    }

    /**
     * Formato legacy :generateContent, por si el sitio apunta al endpoint viejo.
     */
    public function test_extract_text_legacy_format(): void {
        $body = [
            'candidates' => [
                ['content' => ['parts' => [['text' => 'hola']]]],
            ],
        ];

        $this->assertSame('hola', gemini_client::extract_text($body));
    }

    /**
     * Un cuerpo sin texto no debe reventar: devuelve null y el llamador lanza.
     */
    public function test_extract_text_returns_null_when_empty(): void {
        $this->assertNull(gemini_client::extract_text([]));
        $this->assertNull(gemini_client::extract_text(['steps' => [['content' => []]]]));
        $this->assertNull(gemini_client::extract_text(['steps' => [['content' => [['text' => '  ']]]]]));
    }

    /**
     * JSON limpio.
     */
    public function test_decode_plain_json(): void {
        $decoded = gemini_client::decode_json_payload('{"mark": 8, "feedback": "bien"}');

        $this->assertIsArray($decoded);
        $this->assertSame(8, $decoded['mark']);
        $this->assertSame('bien', $decoded['feedback']);
    }

    /**
     * El modelo a veces envuelve el JSON en un bloque markdown.
     */
    public function test_decode_json_in_markdown_fence(): void {
        $text = "```json\n{\"mark\": 3.5, \"feedback\": \"regular\"}\n```";
        $decoded = gemini_client::decode_json_payload($text);

        $this->assertIsArray($decoded);
        $this->assertSame(3.5, $decoded['mark']);
    }

    /**
     * ...y a veces le antepone prosa. El último recurso lo rescata.
     */
    public function test_decode_json_with_surrounding_prose(): void {
        $text = "Claro, aquí tienes la evaluación:\n{\"mark\": 10, \"feedback\": \"excelente\"}\nEspero que ayude.";
        $decoded = gemini_client::decode_json_payload($text);

        $this->assertIsArray($decoded);
        $this->assertSame(10, $decoded['mark']);
    }

    /**
     * Texto sin JSON alguno.
     */
    public function test_decode_returns_null_on_garbage(): void {
        $this->assertNull(gemini_client::decode_json_payload('no puedo calificar esto'));
    }
}
