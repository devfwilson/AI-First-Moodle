<?php
// This file is part of the Moodle QA technical test (Phase 5 E2E).
//
// Teardown CLI. Se ejecuta APARTE de la suite (npm run teardown), cuando la
// supervisión humana ya terminó de mirar el entorno.
//
// SALIDA: el JSON del resumen va a STDOUT (lo consume run-teardown.ts); la
// bitácora paso a paso va a STDERR y se ve en vivo en la terminal.
//
// Uso (dentro del contenedor de Moodle):
//   php /e2e-php/teardown.php [--legacy]

define('CLI_SCRIPT', true);

$candidates = [
    getenv('MOODLE_DIRROOT') ? rtrim((string) getenv('MOODLE_DIRROOT'), '/') . '/config.php' : null,
    '/bitnami/moodle/config.php',
];
$config = null;
foreach ($candidates as $candidate) {
    if ($candidate && is_readable($candidate)) {
        $config = $candidate;
        break;
    }
}
if ($config === null) {
    fwrite(STDERR, "No se encontró config.php\n");
    exit(1);
}

require($config);
require_once($CFG->libdir . '/clilib.php');
require_once(__DIR__ . '/teardown_lib.php');

// Contenedor sin MTA: delete_user dispara notificaciones.
$CFG->noemailever = true;

list($options, $unrecognized) = cli_get_params(
    [
        'help'   => false,
        'legacy' => false,
        'quiet'  => false,
    ],
    ['h' => 'help', 'q' => 'quiet']
);

if (!empty($options['help'])) {
    echo "Borra el curso, los usuarios, los exámenes y las filas de BD del entorno E2E.\n";
    echo "Solo toca lo que lleva la marca " . E2E_MARKER . ": nada creado a mano.\n\n";
    echo "Uso:\n";
    echo "  php teardown.php            limpieza normal (segura), con bitácora\n";
    echo "  php teardown.php --quiet    igual, pero sin bitácora\n";
    echo "  php teardown.php --legacy   además, barre por patrón los restos de\n";
    echo "                              corridas antiguas (cursos E2E_*, usuarios e2e_*).\n";
    echo "                              OJO: un patrón no distingue lo propio de lo ajeno.\n";
    exit(0);
}

$verbose = empty($options['quiet']);

if ($verbose) {
    fwrite(STDERR, PHP_EOL . str_repeat('═', 72) . PHP_EOL);
    fwrite(STDERR, '  DESMONTANDO EL ENTORNO E2E' . PHP_EOL);
    fwrite(STDERR, str_repeat('═', 72) . PHP_EOL);
}

$admin = get_admin();
\core\session\manager::set_user($admin);

$started = microtime(true);
$summary = e2e_teardown_all(!empty($options['legacy']), $verbose);

if ($verbose) {
    fwrite(STDERR, PHP_EOL . sprintf('  Hecho en %.1f s. La instancia queda como antes de sembrar.', microtime(true) - $started) . PHP_EOL);
    fwrite(STDERR, str_repeat('═', 72) . PHP_EOL . PHP_EOL);
}

echo json_encode(['ok' => true, 'summary' => $summary], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(0);
