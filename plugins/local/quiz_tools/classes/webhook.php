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

use core_text;
use core_user;

/**
 * Servicio del webhook de resultados (Cambio 3).
 *
 * Concentra las tres cosas que NO son "hacer la petición": leer y validar la
 * configuración, construir el payload a partir de la base de datos y escribir
 * la bitácora. La adhoc task queda así reducida a orquestar y a decidir si el
 * fallo merece reintento, que es lo único que de verdad depende del cron.
 *
 * Separarlo también lo hace testeable: build_payload() y log() se pueden
 * ejercitar desde PHPUnit sin levantar un servidor HTTP.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class webhook {

    /** @var string Tabla de bitácora. */
    public const TABLE = 'local_quiz_tools_wh_logs';

    /** @var string Envío aceptado por el receptor (2xx). */
    public const STATUS_SUCCESS = 'success';

    /** @var string Envío rechazado o inalcanzable. */
    public const STATUS_FAILED = 'failed';

    /** @var int Longitud máxima que guardamos de la respuesta del receptor. */
    public const MAX_RESPONSE_LENGTH = 2000;

    /** @var int Timeout mínimo aceptable, en segundos. */
    public const MIN_TIMEOUT = 2;

    /** @var int Timeout máximo aceptable, en segundos. */
    public const MAX_TIMEOUT = 120;

    /**
     * @var string Estado de quiz_attempts en el que las notas ya son definitivas.
     *
     * Coincide con \mod_quiz\quiz_attempt::FINISHED. Se replica como constante
     * propia para no acoplar el plugin a una clase de mod_quiz que aún está en
     * pleno movimiento (process_finish quedó deprecada en 5.0).
     */
    public const STATE_FINISHED = 'finished';

    /**
     * URL del receptor, ya validada y normalizada.
     *
     * Devuelve cadena vacía si no hay nada configurado o si lo configurado no
     * es una URL http/https utilizable. Validamos aquí y no con PARAM_URL
     * porque el receptor vive en la red de Docker y su host no tiene punto
     * (http://webhook-receiver:3000/webhook), caso que PARAM_URL descarta.
     *
     * @return string URL utilizable, o '' si el webhook no está configurado.
     */
    public static function get_url(): string {
        $url = util::get_string_setting('webhookurl');

        if ($url === '') {
            return '';
        }

        $parts = parse_url($url);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return '';
        }

        return $url;
    }

    /**
     * ¿Está el webhook operativo?
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return self::get_url() !== '';
    }

    /**
     * Timeout de la petición, acotado a un rango sensato.
     *
     * @return int Segundos.
     */
    public static function get_timeout(): int {
        $timeout = util::get_int('webhooktimeout');
        return max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $timeout));
    }

    /**
     * Estado actual de un intento.
     *
     * POR QUÉ HACE FALTA (comportamiento real de Moodle 5.0, no documentado en
     * el enunciado): MDL-68806 partió el envío de un intento en DOS
     * transacciones separadas dentro de quiz_attempt:
     *
     *   1. process_submit()            -> state = 'submitted', fija timefinish,
     *                                     DISPARA attempt_submitted, commit.
     *                                     sumgrades TODAVÍA NO se ha calculado.
     *   2. process_grade_submission()  -> califica, escribe sumgrades,
     *                                     state = 'finished', llama a
     *                                     recompute_final_grade() (que es lo que
     *                                     rellena quiz_grades) y dispara
     *                                     attempt_graded.
     *
     * Es decir: cuando nuestro observer se ejecuta, NI la nota del intento NI la
     * nota final existen todavía. Un envío síncrono habría publicado ceros.
     *
     * El diseño asíncrono nos salva por construcción —el cron corre segundos
     * después, con el paso 2 ya cerrado— pero "nos salva por timing" no es una
     * garantía. Si el cron entrara en la ventana entre ambas transacciones, o si
     * el paso 2 fallara y el intento quedara en 'submitted', publicaríamos notas
     * falsas y el registro diría 'success'. De ahí este chequeo explícito.
     *
     * @param int $attemptid quiz_attempts.id
     * @return string|null Estado, o null si el intento ya no existe.
     */
    public static function get_attempt_state(int $attemptid): ?string {
        global $DB;

        $state = $DB->get_field('quiz_attempts', 'state', ['id' => $attemptid], IGNORE_MISSING);

        return $state === false ? null : (string) $state;
    }

    /**
     * Construye el payload del intento.
     *
     * Se hace en la tarea y no en el observer a propósito: son 4 consultas que
     * no tienen por qué correr en la petición del alumno.
     *
     * @param int $attemptid quiz_attempts.id
     * @return array|null Datos listos para json_encode, o null si el intento ya
     *                    no existe o es una vista previa (nada que notificar).
     */
    public static function build_payload(int $attemptid): ?array {
        global $DB, $CFG;

        // OJO: quiz_rescale_grade() vive en locallib.php, NO en lib.php.
        // lib.php es la API pública del módulo (la que carga Moodle sola) y
        // solo incluye locallib.php dentro de algunas de sus funciones. En un
        // cron "limpio" no está cargado y el fatal es
        // "Call to undefined function quiz_rescale_grade()".
        // El síntoma engaña: aparece o no según qué otra tarea haya corrido
        // antes en la misma pasada del cron (quiz_statistics, por ejemplo, sí
        // carga locallib.php y deja la función definida de rebote).
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid], '*', IGNORE_MISSING);

        // El intento pudo borrarse entre el submit y la ejecución del cron.
        // No es un error: no hay nada que enviar y no debe reintentarse.
        if (!$attempt) {
            return null;
        }

        // Las vistas previas del profesor no son resultados reales.
        if (!empty($attempt->preview)) {
            return null;
        }

        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz], '*', IGNORE_MISSING);
        if (!$quiz) {
            return null;
        }

        $course = $DB->get_record('course', ['id' => $quiz->course], 'id, fullname, shortname', IGNORE_MISSING);
        $user = core_user::get_user($attempt->userid, '*', IGNORE_MISSING);

        if (!$user) {
            return null;
        }

        // Nota DEL INTENTO: sumgrades está en la escala interna de las
        // preguntas; hay que reescalarla a la nota máxima del examen para que
        // el número signifique lo mismo que el que ve el alumno.
        $attemptgrade = self::rescale_grade($attempt->sumgrades, $quiz);

        // Nota FINAL del examen: es otra cosa que la nota del intento. Sale de
        // quiz_grades, que es donde Moodle consolida los N intentos del alumno
        // según la política del examen (mayor nota, promedio, primero, último).
        // Con un solo intento coinciden; con varios, NO.
        $finalgrade = $DB->get_field(
            'quiz_grades',
            'grade',
            ['quiz' => $quiz->id, 'userid' => $attempt->userid],
            IGNORE_MISSING
        );

        // El timestamp del resultado es el momento de la entrega. Si por lo que
        // sea no hay timefinish (intento abandonado), caemos a "ahora".
        $timestamp = (int) ($attempt->timefinish ?: time());

        return [
            'event'     => 'quiz_attempt_submitted',
            'site'      => $CFG->wwwroot,
            'timestamp' => $timestamp,
            // ISO-8601 en UTC además del epoch: el receptor no tiene por qué
            // saber en qué zona horaria vive este Moodle.
            'timestampiso' => gmdate('c', $timestamp),
            'student'   => [
                'id'       => (int) $user->id,
                'fullname' => fullname($user),
                'username' => $user->username,
                'email'    => $user->email,
            ],
            'quiz'      => [
                'id'       => (int) $quiz->id,
                'name'     => format_string($quiz->name, true, ['context' => \context_course::instance($quiz->course)]),
                'courseid' => (int) $quiz->course,
                'course'   => $course ? format_string($course->fullname) : null,
                'maxgrade' => $quiz->grade === null ? null : (float) $quiz->grade,
            ],
            'attempt'   => [
                'id'         => (int) $attempt->id,
                'number'     => (int) $attempt->attempt,
                'state'      => $attempt->state,
                'timestart'  => (int) $attempt->timestart,
                'timefinish' => (int) $attempt->timefinish,
                // Nota del intento, ya reescalada a la nota máxima del examen.
                'grade'      => $attemptgrade === null ? null : (float) $attemptgrade,
            ],
            // Nota final consolidada del alumno en este examen.
            'finalgrade' => $finalgrade === false || $finalgrade === null ? null : (float) $finalgrade,
        ];
    }

    /**
     * Reescala la nota cruda del intento a la nota máxima del examen.
     *
     * Delega en quiz_rescale_grade() del core cuando está disponible, que es lo
     * correcto: es la misma función que usa mod_quiz para pintar la nota que ve
     * el alumno, así que los números coinciden por construcción.
     *
     * El fallback aritmético no es paranoia decorativa: esta función ya se movió
     * de sitio una vez (lib.php -> locallib.php) y el precio de que desaparezca
     * es un fatal error dentro del cron, no un aviso. La fórmula es la misma que
     * la del core y ALMOST_ZERO es \mod_quiz\grade_calculator::ALMOST_ZERO.
     *
     * @param mixed     $rawgrade quiz_attempts.sumgrades (puede ser null).
     * @param \stdClass $quiz Registro completo de la tabla quiz.
     * @return float|null Nota en la escala del examen, o null si no hay nota.
     */
    private static function rescale_grade($rawgrade, \stdClass $quiz): ?float {
        if ($rawgrade === null) {
            return null;
        }

        // El tercer argumento (false) devuelve un float y no una cadena ya
        // formateada con los decimales del examen: al receptor le sirve más el
        // número crudo, que puede redondear como quiera.
        if (function_exists('quiz_rescale_grade')) {
            $grade = quiz_rescale_grade($rawgrade, $quiz, false);
            return $grade === null ? null : (float) $grade;
        }

        $almostzero = 0.000005;

        if ((float) $quiz->sumgrades >= $almostzero) {
            return (float) $rawgrade * (float) $quiz->grade / (float) $quiz->sumgrades;
        }

        return 0.0;
    }

    /**
     * Escribe una fila en la bitácora.
     *
     * Se llama SIEMPRE, con éxito y con fallo: el requisito es poder inspeccionar
     * cada envío, no solo los que salieron bien.
     *
     * @param int    $attemptid quiz_attempts.id
     * @param string $payloadjson Cuerpo exacto que se envió.
     * @param string $status self::STATUS_SUCCESS | self::STATUS_FAILED
     * @param int    $httpcode Código HTTP; 0 si no hubo respuesta.
     * @param string $response Cuerpo de la respuesta o error de transporte.
     * @return int id de la fila insertada.
     */
    public static function log(int $attemptid, string $payloadjson, string $status,
            int $httpcode = 0, string $response = ''): int {
        global $DB;

        if ($status !== self::STATUS_SUCCESS) {
            $status = self::STATUS_FAILED;
        }

        // core_text::substr y no substr: la respuesta puede traer multibyte y
        // un corte a mitad de carácter dejaría bytes inválidos en la columna.
        $response = core_text::substr($response, 0, self::MAX_RESPONSE_LENGTH);

        return (int) $DB->insert_record(self::TABLE, (object) [
            'attemptid'   => $attemptid,
            'payload'     => $payloadjson,
            'status'      => $status,
            'http_code'   => $httpcode,
            'response'    => $response,
            'timecreated' => time(),
        ]);
    }

    /**
     * Bitácora de un intento, del envío más reciente al más antiguo.
     *
     * Pensado para inspección desde CLI/tests; la consulta directa a la tabla
     * desde pgAdmin es igual de válida.
     *
     * @param int $attemptid
     * @return array Registros de local_quiz_tools_wh_logs.
     */
    public static function get_logs(int $attemptid): array {
        global $DB;
        return $DB->get_records(self::TABLE, ['attemptid' => $attemptid], 'timecreated DESC, id DESC');
    }

    /**
     * Borra la bitácora de un intento.
     *
     * @param int $attemptid
     */
    public static function delete_for_attempt(int $attemptid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['attemptid' => $attemptid]);
    }
}
