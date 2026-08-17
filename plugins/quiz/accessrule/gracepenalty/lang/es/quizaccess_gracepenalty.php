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
 * Cadenas en español para quizaccess_gracepenalty.
 *
 * @package    quizaccess_gracepenalty
 * @copyright  2026 Prueba Tecnica
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Penalización por período de gracia';

// Formulario de ajustes del cuestionario.
$string['gracepenalty_enabled'] = 'Prórroga penalizada tras el límite de tiempo';
$string['gracepenalty_enabled_help'] = 'Si se activa, el intento **no** se cierra al agotarse el límite de tiempo. El alumno dispone de una ventana adicional en la que **puede seguir respondiendo**, y lo que entregue en ella se califica con un porcentaje descontado.

Si también se agota la prórroga, el intento **se envía automáticamente** con la penalización aplicada: nunca se abandona.

Esto sustituye al período de gracia nativo de Moodle, que solo permite pulsar *Enviar* y abandona el intento si el alumno no lo pulsa.

Requiere un límite de tiempo y que **Cuando el tiempo ha terminado** esté en *El envío se realiza automáticamente*.';
$string['gracepenalty_graceperiod'] = 'Prórroga penalizada';
$string['gracepenalty_graceperiod_help'] = 'Cuánto tiempo puede seguir trabajando el alumno después del límite. Durante esa ventana puede responder preguntas; todo lo que entregue en ella se penaliza. Al agotarse, el intento se envía solo.

Es un ajuste propio del plugin. No es el "Período de gracia" nativo de Moodle, que se comporta de otra manera.';
$string['gracepenalty_penaltypercent'] = 'Penalización (%)';
$string['gracepenalty_penaltypercent_help'] = 'Porcentaje que se descuenta de la nota del intento.

En modo *Fijo* se descuenta una sola vez, sin importar el retraso. En modo *Progresivo* se descuenta por cada minuto empezado de retraso, hasta el tope configurado.';
$string['gracepenalty_penaltymode'] = 'Modo de penalización';
$string['gracepenalty_penaltymode_help'] = '* **Fijo**: el mismo descuento tanto si el alumno se pasa 5 segundos como 5 minutos.
* **Progresivo**: el descuento se acumula por cada minuto empezado por encima del límite, con el tope de la penalización máxima.';
$string['gracepenalty_maxpenalty'] = 'Penalización máxima (%)';
$string['gracepenalty_maxpenalty_help'] = 'Límite del descuento acumulado en modo progresivo. 100 significa que el intento puede llegar a cero.';

$string['modefixed'] = 'Fijo: descontar una sola vez';
$string['modeprogressive'] = 'Progresivo: descontar por cada minuto empezado de más';

// Validación del formulario.
$string['errornotimelimit'] = 'No hay nada que prorrogar: configura antes un límite de tiempo para este cuestionario.';
$string['errorneedsautosubmit'] = 'Pon "Cuando el tiempo ha terminado" en "El envío se realiza automáticamente". Es el único modo en el que Moodle cierra un intento vencido enviándolo, que es lo que hace que la entrega tardía siga contando. El período de gracia nativo añadiría una segunda ventana encima de esta.';
$string['errorgraceperiodzero'] = 'La prórroga es cero, así que no se aplicaría nunca. Configura una duración o desactiva la penalización.';
$string['errorpercentrange'] = 'Introduce un número entre 0 y 100.';

// Descripción en la página del examen, antes de empezar.
$string['descriptionfixed'] = 'Cuando se te acabe el tiempo podrás seguir respondiendo durante {$a->graceperiod} más, pero se te <strong>descontará un {$a->penalty}%</strong> de la nota del intento. Al terminar esa prórroga, el intento se envía automáticamente con la penalización aplicada.';
$string['descriptionprogressive'] = 'Cuando se te acabe el tiempo podrás seguir respondiendo durante {$a->graceperiod} más, pero se te <strong>descontará un {$a->penalty}% por cada minuto empezado de más</strong>, hasta un máximo del {$a->maxpenalty}%. Al terminar esa prórroga, el intento se envía automáticamente con la penalización aplicada.';
$string['descriptionmisconfigured'] = 'Este cuestionario tiene activada la prórroga penalizada, pero "Cuando el tiempo ha terminado" no está configurado como envío automático, así que el intento no se enviará al agotarse la prórroga. Este mensaje solo lo ven los profesores.';
$string['preflightnotice'] = 'Cuando se agote el límite de tiempo aún podrás responder durante {$a->graceperiod} más, con un descuento del {$a->penalty}% sobre la nota de este intento.';

// Aviso mientras el intento sigue abierto, ya dentro de la prórroga.
$string['ingracewarning'] = 'Tu límite de tiempo se agotó hace {$a->late}. Puedes seguir respondiendo durante {$a->left} más, pero se te <strong>descontará un {$a->penalty}%</strong> de la nota de este intento. Cuando se acabe ese tiempo, el intento se enviará automáticamente.';
$string['ingracewarningprogressive'] = 'Tu límite de tiempo se agotó hace {$a->late}. Puedes seguir respondiendo durante {$a->left} más, pero se te <strong>descuenta un {$a->penalty}% por cada minuto empezado de más</strong>. Cuando se acabe ese tiempo, el intento se enviará automáticamente.';

// Aviso durante el intento, ANTES de que empiece la prorroga. El descuento
// tiene que anunciarse antes de poder cobrarlo, no solo cuando ya corre.
$string['beforegracenotice'] = 'Te queda <strong>{$a->left}</strong> de tiempo normal. Cuando se agote podras seguir respondiendo {$a->graceperiod} mas, pero con un <strong>descuento del {$a->penalty}%</strong> sobre la nota de este intento.';
$string['beforegracenoticeprogressive'] = 'Te queda <strong>{$a->left}</strong> de tiempo normal. Cuando se agote podras seguir respondiendo {$a->graceperiod} mas, pero se descontara un <strong>{$a->penalty}% por cada minuto empezado</strong> de mas.';

// Cadenas del aviso vivo (modulo AMD grace_notice). El token {$a->left} lo
// sustituye el JavaScript cada segundo, sin volver a pedir la cadena.
$string['livenormal'] = 'Tiempo normal restante: <strong>{$a->left}</strong>. Despues empieza la prorroga de {$a->graceperiod} con un descuento del {$a->penalty}%.';
$string['livenormalprogressive'] = 'Tiempo normal restante: <strong>{$a->left}</strong>. Despues empieza la prorroga de {$a->graceperiod}, con un {$a->penalty}% de descuento por cada minuto empezado.';
$string['livegrace'] = 'PRORROGA PENALIZADA. Puedes seguir respondiendo <strong>{$a->left}</strong> mas, pero este intento ya perdera un <strong>{$a->penalty}%</strong> de su nota. Al llegar a cero se enviara automaticamente.';
$string['livegraceprogressive'] = 'PRORROGA PENALIZADA. Puedes seguir respondiendo <strong>{$a->left}</strong> mas; el descuento crece un <strong>{$a->penalty}% por cada minuto empezado</strong>. Al llegar a cero se enviara automaticamente.';
$string['livesubmitting'] = 'Se acabo la prorroga. El intento se esta enviando automaticamente con la penalizacion aplicada.';
$string['livetimerflag'] = 'Prorroga -{$a->penalty}%';

// Aviso en la página de revisión (después de enviar).
$string['reviewnotice'] = 'Este intento se pasó {$a->late} de su límite de tiempo, dentro de la prórroga penalizada. Se le aplicó una penalización del <strong>{$a->penalty}%</strong> sobre la nota.';
$string['reviewnoticewithgrades'] = 'Este intento se pasó {$a->late} de su límite de tiempo, dentro de la prórroga penalizada. Nota antes de la penalización: <strong>{$a->rawgrade}</strong> sobre {$a->maxgrade}. Penalización aplicada: <strong>{$a->penalty}%</strong>. Nota final: <strong>{$a->finalgrade}</strong> sobre {$a->maxgrade}. Esta es la nota que queda registrada en el libro de calificaciones.';

// Entregó tarde, pero el examen espera corrección manual: todavía no hay
// nota que descontar. Callar hasta que el profesor corrija dejaría al alumno
// sin saber que su entrega ya le va a costar un porcentaje.
$string['reviewnoticepending'] = 'Este intento se pasó {$a->late} de su límite de tiempo, dentro de la prórroga penalizada. Se le aplicará una penalización del <strong>{$a->penalty}%</strong> en cuanto se califiquen las preguntas que necesitan corrección manual (por ejemplo, las de ensayo).';

// Ajustes de sitio.
$string['settingdefaultenabled'] = 'Activada por defecto';
$string['settingdefaultenabled_desc'] = 'Valor que toma la penalización cuando un profesor crea un cuestionario nuevo. Es solo un valor inicial: el profesor siempre puede cambiarlo. Viene desactivada porque un plugin que baja notas nunca debe encenderse solo.';
$string['settingdefaultgraceperiod'] = 'Prórroga por defecto';
$string['settingdefaultgraceperiod_desc'] = 'Cuánto tiempo pueden seguir respondiendo los alumnos tras el límite, propuesto en los cuestionarios nuevos.';
$string['settingdefaultpenalty'] = 'Penalización por defecto (%)';
$string['settingdefaultpenalty_desc'] = 'Porcentaje que se propone en los cuestionarios nuevos. El enunciado pide 10%.';
$string['settingdefaultmode'] = 'Modo por defecto';
$string['settingdefaultmode_desc'] = 'Si el descuento se aplica una sola vez o se acumula por minuto de más.';
$string['settingdefaultmaxpenalty'] = 'Penalización máxima por defecto (%)';
$string['settingdefaultmaxpenalty_desc'] = 'Tope del descuento acumulado en modo progresivo.';
$string['settingtolerance'] = 'Margen de cortesía (segundos)';
$string['settingtolerance_desc'] = 'Una entrega que llega dentro de este margen tras el límite se considera puntual. Absorbe la latencia real entre que el temporizador dispara el envío y que PHP escribe la hora de finalización; sin él, un alumno podría ser penalizado por un segundo de red.';
$string['settingshownotice'] = 'Mostrar el desglose al alumno';
$string['settingshownotice_desc'] = 'Muestra el aviso mientras el intento está dentro de la prórroga y el desglose nota bruta / penalización / nota final en la página de revisión. Recomendado: como el descuento se aplica sobre la nota del intento, la suma de las marcas de cada pregunta deja de coincidir con el total, y sin el desglose esa diferencia queda sin explicar.';

// Eventos.
$string['eventpenaltyapplied'] = 'Penalización por período de gracia aplicada';

// Privacidad.
$string['privacy:metadata:quizaccess_gracepenalty_att'] = 'Registro de la penalización aplicada a un intento entregado durante el período de gracia.';
$string['privacy:metadata:quizaccess_gracepenalty_att:attemptid'] = 'El intento al que se le aplicó la penalización.';
$string['privacy:metadata:quizaccess_gracepenalty_att:becameoverdue'] = 'Momento en el que el intento agotó su tiempo y entró en el período de gracia.';
$string['privacy:metadata:quizaccess_gracepenalty_att:secondslate'] = 'Cuántos segundos después de su vencimiento se entregó el intento.';
$string['privacy:metadata:quizaccess_gracepenalty_att:penaltypercent'] = 'Porcentaje descontado de la nota del intento.';
$string['privacy:metadata:quizaccess_gracepenalty_att:rawsumgrades'] = 'Nota del intento antes de la penalización.';
$string['privacy:metadata:quizaccess_gracepenalty_att:penalizedsumgrades'] = 'Nota del intento después de la penalización.';
$string['privacy:metadata:quizaccess_gracepenalty_att:timeapplied'] = 'Última vez que se aplicó la penalización.';
$string['privacy:metadata:quizaccess_gracepenalty_att:userid'] = 'Usuario cuyo intento fue penalizado.';
