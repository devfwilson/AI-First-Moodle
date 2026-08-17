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
 * Aviso vivo de la prórroga penalizada (Cambio 4).
 *
 * EL PROBLEMA QUE RESUELVE
 *
 * El temporizador del core cuenta hasta el final de la prórroga, porque nuestra
 * regla de acceso extendió el vencimiento del intento (si no, el JS del core
 * entregaría al agotarse el límite nominal y no habría prórroga). El efecto
 * secundario es que el alumno ve un único plazo y no tiene forma de saber en
 * qué momento su nota empieza a costarle un 10%.
 *
 * El aviso del servidor solo se pinta al renderizar la página: quien se queda
 * quieto en la misma pregunta cruza el límite sin enterarse. Este módulo cierra
 * ese hueco sin recargar nada:
 *
 *   · antes del vencimiento nominal → banner informativo con la cuenta atrás
 *     del tiempo normal y lo que va a pasar después;
 *   · al cruzarlo → el banner pasa a aviso, cuenta la prórroga restante, y el
 *     temporizador del core se marca en rojo con la etiqueta del descuento;
 *   · al agotarse la prórroga → avisa de que el core está auto-enviando.
 *
 * SOBRE EL RELOJ: se usa la hora del SERVIDOR desplazada, no la del navegador.
 * El reloj del cliente puede ir minutos desviado y el veredicto de la
 * penalización lo dicta el servidor; un aviso que discrepe sería peor que no
 * tenerlo.
 *
 * @module     quizaccess_gracepenalty/grace_notice
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/str'], function(Str) {

    /** Token que se sustituye en cada tick sin volver a pedir la cadena. */
    var LEFT = '@@GPLEFT@@';

    /** Estados posibles del banner. */
    var STATE_NORMAL = 'normal';
    var STATE_GRACE = 'grace';
    var STATE_SUBMITTING = 'submitting';

    /**
     * Formatea segundos como mm:ss (o h:mm:ss si pasa de la hora).
     *
     * @param {Number} seconds
     * @return {String}
     */
    function formatLeft(seconds) {
        var s = Math.max(0, Math.floor(seconds));
        var hours = Math.floor(s / 3600);
        var minutes = Math.floor((s % 3600) / 60);
        var secs = s % 60;
        var pad = function(n) {
            return (n < 10 ? '0' : '') + n;
        };

        if (hours > 0) {
            return hours + ':' + pad(minutes) + ':' + pad(secs);
        }
        return pad(minutes) + ':' + pad(secs);
    }

    /**
     * Pinta (o quita) la marca de prórroga sobre el temporizador del core.
     *
     * El temporizador es del core: no se le cambia el texto ni se toca su
     * cuenta atrás, solo se le añade una clase y una etiqueta hermana. Si el
     * tema no lo renderiza o cambia de id, esto simplemente no hace nada.
     *
     * @param {Boolean} active
     * @param {String} label texto corto para la etiqueta
     */
    function paintCoreTimer(active, label) {
        var timer = document.getElementById('quiz-timer');
        if (!timer) {
            return;
        }

        timer.classList.toggle('gracepenalty-timer-grace', active);

        var flag = timer.querySelector('.gracepenalty-timer-flag');
        if (active && !flag) {
            flag = document.createElement('span');
            flag.className = 'gracepenalty-timer-flag';
            flag.textContent = label;
            timer.appendChild(flag);
        } else if (!active && flag) {
            flag.remove();
        }
    }

    /**
     * Mueve el aviso al cuerpo de la página.
     *
     * El hook lo inyecta al principio del <body>, o sea por encima de la
     * cabecera y del breadcrumb: en cuanto la página tiene algo de scroll el
     * aviso queda fuera de la pantalla, que es justo donde no sirve de nada.
     * Aquí se recoloca dentro de la región principal, pegado al contenido del
     * examen, donde el alumno ya está mirando. Si el tema no expone ninguna de
     * estas regiones, se deja donde estaba: peor sitio, pero visible.
     *
     * @param {HTMLElement} container
     */
    function relocate(container) {
        var main = document.getElementById('region-main')
            || document.querySelector('[role="main"]')
            || document.getElementById('page-content');

        if (!main || main.contains(container)) {
            return;
        }

        // Después del encabezado del examen si existe, para no empujar el
        // título fuera de la vista.
        var heading = main.querySelector('.page-header-headings, h1');
        if (heading && heading.parentNode && main.contains(heading)) {
            heading.parentNode.insertBefore(container, heading.nextSibling);
        } else {
            main.insertBefore(container, main.firstChild);
        }
    }

    return {
        /**
         * Recoloca un aviso ya renderizado, sin cuenta atrás.
         *
         * Lo usa la página de revisión: ahí no hay nada que refrescar (el
         * intento ya terminó), pero el aviso sufre el mismo problema de
         * posición, porque el hook lo inyecta al principio del <body> y queda
         * por encima de la cabecera, cortado.
         *
         * @param {String} containerId
         */
        reposition: function(containerId) {
            var container = document.getElementById(containerId);
            if (container) {
                relocate(container);
            }
        },

        /**
         * @param {Object} config datos del intento, calculados en el servidor
         * @param {String} config.containerId id del div que pinta el hook
         * @param {Number} config.serverNow epoch (s) en el momento del render
         * @param {Number} config.dueDate epoch (s) del vencimiento NOMINAL
         * @param {Number} config.graceEnd epoch (s) del fin de la prórroga
         * @param {Number} config.tolerance margen de cortesía en segundos
         * @param {Boolean} config.progressive modo de penalización
         * @param {String} config.penalty porcentaje ya formateado
         * @param {String} config.graceperiod duración de la prórroga, formateada
         */
        init: function(config) {
            var container = document.getElementById(config.containerId);
            if (!container) {
                return;
            }

            // Lo primero: sacarlo de lo alto del <body> y llevarlo junto al
            // contenido del examen. Un aviso que hay que ir a buscar hacia
            // arriba no cumple su función.
            relocate(container);

            // Desfase entre el reloj del navegador y el del servidor. Se mide
            // una sola vez, al arrancar: a partir de ahí la cuenta atrás es
            // local pero anclada a la hora buena.
            var offset = (config.serverNow * 1000) - Date.now();
            var serverNow = function() {
                return (Date.now() + offset) / 1000;
            };

            var normalKey = config.progressive ? 'livenormalprogressive' : 'livenormal';
            var graceKey = config.progressive ? 'livegraceprogressive' : 'livegrace';

            var request = [
                {key: normalKey, component: 'quizaccess_gracepenalty', param: {
                    left: LEFT,
                    penalty: config.penalty,
                    graceperiod: config.graceperiod
                }},
                {key: graceKey, component: 'quizaccess_gracepenalty', param: {
                    left: LEFT,
                    penalty: config.penalty
                }},
                {key: 'livesubmitting', component: 'quizaccess_gracepenalty'},
                {key: 'livetimerflag', component: 'quizaccess_gracepenalty', param: {
                    penalty: config.penalty
                }}
            ];

            Str.get_strings(request).then(function(strings) {
                var templates = {
                    normal: strings[0],
                    grace: strings[1],
                    submitting: strings[2]
                };
                var timerLabel = strings[3];
                var body = container.querySelector('[data-region="gracepenalty-message"]');
                var lastState = null;
                var timer = null;

                /**
                 * @return {String} normal | grace | submitting
                 */
                var currentState = function() {
                    var now = serverNow();
                    if (now > config.graceEnd) {
                        return STATE_SUBMITTING;
                    }
                    // Se respeta el mismo margen de cortesía que aplica el
                    // servidor: avisar de una penalización que luego no se
                    // cobra sería mentirle al alumno.
                    if (now > config.dueDate + config.tolerance) {
                        return STATE_GRACE;
                    }
                    return STATE_NORMAL;
                };

                var render = function() {
                    var state = currentState();
                    var now = serverNow();
                    var text;

                    if (state === STATE_SUBMITTING) {
                        text = templates.submitting;
                    } else if (state === STATE_GRACE) {
                        text = templates.grace.replace(LEFT, formatLeft(config.graceEnd - now));
                    } else {
                        text = templates.normal.replace(LEFT, formatLeft(config.dueDate - now));
                    }

                    if (body) {
                        body.innerHTML = text;
                    }

                    if (state !== lastState) {
                        container.dataset.gracepenaltyState = state;
                        // El aviso previo es informativo; el de la prórroga es
                        // una advertencia y tiene que cantar.
                        var alert = container.querySelector('.alert');
                        if (alert) {
                            alert.classList.toggle('alert-info', state === STATE_NORMAL);
                            alert.classList.toggle('alert-warning', state !== STATE_NORMAL);
                        }
                        paintCoreTimer(state !== STATE_NORMAL, timerLabel);
                        lastState = state;
                    }

                    if (state === STATE_SUBMITTING && timer) {
                        // El core ya se encarga del envío: dejar de refrescar.
                        window.clearInterval(timer);
                        timer = null;
                    }
                };

                render();
                timer = window.setInterval(render, 1000);

                // Una pestaña en segundo plano puede ralentizar los intervalos.
                // Al volver, refrescar de inmediato en vez de esperar al tick.
                document.addEventListener('visibilitychange', function() {
                    if (!document.hidden) {
                        render();
                    }
                });
            }).catch(function() {
                // Sin cadenas no hay aviso vivo, pero el que pintó el servidor
                // sigue en pantalla: no se toca nada.
                return;
            });
        }
    };
});
