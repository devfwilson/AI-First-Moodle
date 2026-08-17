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

use mod_quiz\quiz_settings;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
// rule.php y mod_form.php no están bajo classes/, así que no hay autoload: sin
// estos require, createStub(\mod_quiz_mod_form::class) fallaría con "class not
// found" en vez de con un error útil.
require_once($CFG->dirroot . '/course/moodleform_mod.php');
require_once($CFG->dirroot . '/mod/quiz/mod_form.php');
require_once($CFG->dirroot . '/mod/quiz/accessrule/gracepenalty/rule.php');

/**
 * Pruebas de la regla de acceso y de la persistencia de sus ajustes.
 *
 * El caso más valioso aquí es el "ida y vuelta": guardar desde el formulario y
 * comprobar que access_manager vuelve a cargar exactamente lo guardado. Si los
 * nombres de los campos del formulario y los alias de get_settings_sql() dejan
 * de coincidir, el profesor pierde su configuración cada vez que guarda el
 * examen — y es un fallo silencioso que ninguna prueba de interfaz detecta.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quizaccess_gracepenalty
 */
final class rule_test extends \advanced_testcase {

    /**
     * Sin fila de ajustes, la regla no se instancia.
     */
    public function test_make_returns_null_when_disabled(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $quiz = $this->create_quiz();
        $quizobj = quiz_settings::create($quiz->id);

        $this->assertNull(\quizaccess_gracepenalty::make($quizobj, time(), false));
    }

    /**
     * Con la regla activada, make() devuelve una instancia y describe la
     * penalización al alumno.
     */
    public function test_make_and_description_when_enabled(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $quiz = $this->create_quiz();
        $this->save_settings($quiz->id, 1, 15.0, settings_manager::MODE_FIXED);

        $quizobj = quiz_settings::create($quiz->id);
        $rule = \quizaccess_gracepenalty::make($quizobj, time(), false);

        $this->assertInstanceOf(\quizaccess_gracepenalty::class, $rule);
        $this->assertStringContainsString('15', $rule->description());
        // Nunca bloquea el acceso.
        $this->assertFalse($rule->prevent_access());
    }

    /**
     * Ida y vuelta: lo que guarda el formulario es lo que carga el access manager.
     */
    public function test_settings_roundtrip_through_access_manager(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $quiz = $this->create_quiz();
        $this->save_settings($quiz->id, 1, 12.5, settings_manager::MODE_PROGRESSIVE, 40.0, 900);

        // Esta es la misma llamada que hace mod_quiz_mod_form::data_preprocessing()
        // para rellenar el formulario.
        $loaded = \mod_quiz\access_manager::load_settings($quiz->id);

        $this->assertEquals(1, $loaded['gracepenalty_enabled']);
        $this->assertEqualsWithDelta(12.5, (float) $loaded['gracepenalty_penaltypercent'], 0.0001);
        $this->assertSame(settings_manager::MODE_PROGRESSIVE, $loaded['gracepenalty_penaltymode']);
        $this->assertEqualsWithDelta(40.0, (float) $loaded['gracepenalty_maxpenalty'], 0.0001);
        $this->assertEquals(900, (int) $loaded['gracepenalty_graceperiod']);
    }

    /**
     * Un cuestionario sin fila carga igual: el LEFT JOIN no puede romper nada.
     */
    public function test_settings_sql_left_join_is_safe(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $quiz = $this->create_quiz();
        $loaded = \mod_quiz\access_manager::load_settings($quiz->id);

        $this->assertArrayHasKey('gracepenalty_enabled', $loaded);
        $this->assertNull($loaded['gracepenalty_enabled']);

        // Y from_quiz_object() traduce ese null a "apagado" sin avisos de PHP.
        $settings = settings_manager::from_quiz_object(quiz_settings::create($quiz->id)->get_quiz());
        $this->assertSame(0, $settings->enabled);
    }

    /**
     * LA prueba del Cambio 4: el vencimiento del intento se extiende.
     *
     * Si esto se rompe, el intento se cierra al agotarse el límite y el alumno
     * no puede seguir respondiendo: el plugin deja de hacer lo único que se le
     * pide. Se comprueba a través de access_manager, que es quien decide de
     * verdad, no llamando a end_time() directamente.
     */
    public function test_the_attempt_deadline_is_extended_by_the_grace_period(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $quiz = $this->create_quiz();
        $this->save_settings($quiz->id, 1, 10.0, settings_manager::MODE_FIXED, 100.0, 900);

        $timestart = time();
        $attempt = (object) ['timestart' => $timestart, 'preview' => 0];

        $quizobj = quiz_settings::create($quiz->id);
        $endtime = $quizobj->get_access_manager($timestart)->get_end_time($attempt);

        // Límite 600 s + prórroga 900 s. Sin la regla serían 600.
        $this->assertSame($timestart + 600 + 900, $endtime);

        // Y el temporizador del alumno cuenta hasta ese final, no hasta el
        // límite: si contara hasta el límite, el JS del core enviaría el
        // intento al llegar a cero y la prórroga no existiría.
        $this->assertSame(
            1500,
            $quizobj->get_access_manager($timestart)->get_time_left_display($attempt, $timestart)
        );
    }

    /**
     * La extensión se consigue sustituyendo a quizaccess_timelimit.
     *
     * access_manager::get_end_time() se queda con el MÍNIMO de todas las
     * reglas, así que sin esta sustitución la del límite de tiempo seguiría
     * ganando y no habría prórroga posible.
     */
    public function test_the_time_limit_rule_is_superceded(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $quiz = $this->create_quiz();
        $this->save_settings($quiz->id, 1, 10.0, settings_manager::MODE_FIXED);

        $quizobj = quiz_settings::create($quiz->id);
        $rule = \quizaccess_gracepenalty::make($quizobj, time(), false);

        $this->assertContains('timelimit', $rule->get_superceded_rules());

        // Y como la sustituimos, heredamos su aviso previo: el alumno tiene que
        // seguir viendo el límite de tiempo antes de empezar.
        $this->assertStringContainsString(
            format_time(600),
            implode(' ', (array) $rule->description())
        );
    }

    /**
     * Sin límite de tiempo la regla no se instancia: no hay nada que prorrogar
     * y superseder a quizaccess_timelimit sería absurdo.
     */
    public function test_make_returns_null_without_a_time_limit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course'          => $course->id,
            'grade'           => 10.0,
            'timelimit'       => 0,
            'overduehandling' => 'autosubmit',
        ]);
        $this->save_settings($quiz->id, 1, 10.0, settings_manager::MODE_FIXED);

        $quizobj = quiz_settings::create($quiz->id);
        $this->assertNull(\quizaccess_gracepenalty::make($quizobj, time(), false));
    }

    /**
     * La regla exige el modo de autoenvío.
     *
     * Con 'graceperiod' el core añadiría su propia ventana encima de la
     * nuestra; con 'autoabandon' tiraría el intento en lugar de enviarlo.
     */
    public function test_validation_requires_autosubmit(): void {
        $this->resetAfterTest();

        $form = $this->createStub(\mod_quiz_mod_form::class);

        $errors = \quizaccess_gracepenalty::validate_settings_form_fields([], [
            'gracepenalty_enabled'         => 1,
            'gracepenalty_graceperiod'     => 600,
            'gracepenalty_penaltypercent'  => 10,
            'gracepenalty_maxpenalty'      => 100,
            'timelimit'                    => 600,
            'overduehandling'              => 'graceperiod',
        ], [], $form);

        $this->assertArrayHasKey('gracepenalty_enabled', $errors);
    }

    /**
     * Sin límite de tiempo no hay nada que prorrogar.
     */
    public function test_validation_requires_a_time_limit(): void {
        $this->resetAfterTest();

        $form = $this->createStub(\mod_quiz_mod_form::class);

        $errors = \quizaccess_gracepenalty::validate_settings_form_fields([], [
            'gracepenalty_enabled'         => 1,
            'gracepenalty_graceperiod'     => 600,
            'gracepenalty_penaltypercent'  => 10,
            'gracepenalty_maxpenalty'      => 100,
            'timelimit'                    => 0,
            'overduehandling'              => 'autosubmit',
        ], [], $form);

        $this->assertArrayHasKey('gracepenalty_enabled', $errors);
    }

    /**
     * Un porcentaje fuera de rango también se rechaza.
     */
    public function test_validation_rejects_out_of_range_percent(): void {
        $this->resetAfterTest();

        $form = $this->createStub(\mod_quiz_mod_form::class);

        $errors = \quizaccess_gracepenalty::validate_settings_form_fields([], [
            'gracepenalty_enabled'         => 1,
            'gracepenalty_graceperiod'     => 600,
            'gracepenalty_penaltypercent'  => 150,
            'gracepenalty_maxpenalty'      => 100,
            'timelimit'                    => 600,
            'overduehandling'              => 'autosubmit',
        ], [], $form);

        $this->assertArrayHasKey('gracepenalty_penaltypercent', $errors);
    }

    /**
     * Borrar el cuestionario se lleva los ajustes y la bitácora.
     */
    public function test_delete_settings_cleans_up(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();

        $quiz = $this->create_quiz();
        $this->save_settings($quiz->id, 1, 10.0, settings_manager::MODE_FIXED);

        $this->assertTrue($DB->record_exists(settings_manager::TABLE, ['quizid' => $quiz->id]));

        \quizaccess_gracepenalty::delete_settings($quiz);

        $this->assertFalse($DB->record_exists(settings_manager::TABLE, ['quizid' => $quiz->id]));
        $this->assertFalse($DB->record_exists(penalty_manager::TABLE, ['quizid' => $quiz->id]));
    }

    // ------------------------------------------------------------------
    // Helpers.
    // ------------------------------------------------------------------

    /**
     * Cuestionario con límite de tiempo y período de gracia.
     *
     * @return \stdClass
     */
    private function create_quiz(): \stdClass {
        $course = $this->getDataGenerator()->create_course();

        return $this->getDataGenerator()->create_module('quiz', [
            'course'          => $course->id,
            'grade'           => 10.0,
            'timelimit'       => 600,
            'overduehandling' => 'autosubmit',
        ]);
    }

    /**
     * Guarda ajustes pasando por el mismo camino que el formulario del quiz.
     *
     * @param int $quizid
     * @param int $enabled
     * @param float $percent
     * @param string $mode
     * @param float $max
     */
    private function save_settings(
        int $quizid,
        int $enabled,
        float $percent,
        string $mode,
        float $max = 100.0,
        int $graceperiod = 600
    ): void {
        \quizaccess_gracepenalty::save_settings((object) [
            'id'                           => $quizid,
            'gracepenalty_enabled'         => $enabled,
            'gracepenalty_graceperiod'     => $graceperiod,
            'gracepenalty_penaltypercent'  => $percent,
            'gracepenalty_penaltymode'     => $mode,
            'gracepenalty_maxpenalty'      => $max,
        ]);
    }
}
