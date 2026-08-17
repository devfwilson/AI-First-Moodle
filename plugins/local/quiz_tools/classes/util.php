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
 * Acceso a la configuración del plugin con valores por defecto explícitos.
 *
 * POR QUE EXISTE ESTA CLASE:
 * los defaults declarados en settings.php sólo llegan a mdl_config_plugins
 * cuando corre admin_apply_default_settings() (instalación / upgrade CLI) o
 * cuando alguien guarda la página de ajustes. Si por lo que sea la fila no
 * está, get_config() devuelve false y la funcionalidad queda apagada EN
 * SILENCIO: exactamente el síntoma "instalé el plugin y no pasa nada".
 *
 * Aquí el default vive en el código, no en la base de datos.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class util {

    /** @var string Componente. */
    public const COMPONENT = 'local_quiz_tools';

    /** @var array Valores por defecto de cada ajuste del plugin. */
    public const DEFAULTS = [
        'enablefocustracking' => 1,
        'showfocusbadge'      => 1,
        'focusthreshold'      => 3,
        'enableaigrading'     => 1,
        'aiautosuggest'       => 1,
        'geminiapikey'        => '',
        'geminimodel'         => 'gemini-3.6-flash',
        'geminiendpoint'      => 'https://generativelanguage.googleapis.com/v1beta/interactions',
        // Cambio 3 - webhook de resultados.
        // La URL va vacía a propósito: sin URL la funcionalidad está apagada y
        // el observer ni siquiera encola tareas. Es el "opt-in" del admin.
        'webhookurl'          => '',
        'webhooktimeout'      => 10,
    ];

    /**
     * Valor crudo de un ajuste, con fallback al default del código.
     *
     * @param string $name
     * @return mixed
     */
    public static function get(string $name) {
        $value = get_config(self::COMPONENT, $name);
        if ($value === false || $value === null) {
            return self::DEFAULTS[$name] ?? null;
        }
        return $value;
    }

    /**
     * Ajuste booleano.
     *
     * @param string $name
     * @return bool
     */
    public static function get_bool(string $name): bool {
        return (bool) (int) self::get($name);
    }

    /**
     * Ajuste entero.
     *
     * @param string $name
     * @return int
     */
    public static function get_int(string $name): int {
        return (int) self::get($name);
    }

    /**
     * Ajuste de texto.
     *
     * @param string $name
     * @return string
     */
    public static function get_string_setting(string $name): string {
        return trim((string) self::get($name));
    }

    /**
     * Umbral a partir del cual un intento se marca visualmente.
     *
     * Se normaliza a >= 0 para que un valor corrupto no apague el resaltado.
     *
     * @return int
     */
    public static function focus_threshold(): int {
        return max(0, self::get_int('focusthreshold'));
    }

    /**
     * Escribe en la base los defaults que aún no existan.
     *
     * Se llama desde db/install.php y desde cli/diagnose.php --fix.
     *
     * @return string[] Nombres de los ajustes que se escribieron.
     */
    public static function apply_defaults(): array {
        $written = [];
        foreach (self::DEFAULTS as $name => $default) {
            if ($default === '') {
                // No sobreescribimos claves/URLs vacías: son decisión del admin.
                continue;
            }
            if (get_config(self::COMPONENT, $name) === false) {
                set_config($name, $default, self::COMPONENT);
                $written[] = $name;
            }
        }
        return $written;
    }
}
