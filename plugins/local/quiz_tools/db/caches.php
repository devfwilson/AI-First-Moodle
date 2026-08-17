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
 * Cachés internas del plugin.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$definitions = [

    // Sugerencias de calificación ya generadas.
    //
    // POR QUE: la sugerencia se genera sola al abrir la pantalla, así que sin
    // caché cada F5, cada vuelta atrás del navegador y cada paginación del
    // informe de calificación repetiría la llamada al proveedor de IA: segundos
    // de espera y cuota quemada para obtener exactamente el mismo texto.
    //
    // La clave incluye un hash de la respuesta del alumno y del puntaje máximo,
    // así que si la respuesta cambia (regrade, edición del intento) la entrada
    // vieja deja de usarse sola, sin invalidación explícita. El botón "Volver a
    // generar" manda refresh=1 y se la salta.
    'aisuggestions' => [
        'mode'                    => cache_store::MODE_APPLICATION,
        'simplekeys'              => true,
        'simpledata'              => false,
        'staticacceleration'      => true,
        'staticaccelerationsize'  => 10,
        // Una semana: la corrección de un examen no se alarga más que eso.
        'ttl'                     => 604800,
    ],
];
