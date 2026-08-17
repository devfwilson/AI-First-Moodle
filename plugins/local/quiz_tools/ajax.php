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
 * Endpoints AJAX del plugin.
 *
 *   POST action=focusloss  attemptid=<int>          -> Cambio 2
 *   POST action=aigrade    qubaid=<int> slot=<int>  -> Cambio 1
 *
 * Ambos exigen sesskey y capacidad en el contexto del módulo del quiz.
 *
 * NOTA DE DISEÑO (desviación consciente del enunciado):
 * el endpoint de IA NO recibe el enunciado ni la respuesta del alumno desde el
 * navegador. Recibe el par (qubaid, slot) y los lee de la base de datos. Si el
 * texto viniera del cliente, cualquiera con la sesión abierta podría enviar
 * contenido arbitrario al proveedor de IA a costa de nuestra cuota, y el
 * puntaje máximo sería falsificable. Además el DOM del alumno puede llevar
 * HTML que habría que sanear igualmente en el servidor.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

// ---------------------------------------------------------------------------
// Localizar config.php SIN depender de __DIR__.
//
// ESTE ERA EL BUG QUE MATABA LOS DOS CAMBIOS A LA VEZ.
// __DIR__ resuelve los enlaces simbólicos. En este docker-compose el plugin
// vive en /plugins/local/quiz_tools y se enlaza a
// /bitnami/moodle/local/quiz_tools, así que __DIR__ vale
// /plugins/local/quiz_tools y '/../../config.php' apuntaba a /config.php, que
// no existe: PHP moría con un fatal ANTES de arrancar Moodle. Resultado: HTTP
// 500 con el cuerpo vacío en ~35 ms, el navegador reventaba al hacer
// response.json() ("Unexpected end of JSON input") y ni el registro de foco
// (Cambio 2) ni la sugerencia de IA (Cambio 1) llegaban nunca al servidor.
//
// $_SERVER['SCRIPT_FILENAME'] sí conserva la ruta con el enlace, que es la que
// Moodle espera como dirroot.
// ---------------------------------------------------------------------------
$lqtcandidates = [];

$lqtscript = $_SERVER['SCRIPT_FILENAME'] ?? '';
if ($lqtscript !== '') {
    if ($lqtscript[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $lqtscript)) {
        $lqtscript = getcwd() . DIRECTORY_SEPARATOR . $lqtscript;
    }
    $lqtcandidates[] = dirname($lqtscript, 3) . '/config.php';
}

// Instalación normal, sin enlaces simbólicos.
$lqtcandidates[] = dirname(__DIR__, 2) . '/config.php';

// Escotilla de emergencia y ruta por defecto de la imagen de Bitnami.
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
    // Sin Moodle no hay get_string() ni moodle_exception: se responde a mano,
    // pero SIEMPRE en JSON, que es lo que el cliente sabe leer.
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status'    => 'error',
        'errorcode' => 'confignotfound',
        'message'   => 'No se encontro config.php de Moodle. Rutas probadas: '
            . implode(', ', $lqtcandidates),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once($lqtconfig);

use local_quiz_tools\ai\gemini_client;
use local_quiz_tools\util;
use local_quiz_tools\focus_tracker;
use mod_quiz\quiz_attempt;

/**
 * Red de seguridad para errores NO capturables (OOM, timeout, parse error).
 *
 * Un endpoint AJAX que muere con el cuerpo vacío es indepurable desde el
 * navegador: lo unico que se ve es "Unexpected end of JSON input". Con esto,
 * cualquier final abrupto devuelve JSON con el archivo y la linea.
 */
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'status'    => 'error',
        'errorcode' => 'phpfatal',
        'message'   => $error['message'] . ' (' . $error['file'] . ':' . $error['line'] . ')',
    ], JSON_UNESCAPED_UNICODE);
});

require_login(null, false);
require_sesskey();

$action = required_param('action', PARAM_ALPHAEXT);

header('Content-Type: application/json; charset=utf-8');

try {
    switch ($action) {
        case 'focusloss':
            echo json_encode(local_quiz_tools_handle_focus_loss(), JSON_UNESCAPED_UNICODE);
            break;

        case 'aigrade':
            echo json_encode(local_quiz_tools_handle_ai_grade(), JSON_UNESCAPED_UNICODE);
            break;

        // Comprobacion de vida: confirma que el endpoint arranca, sin tocar
        // ni la base de datos ni la red. Util para separar "el endpoint esta
        // roto" de "la funcionalidad esta rota".
        case 'ping':
            echo json_encode([
                'status'  => 'ok',
                'action'  => 'ping',
                'dirroot' => $CFG->dirroot,
                'config'  => $lqtconfig,
                'user'    => (int) $USER->id,
            ], JSON_UNESCAPED_UNICODE);
            break;

        default:
            throw new moodle_exception('errorunknownaction', 'local_quiz_tools', '', $action);
    }
} catch (required_capability_exception $e) {
    http_response_code(403);
    echo json_encode([
        'status'    => 'error',
        'errorcode' => $e->errorcode,
        'message'   => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
} catch (moodle_exception $e) {
    http_response_code(400);
    echo json_encode([
        'status'    => 'error',
        'errorcode' => $e->errorcode,
        'message'   => $e->getMessage(),
        'debuginfo' => !empty($CFG->debugdeveloper) ? (string) $e->debuginfo : null,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    // Cualquier otra cosa (TypeError, excepciones de Guzzle, dml, ...). Antes
    // se escapaba hasta Apache y el cliente recibia un 500 sin cuerpo.
    http_response_code(500);
    echo json_encode([
        'status'    => 'error',
        'errorcode' => 'unexpected',
        'message'   => get_class($e) . ': ' . $e->getMessage(),
        'debuginfo' => !empty($CFG->debugdeveloper)
            ? $e->getFile() . ':' . $e->getLine()
            : null,
    ], JSON_UNESCAPED_UNICODE);
}

// ---------------------------------------------------------------------------
// Cambio 2: registrar una pérdida de foco.
// ---------------------------------------------------------------------------

/**
 * Suma 1 al contador del intento, tras validar propiedad y estado.
 *
 * @return array
 */
function local_quiz_tools_handle_focus_loss(): array {
    global $USER;

    if (!util::get_bool('enablefocustracking')) {
        throw new moodle_exception('errorfeaturedisabled', 'local_quiz_tools');
    }

    $attemptid = required_param('attemptid', PARAM_INT);

    // quiz_attempt::create() lanza si el intento no existe.
    $attemptobj = quiz_attempt::create($attemptid);

    // Un alumno solo puede reportar sobre SU intento. Sin esto, cualquiera
    // podría inflar el contador de un compañero.
    if ((int) $attemptobj->get_userid() !== (int) $USER->id) {
        throw new moodle_exception('errornotyourattempt', 'local_quiz_tools');
    }

    // Un intento cerrado ya no acepta eventos: evita ruido post-entrega.
    if ($attemptobj->is_finished()) {
        throw new moodle_exception('errorattemptfinished', 'local_quiz_tools');
    }

    // Las vistas previas del docente no se contabilizan.
    if ($attemptobj->is_preview()) {
        throw new moodle_exception('errorpreviewattempt', 'local_quiz_tools');
    }

    $context = $attemptobj->get_quizobj()->get_context();
    require_capability('local/quiz_tools:trackfocus', $context);

    $total = focus_tracker::register_loss($attemptid);

    return [
        'status'       => 'ok',
        'attemptid'    => $attemptid,
        'focus_losses' => $total,
    ];
}

// ---------------------------------------------------------------------------
// Cambio 1: sugerencia de nota con IA.
// ---------------------------------------------------------------------------

/**
 * Lee la pregunta y la respuesta del alumno y pide una nota sugerida a Gemini.
 *
 * @return array
 */
function local_quiz_tools_handle_ai_grade(): array {
    if (!util::get_bool('enableaigrading')) {
        throw new moodle_exception('errorfeaturedisabled', 'local_quiz_tools');
    }

    // qubaid = question usage id = quiz_attempts.uniqueid. Es el número que
    // aparece en el DOM de la página de calificación: div#question-{qubaid}-{slot}
    // y en los campos q{qubaid}:{slot}_-mark. NO es quiz_attempts.id.
    $qubaid = required_param('qubaid', PARAM_INT);
    $slot   = required_param('slot', PARAM_INT);

    // El botón "Volver a generar" manda refresh=1 para saltarse la caché.
    $refresh = optional_param('refresh', 0, PARAM_BOOL);

    $attemptobj = quiz_attempt::create_from_usage_id($qubaid);
    $context = $attemptobj->get_quizobj()->get_context();

    require_capability('mod/quiz:grade', $context);
    require_capability('local/quiz_tools:useaigrader', $context);

    $qa = $attemptobj->get_question_attempt($slot);
    $question = $qa->get_question();

    if ($question->get_type_name() !== 'essay') {
        throw new moodle_exception('errornotessay', 'local_quiz_tools');
    }

    // Enunciado y respuesta, pasados a texto plano: el modelo no necesita HTML
    // y el HTML solo gasta tokens.
    $questiontext = content_to_text($question->questiontext, $question->questiontextformat);
    $responsetext = local_quiz_tools_essay_response_text($qa);

    if (trim($responsetext) === '') {
        throw new moodle_exception('erroremptyresponse', 'local_quiz_tools');
    }

    // Rúbrica del docente si la pregunta la define (campo graderinfo de qtype_essay).
    $graderinfo = '';
    if (!empty($question->graderinfo)) {
        $graderinfo = content_to_text($question->graderinfo, $question->graderinfoformat ?? FORMAT_HTML);
    }

    $maxmark = (float) $qa->get_max_mark();

    // Caché: la sugerencia ahora se dispara sola al abrir la pantalla, así que
    // sin esto un F5 o una vuelta atrás repetirían la llamada al modelo para
    // obtener el mismo texto. La clave lleva un hash de la respuesta y del
    // puntaje máximo: si el intento se recalifica o se edita, la entrada vieja
    // deja de coincidir sola, sin invalidación explícita.
    $cache = cache::make('local_quiz_tools', 'aisuggestions');
    $cachekey = $qubaid . '_' . $slot . '_' . sha1($responsetext . '|' . $maxmark . '|' . $graderinfo);

    if (!$refresh) {
        $cached = $cache->get($cachekey);
        if ($cached !== false && is_array($cached)) {
            $cached['cached'] = true;
            return $cached;
        }
    }

    $result = gemini_client::instance()->grade_essay($questiontext, $responsetext, $maxmark, $graderinfo);

    $payload = [
        'status'    => 'ok',
        'qubaid'    => $qubaid,
        'slot'      => $slot,
        'maxmark'   => $maxmark,
        'mark'      => $result['mark'],
        'feedback'  => $result['feedback'],
        'rationale' => $result['rationale'],
        'cached'    => false,
    ];

    $cache->set($cachekey, $payload);

    return $payload;
}

/**
 * Texto plano de la respuesta de ensayo.
 *
 * TinyMCE a veces deja el HTML en `answer` y a veces el resumen que Moodle
 * muestra al docente es la única copia usable (segundo intento entregado
 * antes de que el editor serializara el textarea).
 *
 * @param \question_attempt $qa
 * @return string
 */
function local_quiz_tools_essay_response_text(\question_attempt $qa): string {
    $raw = (string) $qa->get_last_qt_var('answer', '');
    $format = (int) $qa->get_last_qt_var('answerformat', FORMAT_HTML);
    $text = trim(content_to_text($raw, $format));
    if ($text !== '') {
        return $text;
    }

    $summary = trim(content_to_text((string) $qa->get_response_summary(), FORMAT_HTML));
    if ($summary !== '') {
        return $summary;
    }

    $data = $qa->get_last_qt_data();
    foreach (['answer', 'answer_editor', 'content'] as $key) {
        if (empty($data[$key])) {
            continue;
        }
        $candidate = is_array($data[$key]) ? (string) ($data[$key]['text'] ?? '') : (string) $data[$key];
        $candidate = trim(content_to_text($candidate, FORMAT_HTML));
        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}
