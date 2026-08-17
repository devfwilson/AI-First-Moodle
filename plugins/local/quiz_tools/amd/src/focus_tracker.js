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
 * Cambio 2 (captura) - Detector de pérdida de foco durante un intento.
 *
 * Se carga SOLO en mod/quiz/attempt.php, solo para el dueño del intento y solo
 * mientras el intento sigue abierto (ver classes/hook_callbacks.php).
 *
 * El navegador nunca envía el total: solo avisa "perdí el foco una vez". El
 * contador vive en el servidor. Lo peor que consigue un alumno tocando este
 * archivo es inflar su propio número, nunca bajarlo.
 *
 * @module     local_quiz_tools/focus_tracker
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var config = null;
    var lastReportedAt = 0;
    var pending = false;
    var queued = 0;
    var badgeEl = null;

    /**
     * Traza de depuración (solo con $CFG->debugdeveloper activo).
     *
     * @param {String} message
     */
    var log = function(message) {
        if (config && config.debug && window.console && window.console.log) {
            window.console.log('[local_quiz_tools/focus_tracker] ' + message);
        }
    };

    /**
     * Crea (una vez) el contador visible para el alumno.
     *
     * Mostrarlo es una decisión deliberada: el alumno sabe que se está midiendo,
     * lo que hace la medida honesta y evita reclamos posteriores. Además hace
     * que la funcionalidad sea verificable a simple vista durante el QA.
     *
     * @return {HTMLElement|null}
     */
    var ensureBadge = function() {
        if (!config.showbadge) {
            return null;
        }
        if (badgeEl) {
            return badgeEl;
        }

        badgeEl = document.createElement('div');
        badgeEl.id = 'local-quiz-tools-focus-badge';
        badgeEl.className = 'local-quiz-tools-focus-badge';
        badgeEl.setAttribute('role', 'status');
        badgeEl.setAttribute('aria-live', 'polite');
        badgeEl.hidden = true;
        document.body.appendChild(badgeEl);

        return badgeEl;
    };

    /**
     * Pinta el total en el contador visible.
     *
     * @param {Number} total
     */
    var renderBadge = function(total) {
        var el = ensureBadge();
        if (!el) {
            return;
        }
        el.hidden = false;
        el.textContent = config.strings.badge.replace('{count}', total);
        el.title = config.strings.warning;
    };

    /**
     * Envía el evento al backend.
     */
    var report = function() {
        if (pending) {
            // No tirar el evento: un cambio de pestaña real mientras vuela el
            // POST anterior (arranque en frío de ajax.php) se perdía y el
            // contador se quedaba corto.
            queued += 1;
            return;
        }
        pending = true;

        var body = new URLSearchParams();
        body.append('action', 'focusloss');
        body.append('sesskey', config.sesskey);
        body.append('attemptid', String(config.attemptid));

        fetch(config.endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString(),
            // keepalive permite que la petición sobreviva si el alumno cierra
            // la pestaña justo después de perder el foco.
            keepalive: true
        }).then(function(response) {
            return response.json();
        }).then(function(data) {
            if (data && data.status === 'ok') {
                renderBadge(data.focus_losses);
                log('registrado, total = ' + data.focus_losses);
            } else {
                // Nada visible para el alumno, pero en modo desarrollador el
                // motivo tiene que aparecer: es justo la traza que hace falta
                // cuando el sintoma es "no se guarda nada en la tabla".
                log('el servidor rechazo el evento: ' + JSON.stringify(data));
            }
            return data;
        }).catch(function(error) {
            // Silencio intencional de cara al alumno: un fallo de red no debe
            // interrumpir el examen ni delatarlo con un error en pantalla.
            log('fallo de red: ' + (error && error.message ? error.message : error));
            return null;
        }).finally(function() {
            pending = false;
            if (queued > 0) {
                queued -= 1;
                report();
            }
        });
    };

    /**
     * Registra una pérdida de foco aplicando la ventana anti-rebote.
     *
     * Cambiar de pestaña dispara blur Y visibilitychange casi a la vez; sin
     * este filtro un solo cambio contaría como dos.
     *
     * @param {String} source Qué evento lo disparó (solo para la traza).
     */
    var handleFocusLoss = function(source) {
        var now = Date.now();
        if (now - lastReportedAt < config.debounce) {
            log('ignorado por anti-rebote (' + source + ')');
            return;
        }
        lastReportedAt = now;
        log('perdida de foco detectada (' + source + ')');
        report();
    };

    return {
        /**
         * Punto de entrada llamado desde PHP con js_call_amd().
         *
         * @param {Object} cfg
         * @param {String} cfg.endpoint  URL de ajax.php
         * @param {String} cfg.sesskey
         * @param {Number} cfg.attemptid
         * @param {Number} cfg.debounce  ms
         * @param {Boolean} cfg.showbadge
         * @param {Boolean} cfg.debug
         * @param {Number} cfg.initial   Conteo ya registrado para este intento.
         * @param {Object} cfg.strings
         */
        init: function(cfg) {
            if (config) {
                // Defensa ante una doble inyección (hook + callback legacy).
                return;
            }
            config = cfg;

            // Pintar desde el arranque: el contador en 0 es la prueba visible
            // de que el detector está activo, sin abrir la consola.
            renderBadge(parseInt(config.initial, 10) || 0);
            log('activo para el intento ' + config.attemptid);

            // Cambio de pestaña, minimizar, bloquear pantalla, cambiar de app.
            document.addEventListener('visibilitychange', function() {
                if (document.hidden) {
                    handleFocusLoss('visibilitychange');
                }
            });

            // Clic fuera de la ventana del navegador sin ocultarla (segunda
            // pantalla, otra ventana encima). visibilitychange NO cubre esto.
            //
            // TRAMPA: el editor por defecto de Moodle 5 (TinyMCE) es un
            // IFRAME. Hacer clic dentro del cuadro de respuesta dispara blur
            // en la ventana padre sin que el alumno haya salido de ninguna
            // parte. Sin el chequeo de document.hasFocus() el contador se
            // dispara justo en las preguntas de ensayo, que es exactamente
            // donde mas importa no dar falsos positivos.
            window.addEventListener('blur', function() {
                window.setTimeout(function() {
                    if (document.hasFocus()) {
                        return;
                    }
                    handleFocusLoss('blur');
                }, 0);
            });
        }
    };
});
