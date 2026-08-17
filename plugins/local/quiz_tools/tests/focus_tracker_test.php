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
 * Tests del contador de pérdidas de foco.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_quiz_tools\focus_tracker
 */
final class focus_tracker_test extends \advanced_testcase {

    /**
     * Sin registro previo, el conteo es 0 (no null, no excepción).
     */
    public function test_count_is_zero_when_no_record(): void {
        $this->resetAfterTest();

        $this->assertSame(0, focus_tracker::get_count(999999));
        $this->assertFalse(focus_tracker::exists(999999));
    }

    /**
     * La primera llamada crea la fila; las siguientes acumulan.
     */
    public function test_register_loss_creates_then_increments(): void {
        global $DB;
        $this->resetAfterTest();

        $attemptid = 4242;

        $this->assertSame(1, focus_tracker::register_loss($attemptid));
        $this->assertSame(2, focus_tracker::register_loss($attemptid));
        $this->assertSame(3, focus_tracker::register_loss($attemptid));

        // Una sola fila por intento: el índice UNIQUE es lo que lo garantiza.
        $this->assertSame(1, $DB->count_records(focus_tracker::TABLE, ['attemptid' => $attemptid]));
        $this->assertSame(3, focus_tracker::get_count($attemptid));
    }

    /**
     * Los intentos no se pisan entre sí.
     */
    public function test_counters_are_isolated_per_attempt(): void {
        $this->resetAfterTest();

        focus_tracker::register_loss(1);
        focus_tracker::register_loss(1);
        focus_tracker::register_loss(2);

        $this->assertSame(2, focus_tracker::get_count(1));
        $this->assertSame(1, focus_tracker::get_count(2));
    }

    /**
     * El incremento se acota: un cliente manipulado no puede sumar 10000.
     */
    public function test_increment_is_clamped(): void {
        $this->resetAfterTest();

        $this->assertSame(10, focus_tracker::register_loss(7, 10000));
        $this->assertSame(11, focus_tracker::register_loss(7, -5));
    }

    /**
     * get_counts() resuelve varios intentos en una sola consulta.
     */
    public function test_get_counts_bulk(): void {
        $this->resetAfterTest();

        focus_tracker::register_loss(11);
        focus_tracker::register_loss(11);
        focus_tracker::register_loss(12);

        $counts = focus_tracker::get_counts([11, 12, 13]);

        $this->assertSame([11 => 2, 12 => 1], $counts);
        $this->assertSame([], focus_tracker::get_counts([]));
    }

    /**
     * Al borrar el intento se limpia el registro (lo usa el observer).
     */
    public function test_delete_for_attempt(): void {
        $this->resetAfterTest();

        focus_tracker::register_loss(55);
        $this->assertTrue(focus_tracker::exists(55));

        focus_tracker::delete_for_attempt(55);

        $this->assertFalse(focus_tracker::exists(55));
        $this->assertSame(0, focus_tracker::get_count(55));
    }
}
