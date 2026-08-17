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
 * Herramienta de línea de comandos del Cambio 4.
 *
 * Existe por dos motivos concretos:
 *
 *  1. DIAGNÓSTICO. Cuando una nota "no cuadra", hay que poder ver en 10
 *     segundos qué intento se penalizó, cuánto y sobre qué nota bruta, sin
 *     abrir pgAdmin ni escribir SQL a mano.
 *
 *  2. QA AUTOMATIZADO. La suite e2e necesita forzar el cierre de intentos
 *     vencidos sin esperar a que el cron de Moodle pase por ahí. --run-overdue
 *     ejecuta la tarea del core bajo demanda y deja el sistema en el mismo
 *     estado en el que lo dejaría el cron.
 *
 * Uso desde el host (una sola línea: en PowerShell la continuación es backtick,
 * no la barra invertida de bash):
 *   docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --status
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// OJO: __DIR__ resuelve los enlaces simbólicos. En este docker-compose el
// subplugin vive en /plugins/quiz/accessrule/gracepenalty y se enlaza a
// /bitnami/moodle/mod/quiz/accessrule/gracepenalty, así que __DIR__ acaba en
// /plugins/... y subir cinco niveles NO llega al dirroot: PHP busca /config.php
// y el script muere con "Failed to open stream".
// Por eso se prueban varias rutas candidatas, empezando por aquella con la que
// se invocó el script, que sí conserva el enlace. Mismo patrón que
// local/quiz_tools/cli/diagnose.php, por coherencia entre los dos plugins.
$gpcandidates = [];

$gpscript = $_SERVER['SCRIPT_FILENAME'] ?? '';
if ($gpscript !== '') {
    if ($gpscript[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $gpscript)) {
        $gpscript = getcwd() . DIRECTORY_SEPARATOR . $gpscript;
    }
    // cli -> gracepenalty -> accessrule -> quiz -> mod -> dirroot
    $gpcandidates[] = dirname($gpscript, 6) . '/config.php';
}

// Instalación normal, sin enlaces simbólicos.
$gpcandidates[] = dirname(__DIR__, 5) . '/config.php';

// Escotilla de emergencia y ruta por defecto de la imagen de Bitnami.
if (getenv('MOODLE_DIRROOT')) {
    $gpcandidates[] = rtrim((string) getenv('MOODLE_DIRROOT'), '/') . '/config.php';
}
$gpcandidates[] = '/bitnami/moodle/config.php';

$gpconfig = null;
foreach ($gpcandidates as $gpcandidate) {
    if (is_readable($gpcandidate)) {
        $gpconfig = $gpcandidate;
        break;
    }
}

if ($gpconfig === null) {
    fwrite(STDERR, 'No se encontro config.php. Rutas probadas:' . PHP_EOL
        . '  ' . implode(PHP_EOL . '  ', $gpcandidates) . PHP_EOL
        . 'Puedes forzarla con MOODLE_DIRROOT=/ruta/a/moodle' . PHP_EOL);
    exit(1);
}

require($gpconfig);
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

use quizaccess_gracepenalty\penalty_manager;
use quizaccess_gracepenalty\settings_manager;

[$options, $unrecognised] = cli_get_params([
    'help'          => false,
    'status'        => false,
    'quiz'          => 0,
    'attempt'       => 0,
    'reconcile'     => false,
    'run-overdue'   => false,
    'fix-defaults'  => false,
], [
    'h' => 'help',
    's' => 'status',
]);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognised)));
}

if ($options['help'] || (!$options['status'] && !$options['reconcile']
        && !$options['run-overdue'] && !$options['fix-defaults'] && !$options['attempt'])) {
    cli_writeln(<<<'TXT'
    Penalizacion por periodo de gracia (quizaccess_gracepenalty) - utilidades CLI.

    Opciones:
      -h, --help        Esta ayuda.
      -s, --status      Muestra la configuracion y las penalizaciones aplicadas.
          --quiz=ID     Limita --status y --reconcile a un cuestionario.
          --attempt=ID  Explica intento a intento por que se penalizo o no:
                        vencimiento nominal, retraso real y decision tomada.
                        Es la respuesta a "y por que no se aplico el descuento".
          --reconcile   Reaplica el descuento a los intentos ya terminados.
                        Idempotente: no penaliza dos veces la misma nota.
          --run-overdue Ejecuta ahora la tarea del core que cierra los intentos
                        vencidos (mod_quiz\task\update_overdue_attempts), en vez
                        de esperar al cron. Pensado para la suite e2e.
          --fix-defaults Escribe en la base los ajustes de sitio que falten.

    Ejemplos:
      php cli/gracepenalty.php --status
      php cli/gracepenalty.php --attempt=1
      php cli/gracepenalty.php --reconcile --quiz=3
      php cli/gracepenalty.php --run-overdue
    TXT);
    exit(0);
}

$quizid = (int) $options['quiz'];

if ($options['fix-defaults']) {
    $written = settings_manager::apply_defaults();
    cli_writeln($written
        ? 'Ajustes escritos: ' . implode(', ', $written)
        : 'Todos los ajustes de sitio ya estaban presentes.');
}

if ($options['attempt']) {
    $attemptid = (int) $options['attempt'];
    cli_heading("Diagnostico del intento {$attemptid}");

    $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
    if (!$attempt) {
        cli_error("No existe el intento {$attemptid}.");
    }

    $quizobj = \mod_quiz\quiz_settings::create((int) $attempt->quiz, (int) $attempt->userid);
    $quiz = $quizobj->get_quiz();
    $settings = settings_manager::get_quiz_settings((int) $attempt->quiz);
    $duedate = penalty_manager::get_due_date($attempt, $quiz);
    $tolerance = settings_manager::tolerance_seconds();

    $fmt = static fn($ts) => $ts ? userdate((int) $ts, '%d/%m/%Y %H:%M:%S') : '(sin definir)';

    cli_writeln(sprintf('  %-26s %s', 'estado', $attempt->state));
    cli_writeln(sprintf('  %-26s %s', 'preview', $attempt->preview ? 'SI (nunca se penaliza)' : 'no'));
    cli_writeln(sprintf('  %-26s %s', 'inicio', $fmt($attempt->timestart)));
    cli_writeln(sprintf('  %-26s %s', 'entrega (timefinish)', $fmt($attempt->timefinish)));
    cli_writeln(sprintf('  %-26s %s', 'limite de tiempo', $quiz->timelimit ? format_time((int) $quiz->timelimit) : '(ninguno)'));
    cli_writeln(sprintf('  %-26s %s', 'cierre del cuestionario', $fmt($quiz->timeclose)));
    cli_writeln(sprintf('  %-26s %s', 'overduehandling', $quiz->overduehandling));
    cli_writeln('');
    cli_writeln(sprintf('  %-26s %s', 'regla activada', $settings->enabled ? 'si' : 'NO'));
    cli_writeln(sprintf('  %-26s %s', 'prorroga del plugin', format_time((int) $settings->graceperiod)));
    cli_writeln(sprintf('  %-26s %s%% (%s)', 'penalizacion', $settings->penaltypercent, $settings->penaltymode));
    cli_writeln('');
    cli_writeln(sprintf('  %-26s %s', 'VENCIMIENTO NOMINAL', $duedate === null ? '(el examen no tiene plazo)' : $fmt($duedate)));

    if ($duedate !== null && $attempt->timefinish) {
        $late = (int) $attempt->timefinish - $duedate;
        cli_writeln(sprintf('  %-26s %+d s', 'retraso real', $late));
        cli_writeln(sprintf('  %-26s %d s', 'margen de cortesia', $tolerance));
        cli_writeln(sprintf('  %-26s %s', 'fin de la prorroga', $fmt($duedate + (int) $settings->graceperiod)));

        // El veredicto, en una linea, sin que nadie tenga que interpretar nada.
        if (!$settings->enabled) {
            cli_writeln('  => NO se penaliza: la regla esta desactivada en este cuestionario.');
        } else if ($attempt->preview) {
            cli_writeln('  => NO se penaliza: es una previsualizacion.');
        } else if ($attempt->state !== 'finished') {
            cli_writeln('  => todavia no: el intento no esta finalizado.');
        } else if ($late <= $tolerance) {
            cli_writeln('  => NO se penaliza: entrego DENTRO del limite de tiempo (o dentro del margen).');
        } else {
            $percent = penalty_manager::compute_penalty(
                (float) $settings->penaltypercent,
                (string) $settings->penaltymode,
                $late,
                (float) $settings->maxpenalty
            );
            cli_writeln(sprintf('  => SI se penaliza: %s%% de descuento.', $percent));
        }
    }

    $log = $DB->get_record(penalty_manager::TABLE, ['attemptid' => $attemptid]);
    cli_writeln('');
    if (!$log) {
        cli_writeln('  Bitacora: sin fila.');
    } else {
        cli_writeln(sprintf(
            '  Bitacora: retraso=%ds  -%s%%  bruta=%s  penalizada=%s  aplicada=%s',
            $log->secondslate,
            $log->penaltypercent,
            $log->rawsumgrades ?? 'null',
            $log->penalizedsumgrades ?? 'null',
            $log->timeapplied ? $fmt($log->timeapplied) : 'nunca'
        ));
    }
    cli_writeln(sprintf('  sumgrades actual en quiz_attempts: %s', $attempt->sumgrades ?? 'null'));
}

if ($options['run-overdue']) {
    cli_heading('Cerrando intentos vencidos');
    // graceperiodmin es el colchon que el core exige antes de tocar un intento;
    // se respeta para no comportarnos distinto que el cron real.
    $timenow = time();
    $processto = $timenow - (int) get_config('quiz', 'graceperiodmin');
    $task = new \mod_quiz\task\update_overdue_attempts();
    [$count, $quizcount] = $task->update_all_overdue_attempts($timenow, $processto);
    cli_writeln("Intentos considerados: {$count} en {$quizcount} cuestionarios.");
}

if ($options['reconcile']) {
    cli_heading('Reaplicando penalizaciones');

    $where = 'enabled = 1';
    $params = [];
    if ($quizid) {
        $where .= ' AND quizid = :quizid';
        $params['quizid'] = $quizid;
    }

    $quizzes = $DB->get_records_select(settings_manager::TABLE, $where, $params);
    if (!$quizzes) {
        cli_writeln('Ningun cuestionario tiene la regla activada.');
    }

    foreach ($quizzes as $row) {
        $reviewed = penalty_manager::reconcile_quiz((int) $row->quizid);
        cli_writeln("  quiz {$row->quizid}: {$reviewed} intentos revisados.");
    }
}

if ($options['status']) {
    cli_heading('Ajustes de sitio');
    foreach (array_keys(settings_manager::DEFAULTS) as $name) {
        $stored = get_config(settings_manager::COMPONENT, $name);
        $effective = settings_manager::get_site_config($name);
        $note = $stored === false ? '  (no esta en la base, se usa el default del codigo)' : '';
        cli_writeln(sprintf('  %-22s %s%s', $name, var_export($effective, true), $note));
    }

    cli_heading('Cuestionarios con la regla activada');
    $where = 'enabled = 1';
    $params = [];
    if ($quizid) {
        $where .= ' AND quizid = :quizid';
        $params['quizid'] = $quizid;
    }

    $sql = "SELECT gp.*, q.name, q.overduehandling, q.graceperiod, q.timelimit
              FROM {" . settings_manager::TABLE . "} gp
              JOIN {quiz} q ON q.id = gp.quizid
             WHERE $where
          ORDER BY gp.quizid";
    $rows = $DB->get_records_sql($sql, $params);

    if (!$rows) {
        cli_writeln('  (ninguno)');
    }

    foreach ($rows as $row) {
        cli_writeln(sprintf(
            '  quiz %-4d %-30s  %s%% %-12s  tiempo=%s  gracia=%s  overdue=%s%s',
            $row->quizid,
            core_text::substr($row->name, 0, 30),
            $row->penaltypercent,
            $row->penaltymode,
            $row->timelimit ? format_time((int) $row->timelimit) : 'sin limite',
            $row->graceperiod ? format_time((int) $row->graceperiod) : '0',
            $row->overduehandling,
            // El aviso que mas veces salva una demo: la regla activada sobre un
            // examen que no tiene periodo de gracia nunca se dispara.
            $row->overduehandling === 'graceperiod' ? '' : '   <-- NUNCA SE APLICARA'
        ));
    }

    cli_heading('Penalizaciones aplicadas');
    $where = 'p.timeapplied > 0';
    $params = [];
    if ($quizid) {
        $where .= ' AND p.quizid = :quizid';
        $params['quizid'] = $quizid;
    }

    $sql = "SELECT p.*, u.username
              FROM {" . penalty_manager::TABLE . "} p
              JOIN {user} u ON u.id = p.userid
             WHERE $where
          ORDER BY p.timeapplied DESC";
    $rows = $DB->get_records_sql($sql, $params, 0, 50);

    if (!$rows) {
        cli_writeln('  (ninguna todavia)');
    }

    foreach ($rows as $row) {
        cli_writeln(sprintf(
            '  intento %-5d quiz %-4d %-16s  tarde=%-10s  -%s%%  %s -> %s   (%s)',
            $row->attemptid,
            $row->quizid,
            core_text::substr($row->username, 0, 16),
            format_time((int) $row->secondslate),
            $row->penaltypercent,
            $row->rawsumgrades,
            $row->penalizedsumgrades,
            userdate((int) $row->timeapplied, get_string('strftimedatetimeshort'))
        ));
    }
}

exit(0);
