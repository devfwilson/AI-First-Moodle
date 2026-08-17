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

namespace quizaccess_gracepenalty;

use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;
use question_engine;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Pruebas del motor de penalización.
 *
 * Lo que se comprueba de verdad (no humo):
 *   - la aritmética del descuento, incluido el modo progresivo y su tope;
 *   - que un intento entregado dentro del período de gracia baja de nota Y esa
 *     nota llega al libro de calificaciones;
 *   - que un intento puntual no se toca;
 *   - que reconciliar N veces da el mismo resultado que reconciliar una;
 *   - que tras una recalificación del core el descuento se vuelve a aplicar
 *     sobre la nota nueva, no sobre una ya penalizada.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quizaccess_gracepenalty\penalty_manager
 */
final class penalty_manager_test extends \advanced_testcase {

    /**
     * Aritmética del modo fijo: el retraso no cambia el descuento.
     */
    public function test_compute_penalty_fixed(): void {
        $this->assertEqualsWithDelta(
            10.0,
            penalty_manager::compute_penalty(10.0, settings_manager::MODE_FIXED, 1, 100.0),
            0.0001
        );
        $this->assertEqualsWithDelta(
            10.0,
            penalty_manager::compute_penalty(10.0, settings_manager::MODE_FIXED, 3600, 100.0),
            0.0001
        );
    }

    /**
     * Aritmética del modo progresivo: por minuto EMPEZADO y con tope.
     */
    public function test_compute_penalty_progressive(): void {
        $mode = settings_manager::MODE_PROGRESSIVE;

        // 1 segundo ya cuenta como el primer minuto empezado.
        $this->assertEqualsWithDelta(10.0, penalty_manager::compute_penalty(10.0, $mode, 1, 100.0), 0.0001);
        $this->assertEqualsWithDelta(10.0, penalty_manager::compute_penalty(10.0, $mode, 60, 100.0), 0.0001);
        $this->assertEqualsWithDelta(20.0, penalty_manager::compute_penalty(10.0, $mode, 61, 100.0), 0.0001);
        $this->assertEqualsWithDelta(50.0, penalty_manager::compute_penalty(10.0, $mode, 300, 100.0), 0.0001);

        // El tope manda.
        $this->assertEqualsWithDelta(30.0, penalty_manager::compute_penalty(10.0, $mode, 3600, 30.0), 0.0001);

        // Y nunca se pasa del 100% aunque el tope venga mal configurado.
        $this->assertEqualsWithDelta(100.0, penalty_manager::compute_penalty(50.0, $mode, 3600, 999.0), 0.0001);
    }

    /**
     * Un intento entregado en el período de gracia baja de nota y el descuento
     * llega al gradebook.
     */
    public function test_penalty_applied_and_pushed_to_gradebook(): void {
        $this->resetAfterTest();

        [$quiz, $user] = $this->create_quiz_with_penalty(10.0);
        $attemptobj = $this->submit_attempt($quiz, $user, 120);

        $attempt = $this->reload_attempt($attemptobj->get_attemptid());

        // La pregunta vale 1 punto y se responde bien: bruto 1.0, penalizado 0.9.
        $this->assertEqualsWithDelta(0.9, (float) $attempt->sumgrades, 0.0001);

        $log = penalty_manager::get_applied_penalty((int) $attempt->id);
        $this->assertNotNull($log);
        $this->assertEqualsWithDelta(10.0, (float) $log->penaltypercent, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $log->rawsumgrades, 0.0001);
        $this->assertEqualsWithDelta(0.9, (float) $log->penalizedsumgrades, 0.0001);
        $this->assertGreaterThan(0, (int) $log->secondslate);

        // El examen vale 10, así que 0.9/1.0 se reescala a 9.0 en el gradebook.
        $this->assertEqualsWithDelta(9.0, $this->get_gradebook_grade($quiz, $user), 0.0001);
    }

    /**
     * Un intento entregado a tiempo no se toca.
     */
    public function test_on_time_attempt_is_not_penalised(): void {
        $this->resetAfterTest();

        [$quiz, $user] = $this->create_quiz_with_penalty(10.0);
        // Termina 60 segundos ANTES del vencimiento.
        $attemptobj = $this->submit_attempt($quiz, $user, -60);

        $attempt = $this->reload_attempt($attemptobj->get_attemptid());

        $this->assertEqualsWithDelta(1.0, (float) $attempt->sumgrades, 0.0001);
        $this->assertNull(penalty_manager::get_applied_penalty((int) $attempt->id));
        $this->assertEqualsWithDelta(10.0, $this->get_gradebook_grade($quiz, $user), 0.0001);
    }

    /**
     * Reconciliar varias veces no acumula descuentos.
     *
     * Es la garantía que sostiene todo el diseño: los observers pueden
     * dispararse más de una vez (recalificación, corrección manual, CLI) y la
     * nota tiene que quedar siempre en el mismo sitio.
     */
    public function test_reconcile_is_idempotent(): void {
        $this->resetAfterTest();

        [$quiz, $user] = $this->create_quiz_with_penalty(10.0);
        $attemptobj = $this->submit_attempt($quiz, $user, 120);
        $attemptid = $attemptobj->get_attemptid();

        for ($i = 0; $i < 5; $i++) {
            penalty_manager::reconcile($attemptid);
        }

        $attempt = $this->reload_attempt($attemptid);
        $this->assertEqualsWithDelta(0.9, (float) $attempt->sumgrades, 0.0001);
    }

    /**
     * Si el core recalcula la nota, el descuento se reaplica sobre la nueva.
     *
     * Se simula lo que hace el core al recalificar o al corregir a mano un
     * ensayo (el Cambio 1): reescribir sumgrades con el total bruto.
     */
    public function test_penalty_is_reapplied_after_core_recalculation(): void {
        global $DB;

        $this->resetAfterTest();

        [$quiz, $user] = $this->create_quiz_with_penalty(10.0);
        $attemptobj = $this->submit_attempt($quiz, $user, 120);
        $attemptid = $attemptobj->get_attemptid();

        $this->assertEqualsWithDelta(0.9, (float) $this->reload_attempt($attemptid)->sumgrades, 0.0001);

        // El core recalcula y deja la nota bruta otra vez.
        $DB->set_field('quiz_attempts', 'sumgrades', 1.0, ['id' => $attemptid]);

        penalty_manager::reconcile($attemptid);

        $attempt = $this->reload_attempt($attemptid);
        $this->assertEqualsWithDelta(0.9, (float) $attempt->sumgrades, 0.0001);

        $log = penalty_manager::get_applied_penalty($attemptid);
        // La bruta de referencia vuelve a ser 1.0, no 0.9: no se penaliza sobre
        // lo ya penalizado.
        $this->assertEqualsWithDelta(1.0, (float) $log->rawsumgrades, 0.0001);
    }

    /**
     * Al desactivar la regla, la nota original se devuelve.
     */
    public function test_disabling_the_rule_reverts_the_grade(): void {
        global $DB;

        $this->resetAfterTest();

        [$quiz, $user] = $this->create_quiz_with_penalty(10.0);
        $attemptobj = $this->submit_attempt($quiz, $user, 120);
        $attemptid = $attemptobj->get_attemptid();

        $this->assertEqualsWithDelta(0.9, (float) $this->reload_attempt($attemptid)->sumgrades, 0.0001);

        $DB->set_field(settings_manager::TABLE, 'enabled', 0, ['quizid' => $quiz->id]);
        penalty_manager::reconcile($attemptid);

        $this->assertEqualsWithDelta(1.0, (float) $this->reload_attempt($attemptid)->sumgrades, 0.0001);
        $this->assertEqualsWithDelta(10.0, $this->get_gradebook_grade($quiz, $user), 0.0001);
    }

    /**
     * El vencimiento es el menor entre "inicio + límite de tiempo" y "cierre".
     */
    public function test_due_date_uses_the_earliest_deadline(): void {
        $attempt = (object) ['timestart' => 1000];

        // Solo límite de tiempo.
        $this->assertSame(1600, penalty_manager::get_due_date($attempt, (object) [
            'timelimit' => 600, 'timeclose' => 0,
        ]));

        // Solo fecha de cierre.
        $this->assertSame(1400, penalty_manager::get_due_date($attempt, (object) [
            'timelimit' => 0, 'timeclose' => 1400,
        ]));

        // Los dos: gana el más temprano.
        $this->assertSame(1400, penalty_manager::get_due_date($attempt, (object) [
            'timelimit' => 600, 'timeclose' => 1400,
        ]));

        // Ninguno: no hay plazo que incumplir.
        $this->assertNull(penalty_manager::get_due_date($attempt, (object) [
            'timelimit' => 0, 'timeclose' => 0,
        ]));
    }

    // ------------------------------------------------------------------
    // Helpers.
    // ------------------------------------------------------------------

    /**
     * Entrega tardía en un examen con pregunta de ENSAYO: el descuento no se
     * pierde por no haber nota todavía.
     *
     * Este es el caso que se escapaba. Todas las demás pruebas usan solo
     * verdadero/falso, que se corrige solo: al entregar ya hay sumgrades y el
     * descuento se aplica. Con un ensayo pendiente,
     * question_usage::get_total_mark() devuelve NULL y sumgrades queda a NULL,
     * así que no hay nada sobre lo que descontar en ese instante.
     *
     * El comportamiento correcto es en dos tiempos:
     *   1. al entregar, el retraso queda registrado como PENDIENTE;
     *   2. al corregir el ensayo, el descuento se aplica sobre la nota real.
     */
    public function test_penalty_survives_pending_manual_grading(): void {
        $this->resetAfterTest();

        [$quiz, $user, $essayslot] = $this->create_quiz_with_essay(10.0);
        $attemptobj = $this->submit_attempt($quiz, $user, 120);
        $attemptid = $attemptobj->get_attemptid();

        // 1. Sin nota todavía: el ensayo espera al profesor.
        $attempt = $this->reload_attempt($attemptid);
        $this->assertNull($attempt->sumgrades);

        // No hay descuento aplicado -no puede haberlo-, pero sí constancia de
        // que el intento llegó tarde y de cuánto va a costar.
        $this->assertNull(penalty_manager::get_applied_penalty($attemptid));

        $pending = penalty_manager::get_pending_penalty($attemptid);
        $this->assertNotNull($pending, 'el retraso debe quedar registrado como pendiente');
        $this->assertEqualsWithDelta(10.0, (float) $pending->penaltypercent, 0.0001);
        $this->assertGreaterThan(0, (int) $pending->secondslate);

        // 2. El profesor corrige el ensayo: 4 de 5.
        $this->grade_essay($attemptid, $essayslot, 4.0);
        penalty_manager::reconcile($attemptid);

        // Bruto = 1 (TF) + 4 (ensayo) = 5. Penalizado = 4.5.
        $attempt = $this->reload_attempt($attemptid);
        $this->assertEqualsWithDelta(4.5, (float) $attempt->sumgrades, 0.0001);

        $log = penalty_manager::get_applied_penalty($attemptid);
        $this->assertNotNull($log, 'al corregir, el descuento pendiente debe aplicarse');
        $this->assertEqualsWithDelta(5.0, (float) $log->rawsumgrades, 0.0001);
        $this->assertEqualsWithDelta(4.5, (float) $log->penalizedsumgrades, 0.0001);
        $this->assertNull(penalty_manager::get_pending_penalty($attemptid));
    }

    /**
     * Igual que create_quiz_with_penalty(), pero añadiendo una pregunta de
     * ensayo (corrección manual) después de la de verdadero/falso.
     *
     * @param float $percent
     * @return array [stdClass $quiz, stdClass $user, int $essayslot]
     */
    private function create_quiz_with_essay(float $percent): array {
        global $DB;

        [$quiz, $user] = $this->create_quiz_with_penalty($percent);

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $cat = $questiongenerator->create_question_category();
        $essay = $questiongenerator->create_question('essay', null, ['category' => $cat->id]);
        quiz_add_quiz_question($essay->id, $quiz, 0, 5.0);

        // El examen pasa a valer 1 (TF) + 5 (ensayo).
        $DB->set_field('quiz', 'sumgrades', 6, ['id' => $quiz->id]);

        return [$DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST), $user, 2];
    }

    /**
     * Califica a mano la pregunta de ensayo, como haría el profesor desde la
     * pantalla de calificación manual (que es lo que dispara el Cambio 1).
     *
     * @param int $attemptid
     * @param int $slot
     * @param float $mark
     */
    private function grade_essay(int $attemptid, int $slot, float $mark): void {
        $attemptobj = quiz_attempt::create($attemptid);
        $attemptobj->process_submitted_actions(time(), false, [
            $slot => [
                '-comment'    => 'Correcto en lo esencial.',
                '-commentformat' => FORMAT_HTML,
                '-mark'       => $mark,
                '-maxmark'    => 5.0,
                ':minfraction' => 0,
                ':maxfraction' => 1,
            ],
        ]);
    }

    /**
     * Crea curso, examen con período de gracia y regla activada, y un alumno.
     *
     * @param float $percent porcentaje de penalización
     * @param string $mode settings_manager::MODE_*
     * @return array [stdClass $quiz, stdClass $user]
     */
    private function create_quiz_with_penalty(
        float $percent,
        string $mode = settings_manager::MODE_FIXED
    ): array {
        global $DB;

        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, 'student');

        $quiz = $generator->create_module('quiz', [
            'course'          => $course->id,
            'grade'           => 10.0,
            'sumgrades'       => 1,
            'timelimit'       => 600,
            // autosubmit: es el modo que la regla exige. La prórroga la pone el
            // plugin extendiendo end_time, no quiz.graceperiod.
            'overduehandling' => 'autosubmit',
        ]);

        // Una pregunta de verdadero/falso, valor 1 punto.
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $cat = $questiongenerator->create_question_category();
        $question = $questiongenerator->create_question('truefalse', null, ['category' => $cat->id]);
        quiz_add_quiz_question($question->id, $quiz);

        $DB->insert_record(settings_manager::TABLE, (object) [
            'quizid'         => $quiz->id,
            'enabled'        => 1,
            'graceperiod'    => 600,
            'penaltypercent' => $percent,
            'penaltymode'    => $mode,
            'maxpenalty'     => 100,
            'usermodified'   => 0,
            'timecreated'    => time(),
            'timemodified'   => time(),
        ]);

        return [$quiz, $user];
    }

    /**
     * Inicia un intento, lo responde bien y lo entrega con el desfase indicado.
     *
     * @param \stdClass $quiz
     * @param \stdClass $user
     * @param int $offsetfromdue segundos respecto al vencimiento (negativo = a tiempo)
     * @return quiz_attempt
     */
    private function submit_attempt(\stdClass $quiz, \stdClass $user, int $offsetfromdue): quiz_attempt {
        $quizobj = quiz_settings::create($quiz->id, $user->id);

        // Se coloca el inicio en el pasado para que el vencimiento
        // (inicio + timelimit) caiga justo donde queremos respecto a "ahora".
        $timefinish = time();
        $timestart = $timefinish - (int) $quizobj->get_quiz()->timelimit - $offsetfromdue;

        $quba = question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);

        $attempt = quiz_create_attempt($quizobj, 1, false, $timestart, false, $user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $timestart);
        quiz_attempt_save_started($quizobj, $quba, $attempt);

        $attemptobj = quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($timestart, false, [1 => ['answer' => 1]]);

        // Ruta moderna (5.0): enviar y luego calificar. process_finish() está
        // deprecado y emite debugging(), lo que haría fallar la prueba.
        $attemptobj = quiz_attempt::create($attempt->id);
        $attemptobj->process_submit($timefinish, false, $timefinish, true);
        $attemptobj->process_grade_submission($timefinish);

        // Los observers son externos: se entregan al hacer commit. En pruebas no
        // hay una transacción envolvente, pero se fuerza la reconciliación para
        // que el test no dependa del momento exacto de entrega del evento.
        penalty_manager::reconcile($attempt->id);

        return quiz_attempt::create($attempt->id);
    }

    /**
     * Relee la fila del intento desde la base.
     *
     * @param int $attemptid
     * @return \stdClass
     */
    private function reload_attempt(int $attemptid): \stdClass {
        global $DB;
        return $DB->get_record('quiz_attempts', ['id' => $attemptid], '*', MUST_EXIST);
    }

    /**
     * Nota del alumno en el libro de calificaciones.
     *
     * @param \stdClass $quiz
     * @param \stdClass $user
     * @return float|null
     */
    private function get_gradebook_grade(\stdClass $quiz, \stdClass $user): ?float {
        $grades = grade_get_grades($quiz->course, 'mod', 'quiz', $quiz->id, [$user->id]);
        $grade = $grades->items[0]->grades[$user->id]->grade ?? null;

        return $grade === null ? null : (float) $grade;
    }
}
