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
 * Acceso a la tabla local_quiz_tools_focus.
 *
 * El servidor es la única fuente de verdad del contador: el navegador solo
 * avisa "perdí el foco una vez", nunca envía el total. Si el alumno manipula
 * el JS lo peor que consigue es inflar su propio contador, no bajarlo.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class focus_tracker {

    /** @var string Nombre de la tabla. */
    public const TABLE = 'local_quiz_tools_focus';

    /**
     * Registra una pérdida de foco (upsert atómico) y devuelve el total.
     *
     * El índice UNIQUE sobre attemptid es lo que hace esto seguro: si dos
     * peticiones concurrentes intentan crear la fila, una gana y la otra
     * cae en el catch y reintenta el UPDATE.
     *
     * @param int $attemptid quiz_attempts.id
     * @param int $increment Cuánto sumar (normalmente 1).
     * @return int Total acumulado tras la operación.
     */
    public static function register_loss(int $attemptid, int $increment = 1): int {
        global $DB;

        $increment = max(1, min(10, $increment));

        // Insert-first a propósito. $DB->execute() SIEMPRE devuelve true (no
        // reporta filas afectadas), así que "UPDATE y si no afectó nada
        // inserto" no se puede implementar: dejaría una ventana en la que dos
        // peticiones concurrentes pierden un incremento.
        if (!self::exists($attemptid)) {
            try {
                $DB->insert_record(self::TABLE, (object) [
                    'attemptid'    => $attemptid,
                    'focus_losses' => $increment,
                    'timecreated'  => time(),
                ]);
                return $increment;
            } catch (\dml_exception $e) {
                // Perdimos la carrera contra otra petición: el índice UNIQUE
                // sobre attemptid hizo su trabajo. Caemos al UPDATE.
                unset($e);
            }
        }

        // El UPDATE incremental es atómico en el motor: nunca pierde sumas.
        $DB->execute(
            "UPDATE {" . self::TABLE . "}
                SET focus_losses = focus_losses + :inc
              WHERE attemptid = :attemptid",
            ['inc' => $increment, 'attemptid' => $attemptid]
        );

        return self::get_count($attemptid);
    }

    /**
     * ¿Hay ya una fila para este intento?
     *
     * @param int $attemptid
     * @return bool
     */
    public static function exists(int $attemptid): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, ['attemptid' => $attemptid]);
    }

    /**
     * Total de pérdidas de foco de un intento.
     *
     * @param int $attemptid
     * @return int 0 si no hay registro.
     */
    public static function get_count(int $attemptid): int {
        global $DB;
        return (int) $DB->get_field(self::TABLE, 'focus_losses', ['attemptid' => $attemptid], IGNORE_MISSING);
    }

    /**
     * Contadores de varios intentos de una sola consulta.
     *
     * Pensado para la Fase 3, cuando inyectemos la columna en el informe de
     * intentos del profesor: evita el clásico N+1.
     *
     * @param int[] $attemptids
     * @return array attemptid => focus_losses (solo los que tienen registro).
     */
    public static function get_counts(array $attemptids): array {
        global $DB;

        if (empty($attemptids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED, 'att');
        $records = $DB->get_records_select(
            self::TABLE,
            "attemptid $insql",
            $params,
            '',
            'attemptid, focus_losses'
        );

        $result = [];
        foreach ($records as $record) {
            $result[(int) $record->attemptid] = (int) $record->focus_losses;
        }
        return $result;
    }

    /**
     * Contadores de TODOS los intentos de un examen, en una sola consulta.
     *
     * Es lo que alimenta la columna de la tabla de intentos del profesor
     * (Cambio 2). El JOIN contra quiz_attempts garantiza que nunca devolvemos
     * filas huérfanas y acota el resultado al examen pedido.
     *
     * @param int $quizid quiz.id
     * @return array attemptid => focus_losses (solo intentos con registro).
     */
    public static function get_counts_for_quiz(int $quizid): array {
        global $DB;

        if ($quizid <= 0) {
            return [];
        }

        $sql = "SELECT f.attemptid, f.focus_losses
                  FROM {" . self::TABLE . "} f
                  JOIN {quiz_attempts} qa ON qa.id = f.attemptid
                 WHERE qa.quiz = :quizid";

        $records = $DB->get_records_sql($sql, ['quizid' => $quizid]);

        $result = [];
        foreach ($records as $record) {
            $result[(int) $record->attemptid] = (int) $record->focus_losses;
        }
        return $result;
    }

    /**
     * Borra el registro de un intento (útil en tests y al reiniciar un intento).
     *
     * @param int $attemptid
     */
    public static function delete_for_attempt(int $attemptid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['attemptid' => $attemptid]);
    }
}
