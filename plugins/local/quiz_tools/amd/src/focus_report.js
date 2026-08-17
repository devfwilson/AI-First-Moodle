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
 * Cambio 2 (lectura) - Muestra al docente el conteo de pérdidas de foco.
 *
 * Dos puntos de entrada:
 *   initAttempt()  -> review.php / reviewquestion.php: añade una fila a la
 *                     tabla "Resumen del intento".
 *   initTable()    -> report.php: añade una columna a la tabla de intentos y
 *                     resalta las filas que superan el umbral.
 *
 * POR QUE SE HACE DESDE JS Y NO EN PHP:
 * mod_quiz no expone ningún hook ni renderer sobrescribible para inyectar
 * columnas en attempts_report_table ni filas en attempt_summary_information
 * (ver mod/quiz/classes/output/attempt_summary_information.php: no dispara
 * ningún hook). La alternativa sería parchear el core, que la prueba prohíbe
 * explícitamente. Los datos NO viajan por AJAX: PHP los calcula con las
 * capacidades ya comprobadas y los pasa en la llamada AMD, así que no hay
 * endpoint nuevo que asegurar ni parpadeo al pintar.
 *
 * @module     local_quiz_tools/focus_report
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    /**
     * Traza de depuración (solo con $CFG->debugdeveloper activo).
     *
     * @param {Object} config
     * @param {String} message
     */
    var log = function(config, message) {
        if (config && config.debug && window.console && window.console.log) {
            window.console.log('[local_quiz_tools/focus_report] ' + message);
        }
    };

    /**
     * Etiqueta "Riesgo" para los intentos por encima del umbral.
     *
     * @param {Object} config
     * @return {HTMLElement}
     */
    var buildFlag = function(config) {
        var flag = document.createElement('span');
        flag.className = 'badge bg-danger text-white local-quiz-tools-focus-flag ms-2';
        flag.textContent = config.strings.flag;
        return flag;
    };

    /**
     * Contenido de una celda: el número y, si procede, la etiqueta de riesgo.
     *
     * @param {HTMLElement} cell
     * @param {Number} count
     * @param {Object} config
     */
    var fillCell = function(cell, count, config) {
        cell.textContent = String(count);
        if (count > config.threshold) {
            cell.classList.add('local-quiz-tools-focus-over');
            cell.appendChild(buildFlag(config));
        }
    };

    /**
     * Lee el id del intento de una fila de la tabla de intentos.
     *
     * Dos fuentes, por orden de fiabilidad:
     *   1. La casilla de selección: input[name="attemptid[]"] (solo si el
     *      docente puede borrar intentos, así que no siempre está).
     *   2. El enlace "Revisar intento": review.php?attempt=N (siempre presente
     *      en las filas con intento real).
     *
     * @param {HTMLElement} row
     * @return {String|null}
     */
    var findAttemptId = function(row) {
        var checkbox = row.querySelector('input[name="attemptid[]"]');
        if (checkbox && checkbox.value) {
            return String(checkbox.value);
        }

        var link = row.querySelector('a[href*="review.php?attempt="]');
        if (link) {
            var match = /review\.php\?attempt=(\d+)/.exec(link.getAttribute('href') || '');
            if (match) {
                return match[1];
            }
        }

        return null;
    };

    /**
     * ¿Es esta tabla la de intentos del examen?
     *
     * @param {HTMLElement} table
     * @return {Boolean}
     */
    var isAttemptsTable = function(table) {
        return !!(table.querySelector('a[href*="review.php?attempt="]')
            || table.querySelector('input[name="attemptid[]"]'));
    };

    /**
     * Añade la columna a una tabla concreta.
     *
     * @param {HTMLElement} table
     * @param {Object} config
     * @return {Number} Filas de intento a las que se les puso valor.
     */
    var decorateTable = function(table, config) {
        // Idempotencia: report.php puede recargar por AJAX al ordenar.
        if (table.getAttribute('data-lqt-focus') === '1') {
            return 0;
        }
        table.setAttribute('data-lqt-focus', '1');

        var counts = config.counts || {};
        var decorated = 0;

        // Cabecera. flexible_table siempre genera thead > tr.
        var headerRows = table.querySelectorAll('thead tr');
        headerRows.forEach(function(row) {
            var th = document.createElement('th');
            th.className = 'header c99 local-quiz-tools-focus-header';
            th.setAttribute('scope', 'col');
            th.textContent = config.strings.label;
            th.title = config.strings.title;
            row.appendChild(th);
        });

        // Si la tabla no tiene thead, la primera fila hace de cabecera.
        if (!headerRows.length) {
            var firstRow = table.querySelector('tr');
            if (firstRow && firstRow.querySelector('th')) {
                var fallbackTh = document.createElement('th');
                fallbackTh.className = 'header local-quiz-tools-focus-header';
                fallbackTh.setAttribute('scope', 'col');
                fallbackTh.textContent = config.strings.label;
                firstRow.appendChild(fallbackTh);
            }
        }

        // Cuerpo: una celda por fila, aunque no tenga intento, para no
        // desalinear la tabla (la fila "Promedio general" no tiene intento).
        var bodyRows = table.querySelectorAll('tbody tr');
        bodyRows.forEach(function(row) {
            if (row.parentNode && row.parentNode.tagName === 'THEAD') {
                return;
            }

            var cell = document.createElement('td');
            cell.className = 'cell local-quiz-tools-focus-cell';

            var attemptid = findAttemptId(row);
            if (attemptid === null) {
                cell.textContent = '';
            } else {
                var count = Object.prototype.hasOwnProperty.call(counts, attemptid)
                    ? parseInt(counts[attemptid], 10)
                    : 0;
                fillCell(cell, count, config);
                if (count > config.threshold) {
                    row.classList.add('local-quiz-tools-focus-alert');
                }
                decorated++;
            }

            row.appendChild(cell);
        });

        return decorated;
    };

    return {
        /**
         * review.php: fila extra en la tabla "Resumen del intento".
         *
         * @param {Object} config
         * @param {Number} config.count
         * @param {Number} config.threshold
         * @param {Boolean} config.debug
         * @param {Object} config.strings
         */
        initAttempt: function(config) {
            var table = document.querySelector('table.quizreviewsummary');
            if (!table) {
                log(config, 'no se encontro table.quizreviewsummary');
                return;
            }
            if (table.getAttribute('data-lqt-focus') === '1') {
                return;
            }
            table.setAttribute('data-lqt-focus', '1');

            var body = table.querySelector('tbody') || table;
            var count = parseInt(config.count, 10) || 0;

            var row = document.createElement('tr');
            row.className = 'local-quiz-tools-focus-row';

            var head = document.createElement('th');
            head.className = 'cell';
            head.setAttribute('scope', 'row');
            head.textContent = config.strings.label;
            row.appendChild(head);

            var cell = document.createElement('td');
            cell.className = 'cell';
            fillCell(cell, count, config);
            row.appendChild(cell);

            if (count > config.threshold) {
                row.classList.add('local-quiz-tools-focus-alert');
            }

            body.appendChild(row);
            log(config, 'fila anadida al resumen, conteo = ' + count);
        },

        /**
         * report.php: columna extra en la tabla de intentos.
         *
         * @param {Object} config
         * @param {Object} config.counts   attemptid -> pérdidas de foco.
         * @param {Number} config.threshold
         * @param {Boolean} config.debug
         * @param {Object} config.strings
         */
        initTable: function(config) {
            var tables = document.querySelectorAll('table');
            var touched = 0;

            tables.forEach(function(table) {
                if (!isAttemptsTable(table)) {
                    return;
                }
                touched += decorateTable(table, config);
            });

            if (!touched) {
                log(config, 'ninguna tabla de intentos en esta pagina (normal fuera de mode=overview)');
            } else {
                log(config, 'columna anadida a ' + touched + ' filas de intento');
            }
        }
    };
});
