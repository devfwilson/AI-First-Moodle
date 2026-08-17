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

namespace local_quiz_tools\event;

use core\task\manager;
use local_quiz_tools\focus_tracker;
use local_quiz_tools\task\send_webhook_task;
use local_quiz_tools\webhook;
use mod_quiz\event\attempt_deleted;
use mod_quiz\event\attempt_submitted;

/**
 * Observadores de eventos de mod_quiz.
 *
 * NOTA DE UBICACIÓN: el enunciado pedía classes/observer.php. El plugin ya
 * tenía un observer registrado en classes/event/observer.php desde la Fase 2
 * (namespace local_quiz_tools\event) y db/events.php ya apunta ahí. Crear un
 * segundo archivo dejaría dos clases observadoras compitiendo por el mismo
 * plugin; se amplía la existente, que es además lo que anticipaba su propio
 * docblock.
 *
 * @package    local_quiz_tools
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {

    /**
     * Limpia el conteo de foco cuando se borra un intento.
     *
     * mod_quiz dispara este evento tanto al borrar intentos a mano como al
     * purgar vistas previas (quiz_delete_previews()).
     *
     * @param attempt_deleted $event
     */
    public static function attempt_deleted(attempt_deleted $event): void {
        $attemptid = (int) $event->objectid;

        focus_tracker::delete_for_attempt($attemptid);

        // Misma razón para la bitácora del webhook: sin ON DELETE CASCADE real,
        // las filas quedarían huérfanas y fuera del alcance del provider de
        // privacidad, que llega a ellas por JOIN contra quiz_attempts.
        webhook::delete_for_attempt($attemptid);
    }

    /**
     * Cambio 3: encola el envío del resultado a un sistema externo.
     *
     * RESPONSABILIDAD ÚNICA: crear la adhoc task y encolarla. Aquí NO se toca
     * la red ni se construye el payload.
     *
     * El motivo es de experiencia de usuario, no de estilo: este callback corre
     * dentro de la petición web con la que el alumno pulsa "Enviar todo y
     * terminar". Una llamada HTTP síncrona a un tercero sumaría su latencia
     * (o su timeout completo, decenas de segundos) a esa petición, y si el
     * receptor estuviera caído el alumno vería un error al entregar un examen
     * que en realidad SÍ se guardó. Se encola y el cron se encarga.
     *
     * @param attempt_submitted $event
     */
    public static function attempt_submitted(attempt_submitted $event): void {
        $attemptid = (int) $event->objectid;

        // Compatibilidad defensiva: en versiones antiguas de mod_quiz el id del
        // intento viajaba en other['attemptid'] en lugar de en objectid.
        if ($attemptid <= 0) {
            $attemptid = (int) ($event->other['attemptid'] ?? 0);
        }

        if ($attemptid <= 0) {
            return;
        }

        // Cortocircuito: sin URL configurada no tiene sentido llenar la cola de
        // tareas que solo van a descubrir en el cron que no hay nada que hacer.
        if (!webhook::is_enabled()) {
            return;
        }

        $task = new send_webhook_task();
        $task->set_custom_data(['attemptid' => $attemptid]);

        // set_component enlaza la tarea al plugin: si local_quiz_tools se
        // desinstala, Moodle limpia las tareas pendientes en vez de dejar
        // huérfanos que revientan el cron con "class not found".
        $task->set_component('local_quiz_tools');

        // El segundo argumento (checkforexisting) descarta duplicados exactos
        // que aún no se hayan ejecutado. Protege del caso real en que el evento
        // se dispara dos veces por un doble submit o un reintento del navegador.
        manager::queue_adhoc_task($task, true);
    }
}
