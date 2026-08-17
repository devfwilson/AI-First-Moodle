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

use stdClass;

/**
 * Lectura y escritura de la configuración del plugin.
 *
 * Hay DOS niveles de configuración y esta clase es la única que sabe
 * combinarlos:
 *
 *   1. Nivel sitio (admin)  -> tabla mdl_config_plugins, se edita en
 *      Administración del sitio > Extensiones > Módulos de actividad >
 *      Cuestionario > Penalización por período de gracia.
 *      Define los valores POR DEFECTO que verá el profesor al crear un examen.
 *
 *   2. Nivel cuestionario (profesor) -> tabla mdl_quizaccess_gracepenalty,
 *      una fila por examen, escrita desde el formulario de ajustes del quiz.
 *
 * POR QUÉ LOS DEFAULTS VIVEN EN EL CÓDIGO Y NO SOLO EN settings.php:
 * los defaults declarados en settings.php únicamente llegan a la base cuando
 * corre admin_apply_default_settings() o cuando alguien guarda la página de
 * ajustes. Si la fila no está, get_config() devuelve false; si tomáramos eso
 * como valor, la penalización se volvería 0% en silencio. Aquí el default es
 * del código y la base solo puede sobreescribirlo con un valor válido.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class settings_manager {

    /** @var string Componente, para get_config()/set_config(). */
    public const COMPONENT = 'quizaccess_gracepenalty';

    /** @var string Tabla de ajustes por cuestionario. */
    public const TABLE = 'quizaccess_gracepenalty';

    /** @var string Descuento único, sin importar cuánto se tardó. */
    public const MODE_FIXED = 'fixed';

    /** @var string Descuento por cada minuto empezado de retraso, con tope. */
    public const MODE_PROGRESSIVE = 'progressive';

    /** @var array Defaults de sitio. Las claves son las de mdl_config_plugins. */
    public const DEFAULTS = [
        // Apagado por defecto: un plugin que cambia notas nunca debe activarse solo.
        'defaultenabled'    => 0,
        // 5 minutos de prórroga. Es el valor del enunciado de la prueba.
        'defaultgraceperiod' => 300,
        'defaultpenalty'    => 10.0,
        'defaultmode'       => self::MODE_FIXED,
        'defaultmaxpenalty' => 100.0,
        // Margen de cortesía, en segundos. Una entrega que llega dentro de este
        // margen tras el vencimiento se considera puntual. Existe porque entre
        // que el temporizador dispara el envío y que PHP escribe timefinish hay
        // latencia real: sin margen penalizaríamos por 1-2 segundos de red.
        'tolerance'         => 5,
        // Mostrar el desglose (nota bruta, descuento, nota final) al alumno.
        'shownoticetostudent' => 1,
    ];

    /**
     * Valor de un ajuste de sitio, con fallback al default del código.
     *
     * @param string $name
     * @return mixed
     */
    public static function get_site_config(string $name) {
        $value = get_config(self::COMPONENT, $name);
        if ($value === false || $value === null || $value === '') {
            return self::DEFAULTS[$name] ?? null;
        }
        return $value;
    }

    /**
     * Margen de cortesía en segundos, normalizado a >= 0.
     *
     * @return int
     */
    public static function tolerance_seconds(): int {
        return max(0, (int) self::get_site_config('tolerance'));
    }

    /**
     * ¿Se le enseña el desglose al alumno en la página de revisión?
     *
     * @return bool
     */
    public static function show_notice_to_student(): bool {
        return (bool) (int) self::get_site_config('shownoticetostudent');
    }

    /**
     * Modos disponibles, para los <select> del formulario.
     *
     * @return array modo => cadena traducida
     */
    public static function get_modes(): array {
        return [
            self::MODE_FIXED       => get_string('modefixed', 'quizaccess_gracepenalty'),
            self::MODE_PROGRESSIVE => get_string('modeprogressive', 'quizaccess_gracepenalty'),
        ];
    }

    /**
     * Ajustes efectivos de un cuestionario.
     *
     * Devuelve SIEMPRE un objeto completo: si el quiz no tiene fila, se
     * devuelven los defaults de sitio con enabled = 0. Así ningún consumidor
     * tiene que comprobar null.
     *
     * @param int $quizid
     * @return stdClass con enabled, graceperiod, penaltypercent, penaltymode, maxpenalty
     */
    public static function get_quiz_settings(int $quizid): stdClass {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['quizid' => $quizid]);
        if (!$record) {
            return self::defaults_object();
        }

        return self::normalise($record);
    }

    /**
     * Los ajustes tal y como los deja access_manager en el objeto $quiz.
     *
     * access_manager::load_quiz_and_settings() hace UN solo SELECT con los
     * campos que declara get_settings_sql(), aliasados con el prefijo del
     * plugin. Leerlos de ahí evita una consulta extra por cada intento.
     * Si el LEFT JOIN no encontró fila, los alias vienen a null y caemos a los
     * defaults.
     *
     * @param stdClass $quiz objeto quiz cargado por el access manager
     * @return stdClass mismo formato que get_quiz_settings()
     */
    public static function from_quiz_object(stdClass $quiz): stdClass {
        if (!property_exists($quiz, 'gracepenalty_enabled') || $quiz->gracepenalty_enabled === null) {
            return self::defaults_object();
        }

        $record = (object) [
            'enabled'        => $quiz->gracepenalty_enabled,
            'graceperiod'    => $quiz->gracepenalty_graceperiod,
            'penaltypercent' => $quiz->gracepenalty_penaltypercent,
            'penaltymode'    => $quiz->gracepenalty_penaltymode,
            'maxpenalty'     => $quiz->gracepenalty_maxpenalty,
        ];

        return self::normalise($record);
    }

    /**
     * Guarda los ajustes enviados desde el formulario del cuestionario.
     *
     * Se llama desde quizaccess_gracepenalty::save_settings(), que a su vez
     * invoca el core desde quiz_after_add_or_update().
     *
     * @param stdClass $quiz datos del formulario, incluye $quiz->id
     */
    public static function save_from_form(stdClass $quiz): void {
        global $DB, $USER;

        // Los nombres de los campos del formulario coinciden a propósito con
        // los alias que devuelve quizaccess_gracepenalty::get_settings_sql():
        // mod_quiz_mod_form::data_preprocessing() vuelca en el formulario lo que
        // devuelve access_manager::load_settings(), que usa esos alias. Si los
        // nombres no coincidieran, el formulario se abriría siempre con los
        // valores por defecto y el profesor perdería su configuración cada vez
        // que guardase el examen.
        $enabled = !empty($quiz->gracepenalty_enabled);
        $existing = $DB->get_record(self::TABLE, ['quizid' => $quiz->id]);

        // Desactivar no borra la fila: conserva el porcentaje que el profesor
        // había configurado, para que volver a activarla no pierda el valor.
        $record = (object) [
            'quizid'         => $quiz->id,
            'enabled'        => $enabled ? 1 : 0,
            'graceperiod'    => max(0, (int) ($quiz->gracepenalty_graceperiod
                ?? self::DEFAULTS['defaultgraceperiod'])),
            'graceperiod'    => max(0, (int) ($quiz->gracepenalty_graceperiod
                ?? self::DEFAULTS['defaultgraceperiod'])),
            'penaltypercent' => self::clamp_percent(
                $quiz->gracepenalty_penaltypercent ?? self::DEFAULTS['defaultpenalty']
            ),
            'penaltymode'    => self::clamp_mode(
                $quiz->gracepenalty_penaltymode ?? self::DEFAULTS['defaultmode']
            ),
            'maxpenalty'     => self::clamp_percent(
                $quiz->gracepenalty_maxpenalty ?? self::DEFAULTS['defaultmaxpenalty']
            ),
            'usermodified'   => $USER->id ?? 0,
            'timemodified'   => time(),
        ];

        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
        } else {
            $record->timecreated = time();
            $DB->insert_record(self::TABLE, $record);
        }
    }

    /**
     * Borra los ajustes de un cuestionario que se elimina.
     *
     * La bitácora por intento (quizaccess_gracepenalty_att) la limpia el
     * observer de attempt_deleted y, para el borrado masivo del cuestionario,
     * este mismo método: Moodle NO crea foreign keys reales en la base
     * (sql_generator::$foreign_keys = false), así que no hay ON DELETE CASCADE
     * que nos salve.
     *
     * @param stdClass $quiz
     */
    public static function delete_for_quiz(stdClass $quiz): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['quizid' => $quiz->id]);
        $DB->delete_records(penalty_manager::TABLE, ['quizid' => $quiz->id]);
    }

    /**
     * Objeto de ajustes con los defaults de sitio y la regla apagada.
     *
     * @return stdClass
     */
    private static function defaults_object(): stdClass {
        return (object) [
            'enabled'        => 0,
            'graceperiod'    => max(0, (int) self::get_site_config('defaultgraceperiod')),
            'penaltypercent' => self::clamp_percent(self::get_site_config('defaultpenalty')),
            'penaltymode'    => self::clamp_mode(self::get_site_config('defaultmode')),
            'maxpenalty'     => self::clamp_percent(self::get_site_config('defaultmaxpenalty')),
        ];
    }

    /**
     * Normaliza y acota un registro venga de donde venga.
     *
     * @param stdClass $record
     * @return stdClass
     */
    private static function normalise(stdClass $record): stdClass {
        return (object) [
            'enabled'        => (int) $record->enabled ? 1 : 0,
            'graceperiod'    => max(0, (int) $record->graceperiod),
            'penaltypercent' => self::clamp_percent($record->penaltypercent),
            'penaltymode'    => self::clamp_mode($record->penaltymode),
            'maxpenalty'     => self::clamp_percent($record->maxpenalty),
        ];
    }

    /**
     * Acota un porcentaje al rango [0, 100].
     *
     * @param mixed $value
     * @return float
     */
    public static function clamp_percent($value): float {
        return min(100.0, max(0.0, (float) $value));
    }

    /**
     * Devuelve un modo válido, cayendo a 'fixed' ante cualquier basura.
     *
     * @param mixed $value
     * @return string
     */
    public static function clamp_mode($value): string {
        $value = (string) $value;
        return $value === self::MODE_PROGRESSIVE ? self::MODE_PROGRESSIVE : self::MODE_FIXED;
    }

    /**
     * Escribe en la base los defaults de sitio que aún no existan.
     *
     * Se llama desde db/install.php y desde cli/gracepenalty.php --fix-defaults.
     *
     * @return string[] nombres de los ajustes escritos
     */
    public static function apply_defaults(): array {
        $written = [];
        foreach (self::DEFAULTS as $name => $default) {
            if (get_config(self::COMPONENT, $name) === false) {
                set_config($name, $default, self::COMPONENT);
                $written[] = $name;
            }
        }
        return $written;
    }
}
