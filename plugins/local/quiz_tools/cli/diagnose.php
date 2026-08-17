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
 * Diagnóstico de local_quiz_tools desde la línea de comandos.
 *
 * Verifica, sin navegador, todo lo que tiene que estar en su sitio para que
 * los Cambios 1 y 2 funcionen: ajustes, tabla, capacidades, registro del hook,
 * módulos AMD compilados y (con --ai) una llamada real al proveedor de IA.
 *
 * Uso:
 *   php local/quiz_tools/cli/diagnose.php
 *   php local/quiz_tools/cli/diagnose.php --fix
 *   php local/quiz_tools/cli/diagnose.php --ai
 *   php local/quiz_tools/cli/diagnose.php --attempt=1
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// OJO: __DIR__ resuelve los enlaces simbólicos. En este docker-compose el
// plugin vive en /plugins/local/quiz_tools y se enlaza a
// /bitnami/moodle/local/quiz_tools, así que __DIR__ acaba en /plugins/... y
// subir tres niveles NO llega al dirroot de Moodle. Por eso se busca config.php
// en varias rutas candidatas, empezando por la ruta con la que se invocó el
// script (que sí conserva el enlace).
$lqtcandidates = [];

$lqtscript = $_SERVER['SCRIPT_FILENAME'] ?? '';
if ($lqtscript !== '') {
    if ($lqtscript[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $lqtscript)) {
        $lqtscript = getcwd() . DIRECTORY_SEPARATOR . $lqtscript;
    }
    $lqtcandidates[] = dirname($lqtscript, 4) . '/config.php';
}

// Instalación normal, sin enlaces simbólicos.
$lqtcandidates[] = dirname(__DIR__, 3) . '/config.php';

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
    fwrite(STDERR, 'No se encontro config.php. Rutas probadas:' . PHP_EOL
        . '  ' . implode(PHP_EOL . '  ', $lqtcandidates) . PHP_EOL
        . 'Puedes forzarla con MOODLE_DIRROOT=/ruta/a/moodle' . PHP_EOL);
    exit(1);
}

require($lqtconfig);
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/ddllib.php');

use local_quiz_tools\ai\gemini_client;
use local_quiz_tools\focus_tracker;
use local_quiz_tools\util;

[$options, $unrecognised] = cli_get_params(
    [
        'help'    => false,
        'fix'     => false,
        'ai'      => false,
        'attempt' => 0,
    ],
    ['h' => 'help']
);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognised)));
}

if ($options['help']) {
    echo "Diagnostico de local_quiz_tools

Opciones:
  --fix              Escribe los ajustes por defecto que falten.
  --ai               Hace una llamada real al proveedor de IA con un ensayo de prueba.
  --attempt=<id>     Muestra el conteo de perdidas de foco de un intento.
  -h, --help         Esta ayuda.
";
    exit(0);
}

$problems = 0;

/**
 * Imprime una linea de resultado.
 *
 * @param bool $ok
 * @param string $label
 * @param string $detail
 */
function lqt_line(bool $ok, string $label, string $detail = ''): void {
    global $problems;
    if (!$ok) {
        $problems++;
    }
    $mark = $ok ? '[ OK ]' : '[FALLA]';
    echo str_pad($mark, 8) . $label . ($detail !== '' ? ' -> ' . $detail : '') . PHP_EOL;
}

/**
 * Cabecera de seccion.
 *
 * @param string $title
 */
function lqt_section(string $title): void {
    echo PHP_EOL . '== ' . $title . ' ' . str_repeat('=', max(0, 60 - strlen($title))) . PHP_EOL;
}

echo 'Diagnostico local_quiz_tools  |  ' . userdate(time()) . PHP_EOL;
echo 'wwwroot: ' . $CFG->wwwroot . PHP_EOL;

// ---------------------------------------------------------------------------
lqt_section('Instalacion');

$installed = get_config('local_quiz_tools', 'version');
lqt_line(
    (bool) $installed,
    'Plugin instalado en la base de datos',
    $installed ? 'version ' . $installed : 'ejecuta admin/cli/upgrade.php'
);

$dirroot = $CFG->dirroot . '/local/quiz_tools';
lqt_line(is_dir($dirroot), 'Codigo presente en ' . $dirroot,
    is_link($dirroot) ? 'enlace simbolico a ' . readlink($dirroot) : 'directorio');

foreach (['ai_grader', 'focus_tracker', 'focus_report'] as $module) {
    $path = $dirroot . '/amd/build/' . $module . '.min.js';
    $exists = file_exists($path) && is_readable($path);
    $named = $exists && str_contains((string) file_get_contents($path), 'local_quiz_tools/' . $module);
    lqt_line(
        $exists && $named,
        'Modulo AMD compilado: ' . $module,
        !$exists ? 'falta amd/build/' . $module . '.min.js'
            : ($named ? display_size(filesize($path)) : 'el define() no lleva el nombre del modulo')
    );
}

// ---------------------------------------------------------------------------
lqt_section('Ajustes');

if ($options['fix']) {
    $written = util::apply_defaults();
    echo '        (--fix) ajustes escritos: ' . ($written ? implode(', ', $written) : 'ninguno, ya estaban') . PHP_EOL;
}

foreach (['enablefocustracking', 'showfocusbadge', 'focusthreshold', 'enableaigrading'] as $name) {
    $stored = get_config('local_quiz_tools', $name);
    $effective = util::get($name);
    lqt_line(
        (bool) (int) $effective,
        'Ajuste ' . $name,
        'valor efectivo=' . var_export($effective, true)
            . ($stored === false ? ' (NO esta en la base: se usa el default del codigo)' : '')
    );
}

$apikey = util::get_string_setting('geminiapikey');
lqt_line($apikey !== '', 'API key de Gemini configurada',
    $apikey !== '' ? 'longitud ' . strlen($apikey) . ', termina en ...' . substr($apikey, -4) : 'vacia');

echo '        Modelo:   ' . util::get_string_setting('geminimodel') . PHP_EOL;
echo '        Endpoint: ' . util::get_string_setting('geminiendpoint') . PHP_EOL;

// ---------------------------------------------------------------------------
lqt_section('Base de datos (Cambio 2)');

$dbman = $DB->get_manager();
$tableexists = $dbman->table_exists(new xmldb_table(focus_tracker::TABLE));
lqt_line($tableexists, 'Tabla mdl_' . focus_tracker::TABLE . ' existe');

if ($tableexists) {
    $rows = $DB->count_records(focus_tracker::TABLE);
    echo '        Filas registradas: ' . $rows . PHP_EOL;

    if ($rows) {
        $sql = "SELECT f.id, f.attemptid, f.focus_losses, f.timecreated, qa.quiz, qa.userid, qa.state
                  FROM {" . focus_tracker::TABLE . "} f
                  JOIN {quiz_attempts} qa ON qa.id = f.attemptid
              ORDER BY f.id DESC";
        foreach ($DB->get_records_sql($sql, [], 0, 10) as $row) {
            echo sprintf(
                "        intento=%-5d usuario=%-5d quiz=%-5d perdidas=%-4d estado=%s%s" . PHP_EOL,
                $row->attemptid,
                $row->userid,
                $row->quiz,
                $row->focus_losses,
                $row->state,
                $row->focus_losses > util::focus_threshold() ? '  <-- SUPERA EL UMBRAL' : ''
            );
        }
    } else {
        echo '        (vacia: todavia no se ha registrado ningun cambio de pestana)' . PHP_EOL;
    }
}

if ($options['attempt']) {
    $attemptid = (int) $options['attempt'];
    echo '        Intento ' . $attemptid . ': ' . focus_tracker::get_count($attemptid) . ' perdidas de foco' . PHP_EOL;
}

// ---------------------------------------------------------------------------
lqt_section('Capacidades');

$caps = [
    'local/quiz_tools:trackfocus'  => 'student',
    'local/quiz_tools:viewfocus'   => 'editingteacher',
    'local/quiz_tools:useaigrader' => 'editingteacher',
];

foreach ($caps as $cap => $archetype) {
    $defined = $DB->record_exists('capabilities', ['name' => $cap]);
    $roles = $defined ? get_roles_with_capability($cap, CAP_ALLOW) : [];
    $names = [];
    foreach ($roles as $role) {
        $names[] = $role->shortname;
    }
    lqt_line(
        $defined && !empty($names),
        'Capacidad ' . $cap,
        $defined ? 'roles con permiso: ' . (implode(', ', $names) ?: 'NINGUNO') : 'no esta en mdl_capabilities'
    );
    if ($defined && !in_array($archetype, $names, true)) {
        echo '        AVISO: se esperaba que el rol "' . $archetype . '" la tuviera.' . PHP_EOL;
    }
}

// ---------------------------------------------------------------------------
lqt_section('Registro del hook de salida');

$hookclass = \core\hook\output\before_footer_html_generation::class;
$callbacks = \core\hook\manager::get_instance()->get_callbacks_for_hook($hookclass);

// Cada definicion es un array con las claves 'callback', 'component' y 'priority'.
$ours = [];
foreach ($callbacks as $callback) {
    $name = '';
    if (is_array($callback)) {
        $name = (string) ($callback['callback'] ?? '');
        $component = (string) ($callback['component'] ?? '');
    } else {
        $name = (string) $callback;
        $component = '';
    }
    if (str_contains($name, 'local_quiz_tools') || $component === 'local_quiz_tools') {
        $ours[] = $name !== '' ? $name : $component;
    }
}

lqt_line(
    !empty($ours),
    'Callback de local_quiz_tools suscrito a before_footer_html_generation',
    !empty($ours) ? implode(', ', $ours)
        : 'purga caches: php admin/cli/purge_caches.php'
);

lqt_line(
    is_callable(['\local_quiz_tools\hook_callbacks', 'inject_page_javascript']),
    'Clase hook_callbacks cargable por el autoloader'
);

// ---------------------------------------------------------------------------
if ($options['ai']) {
    lqt_section('Llamada real al proveedor de IA (Cambio 1)');

    try {
        $client = gemini_client::instance();

        echo '        URLs que se van a probar, en orden:' . PHP_EOL;
        foreach ($client->get_attempt_urls() as $attempt) {
            echo '          - [' . $attempt[1] . '] ' . $attempt[0] . PHP_EOL;
        }

        $result = $client->grade_essay(
            'Que es Docker y para que sirve en un flujo de desarrollo?',
            'Docker es una plataforma de contenedores que empaqueta una aplicacion junto con sus '
                . 'dependencias, de modo que corre igual en cualquier maquina. En desarrollo sirve '
                . 'para levantar entornos reproducibles sin instalar servicios en el equipo.',
            10.0
        );

        foreach ($client->get_trace() as $line) {
            echo '        ' . $line . PHP_EOL;
        }

        lqt_line(true, 'El proveedor devolvio una sugerencia');
        echo '        Nota sugerida: ' . $result['mark'] . ' / 10' . PHP_EOL;
        echo '        Feedback:      ' . $result['feedback'] . PHP_EOL;
        echo '        Justificacion: ' . $result['rationale'] . PHP_EOL;
    } catch (moodle_exception $e) {
        lqt_line(false, 'Llamada a la IA', $e->getMessage());
        if (!empty($e->debuginfo)) {
            echo '        Detalle: ' . $e->debuginfo . PHP_EOL;
        }
    }
} else {
    lqt_section('Llamada real al proveedor de IA (Cambio 1)');
    echo '        Omitida. Vuelve a ejecutar con --ai para probarla de verdad.' . PHP_EOL;
}

// ---------------------------------------------------------------------------
echo PHP_EOL;
if ($problems === 0) {
    echo 'RESULTADO: todo en orden.' . PHP_EOL;
    exit(0);
}

echo 'RESULTADO: ' . $problems . ' comprobacion(es) con problemas (ver arriba).' . PHP_EOL;
exit(1);
