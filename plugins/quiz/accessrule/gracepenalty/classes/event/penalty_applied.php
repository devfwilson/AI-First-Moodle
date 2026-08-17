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

namespace quizaccess_gracepenalty\event;

use core\event\base;
use mod_quiz\quiz_settings;
use moodle_url;
use stdClass;

/**
 * Se aplicó (o reaplicó) una penalización por entrega en período de gracia.
 *
 * Existe para que el descuento deje rastro en el registro estándar de Moodle
 * (Informes > Registros). Sin esto, la única evidencia de que una nota bajó
 * estaría en una tabla propia que nadie mira: un cambio de calificación
 * automático tiene que ser auditable desde la interfaz.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @property-read array $other {
 *     @var int    quizid          id del cuestionario
 *     @var float  penaltypercent  porcentaje descontado
 *     @var int    secondslate     segundos de retraso
 *     @var float  rawsumgrades    nota bruta antes del descuento
 *     @var float  penalizedsumgrades nota resultante
 * }
 */
class penalty_applied extends base {

    /**
     * Metadatos del evento.
     */
    protected function init(): void {
        $this->data['objecttable'] = 'quiz_attempts';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Nombre legible del evento.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('eventpenaltyapplied', 'quizaccess_gracepenalty');
    }

    /**
     * Descripción para el registro.
     *
     * @return string
     */
    public function get_description(): string {
        return "The attempt with id '{$this->objectid}' by the user with id '{$this->relateduserid}' was submitted " .
            "during the grace period ({$this->other['secondslate']}s late), so a penalty of " .
            "{$this->other['penaltypercent']}% was applied to its grade " .
            "({$this->other['rawsumgrades']} -> {$this->other['penalizedsumgrades']}).";
    }

    /**
     * Enlace al intento penalizado.
     *
     * @return moodle_url
     */
    public function get_url(): moodle_url {
        return new moodle_url('/mod/quiz/review.php', ['attempt' => $this->objectid]);
    }

    /**
     * Construye el evento a partir de la fila de bitácora.
     *
     * @param quiz_settings $quizobj
     * @param stdClass $log fila de quizaccess_gracepenalty_att
     * @return self
     */
    public static function create_from_log(quiz_settings $quizobj, stdClass $log): self {
        return self::create([
            'objectid'      => (int) $log->attemptid,
            'relateduserid' => (int) $log->userid,
            'context'       => $quizobj->get_context(),
            'other'         => [
                'quizid'             => (int) $log->quizid,
                'penaltypercent'     => (float) $log->penaltypercent,
                'secondslate'        => (int) $log->secondslate,
                'rawsumgrades'       => $log->rawsumgrades === null ? null : (float) $log->rawsumgrades,
                'penalizedsumgrades' => $log->penalizedsumgrades === null ? null : (float) $log->penalizedsumgrades,
            ],
        ]);
    }

    /**
     * Validación de los datos obligatorios.
     */
    protected function validate_data(): void {
        parent::validate_data();

        if (!isset($this->other['quizid'])) {
            throw new \coding_exception('The \'quizid\' value must be set in other.');
        }
        if (!isset($this->other['penaltypercent'])) {
            throw new \coding_exception('The \'penaltypercent\' value must be set in other.');
        }
        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
    }

    /**
     * Mapeo para backup/restore.
     *
     * @return array
     */
    public static function get_objectid_mapping(): array {
        return ['db' => 'quiz_attempts', 'restore' => 'quiz_attempt'];
    }

    /**
     * Mapeo de other para backup/restore.
     *
     * @return array
     */
    public static function get_other_mapping(): array {
        return [
            'quizid'             => ['db' => 'quiz', 'restore' => 'quiz'],
            'penaltypercent'     => base::NOT_MAPPED,
            'secondslate'        => base::NOT_MAPPED,
            'rawsumgrades'       => base::NOT_MAPPED,
            'penalizedsumgrades' => base::NOT_MAPPED,
        ];
    }
}
