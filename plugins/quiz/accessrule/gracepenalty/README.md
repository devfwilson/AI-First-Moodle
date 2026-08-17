# quizaccess_gracepenalty — Cambio 4

**Prórroga penalizada** tras el límite de tiempo de un cuestionario: cuando se
acaba el tiempo, el alumno **puede seguir respondiendo** durante una ventana
adicional, y lo que entregue en ella se califica con un descuento. Si también se
agota la prórroga, el intento **se envía solo** con la penalización aplicada.

Se instala en `mod/quiz/accessrule/gracepenalty/`. **No toca el core de Moodle.**

---

## 1. Qué hace exactamente

```
|<-------- límite de tiempo -------->|<------ prórroga ------>|
inicio                           vencimiento              autoenvío
                                  NOMINAL
\___ se responde, sin penalización __/\__ se SIGUE respondiendo,
                                            con penalización __/
```

1. El examen tiene límite de tiempo y `Cuando el tiempo ha terminado = El envío
   se realiza automáticamente`.
2. Se acaba el límite. El intento **no** se cierra: el temporizador sigue
   corriendo y el alumno puede responder, cambiar respuestas y navegar.
3. Entregue cuando entregue dentro de la prórroga, se le descuenta el porcentaje
   configurado.
4. Si también se agota la prórroga, el core **auto-envía** el intento. Sigue
   contando, con el descuento aplicado. No se abandona.
5. El descuento se le **muestra al alumno** y **llega al libro de
   calificaciones**.

## 2. Por qué no vale el período de gracia nativo de Moodle

Esta fue la primera implementación, y estaba mal. El período de gracia nativo
(`overduehandling = graceperiod`) deja al alumno en un limbo: el intento pasa a
estado `overdue` y a partir de ahí lo **único** que puede hacer es pulsar
"Enviar todo y terminar". No puede responder ni una pregunta más. Cobrarle un
10% por una ventana en la que no puede trabajar no tiene ningún sentido.

Y hay algo peor, verificado en el código de Moodle 5.0.2, no en la documentación:

| `overduehandling` | Qué hace Moodle al expirar el tiempo |
|---|---|
| `autosubmit` | Envía y califica el intento automáticamente. |
| `graceperiod` | Pasa a `overdue`. Solo se puede *enviar*, no responder. Si el alumno **no** entrega, el cron lo **ABANDONA** (`process_abandon`), no lo envía. |
| `autoabandon` | Abandona el intento directamente. |

Es decir: en el único modo que tiene período de gracia, Moodle **nunca**
auto-envía, y el intento que se pasa de tiempo acaba en la basura. Ninguno de
los tres modos da "seguir respondiendo con penalización".

Referencias: `quiz_attempt::handle_if_time_expired()` (líneas ~1658-1698) y
`quiz_attempt::process_attempt()` (líneas ~2185-2190).

## 3. Cómo se consigue la prórroga sin tocar el core

`access_manager::get_end_time()` toma el **mínimo** de los `end_time()` de todas
las reglas de acceso activas, así que no basta con devolver una hora más
tardía: `quizaccess_timelimit` seguiría ganando con la suya.

La vía soportada es **`get_superceded_rules()`**, el mecanismo con el que una
regla declara que sustituye a otra. Nuestra regla declara que sustituye a
`quizaccess_timelimit`, el core la descarta, y solo queda la nuestra:

```php
public function get_superceded_rules() {
    return ['timelimit'];
}

public function end_time($attempt) {
    return $attempt->timestart + $this->quiz->timelimit + $settings->graceperiod;
}
```

A partir de ahí, el vencimiento efectivo del intento pasa a ser
`inicio + límite + prórroga` en **toda** la cadena del core, sin parchear nada:

| Quién lo consulta | Para qué |
|---|---|
| `quiz_attempt_save_started()` | Guarda ese valor en `timecheckstate`, que es lo que hace que el cron despierte en el momento correcto. |
| `quiz_attempt::handle_if_time_expired()` | Decide cuándo cerrar el intento; con `autosubmit`, lo auto-envía. |
| `attempt.php` | El temporizador que ve el alumno. |

Dos consecuencias que no son obvias:

- **El temporizador cuenta hasta el final de la prórroga, no hasta el límite.**
  No es negociable: el JS del core envía el intento en cuanto la cuenta atrás
  llega a cero. Si mostrara el tiempo nominal, el navegador entregaría al
  agotarse el límite y la prórroga no existiría. Por eso el aviso de "estás en
  prórroga" lo da el plugin al renderizar la página.
- **Al sustituir a `quizaccess_timelimit` heredamos sus responsabilidades.** Su
  texto en la página del examen y su confirmación antes de empezar dejarían de
  aparecer; la regla los reimplementa.

La penalización se mide siempre contra el vencimiento **nominal**
(`inicio + límite`), nunca contra el extendido: si no, no habría retraso que
penalizar, porque para el core el intento siempre llega a tiempo.

## 4. Dónde se configura

**Por cuestionario** (lo que manda) — *Editar ajustes del examen → Restricciones
extra sobre los intentos*:

| Campo | Qué hace |
|---|---|
| Prórroga penalizada tras el límite de tiempo | Activa la regla en este examen. |
| Prórroga penalizada | Cuánto tiempo extra se puede seguir respondiendo. Por defecto 5 min. |
| Penalización (%) | Porcentaje a descontar. Por defecto 10. |
| Modo | `Fijo` (una vez) o `Progresivo` (por minuto empezado de más). |
| Penalización máxima (%) | Tope acumulado; solo en modo progresivo. |

Requisitos que el formulario **valida y rechaza** si no se cumplen, en vez de
guardar una configuración que se comporta al revés de lo anunciado:

- El examen tiene que tener **límite de tiempo** (si no, no hay nada que
  prorrogar).
- `Cuando el tiempo ha terminado` tiene que estar en **El envío se realiza
  automáticamente**. Es el único modo en el que el core cierra un intento
  vencido *enviándolo*; con el período de gracia nativo habría dos ventanas
  encajadas, y con `autoabandon` el intento se tiraría.

**Por sitio** (solo defaults) — *Administración del sitio → Extensiones →
Módulos de actividad → Cuestionario → Penalización por período de gracia*
(`/admin/settings.php?section=modsettingsquizcatgracepenalty`):

`defaultenabled`, `defaultgraceperiod` (5 min), `defaultpenalty` (10),
`defaultmode`, `defaultmaxpenalty`, `tolerance` (margen de cortesía en segundos)
y `shownoticetostudent`.

## 5. Decisiones técnicas

### 5.1 Por qué un `quizaccess_*` y no otra cosa

El Cambio 4 necesita tres cosas que el core solo ofrece en esta capa: **cambiar
el vencimiento del intento** (`end_time()` + `get_superceded_rules()`, que es lo
que hace posible la prórroga), inyectar campos en el formulario del examen
(`add_settings_form_fields`) y participar en el ciclo de vida del intento.

Un plugin `local` podría observar los eventos y descontar la nota, pero **no
podría alargar el intento**: esa decisión solo la toman las reglas de acceso.
Por eso el Cambio 4 vive aparte de `local_quiz_tools`.

### 5.2 Por qué eventos y no `current_attempt_finished()`

El core sí avisa a las reglas de acceso cuando un intento termina, pero
`access_rule_base::current_attempt_finished()` **no recibe ningún argumento**
(ver `\mod_quiz\access_manager`, línea 418): la regla no puede saber qué intento
se cerró. Además solo se invoca en la petición del alumno, no cuando el cron
cierra intentos.

Los eventos sí traen `objectid = attemptid`. Se observan cinco:

| Evento | Por qué |
|---|---|
| `attempt_becameoverdue` | Marca dura de "este intento agotó su tiempo". |
| `attempt_graded` | Momento normal de aplicar el descuento. |
| `attempt_regraded` | El core recalcula `sumgrades`: hay que reaplicar. |
| `question_manually_graded` | **Enganche con el Cambio 1**: al aceptar la sugerencia de IA sobre un ensayo, el core recalcula la nota y borraría el descuento. |
| `attempt_deleted` | Limpieza de la bitácora (Moodle no crea FKs reales). |

Todos con `internal => false`: se entregan **después** del commit de la
transacción que cierra el intento. Un observer interno correría dentro de esa
transacción y una excepción nuestra tumbaría la entrega del examen del alumno.

### 5.3 Dónde se escribe la nota

Se reescribe `quiz_attempts.sumgrades` y se llama a
`grade_calculator::recompute_final_grade()`, que reevalúa `quiz_grades` según el
método de calificación del examen (mayor / promedio / primera / última) y empuja
el resultado al gradebook con `quiz_update_grades()`.

Alternativa descartada: sobreescribir solo la nota del gradebook. Un override
manual queda desconectado del examen, no respeta el método de calificación
cuando hay varios intentos y cualquier recálculo del quiz lo pisa.

**Coste asumido:** la suma de las marcas por pregunta ya no cuadra con la nota
del intento. Por eso el desglose (nota bruta → descuento → nota final) se le
muestra explícitamente al alumno en la página de revisión.

### 5.4 Idempotencia

`penalty_manager::reconcile()` se puede llamar N veces. La bitácora
`quizaccess_gracepenalty_att` guarda el valor que dejamos escrito
(`penalizedsumgrades`) y lo usa de centinela:

- si `quiz_attempts.sumgrades` sigue siendo el nuestro → no se toca nada;
- si el core lo recalculó → ese valor nuevo pasa a ser la nota bruta y el
  descuento se aplica sobre él.

Nunca se penaliza sobre una nota ya penalizada. Hay una prueba dedicada a esto.

#### El caso del ensayo sin corregir

`question_usage_by_activity::get_total_mark()` devuelve **NULL** en cuanto una
pregunta queda en estado `needsgrading`, y `process_grade_submission()` copia
ese NULL a `quiz_attempts.sumgrades`. Consecuencia: en **todo examen con una
pregunta de ensayo** —el caso central de este proyecto, por el Cambio 1— al
entregar todavía no hay nota, y por tanto no hay nada sobre lo que descontar.

Esto se le escapó a la primera versión: `reconcile()` salía en silencio y el
descuento se perdía. El intento quedaba sin penalizar, sin rastro de por qué, y
las pruebas unitarias no lo veían porque todas usaban preguntas de
verdadero/falso, que se corrigen solas.

El comportamiento correcto es en dos tiempos:

1. **Al entregar** se registra el retraso y el porcentaje con `timeapplied = 0`
   (estado *pendiente*). La revisión avisa: "se aplicará un 10% en cuanto se
   califiquen las preguntas de corrección manual".
2. **Al corregir el ensayo**, el observer de `question_manually_graded` vuelve a
   llamar a `reconcile()` y esta vez sí hay nota sobre la que aplicarlo.

Además se observa `attempt_submitted` y no solo `attempt_graded`: el segundo no
es fiable cuando queda algo por corregir. Cubierto por
`test_penalty_survives_pending_manual_grading`.

Y como red de seguridad, **la página de revisión reconcilia antes de leer la
bitácora**. Depender solo de los observers deja un hueco real: `db/events.php`
únicamente se relee al actualizar el plugin, así que una instalación que no haya
corrido el upgrade se queda con los observers antiguos y el síntoma es el peor
posible —una entrega tardía sin descuento y sin ninguna señal de por qué—.
`reconcile()` es idempotente y no escribe nada si no hay nada que cambiar, así
que la llamada sale gratis en el caso normal y repara el estado en el que no lo
es. La nota que se ve al revisar es siempre la correcta, venga de donde venga.

### 5.5 Visibilidad

| Momento | Qué ve el alumno |
|---|---|
| Antes de empezar (`view.php`) | `description()` de la regla: el límite de tiempo y "cuando se acabe podrás seguir respondiendo X más, con un N% de descuento". |
| Al pulsar "Intentar" | Confirmación previa, heredada de `quizaccess_timelimit`, más la nota de la prórroga. |
| Respondiendo, antes de la prórroga (`attempt.php`) | Aviso informativo **con cuenta atrás viva**: "te queda mm:ss de tiempo normal; después, X de prórroga con un N% de descuento". |
| Respondiendo, ya en prórroga (`attempt.php`) | El mismo aviso pasa a advertencia y **el temporizador del core se marca en rojo** con la etiqueta "Prórroga −N%". La transición ocurre en el segundo exacto, sin recargar. |
| En el resumen antes de enviar (`summary.php`) | El mismo aviso. |
| Al revisar, con todo corregido (`review.php`) | Desglose: nota bruta, penalización aplicada y nota final. |
| Al revisar, con el ensayo sin corregir (`review.php`) | Aviso de descuento **pendiente**: se anuncia el porcentaje aunque todavía no haya nota que descontar. |

Los tres últimos se inyectan con el hook
`\core\hook\output\before_standard_top_of_body_html_generation`. La tabla
resumen de la revisión no admite filas de reglas de acceso: solo del
*comportamiento* de las preguntas
(`quiz_attempt::get_additional_summary_data()` delega en el question usage).

El aviso durante el intento es **vivo**. El HTML que pinta el servidor ya es
correcto en el instante del render y funciona con JavaScript desactivado, pero
se quedaría congelado: un alumno quieto en la misma pregunta cruzaría el límite
sin enterarse. El módulo `amd/src/grace_notice.js` lo refresca cada segundo:

- Lo recoloca dentro de la región principal. El hook lo inyecta al principio
  del `<body>`, o sea por encima de la cabecera: con algo de scroll el aviso
  queda fuera de pantalla, que es justo donde no sirve. Al entrar en la
  prórroga además se queda fijo (`position: sticky`) mientras se responde.
- Ancla la cuenta atrás a la **hora del servidor** (`serverNow` desplazado), no
  a la del navegador. El veredicto de la penalización lo dicta el servidor; un
  aviso que discrepara del descuento real sería peor que no tenerlo.
- Respeta el mismo **margen de cortesía** (`tolerance`) que aplica
  `penalty_manager`: no anuncia una penalización que luego no se va a cobrar.
- Al entrar en la prórroga añade `.gracepenalty-timer-grace` a `#quiz-timer`.
  No toca su texto ni su cuenta atrás —es del core—, solo lo colorea y le
  cuelga la etiqueta del descuento. Si el tema no lo renderiza, no pasa nada.
- Si el JS falla, el aviso estático del servidor sigue en pantalla:
  degradación, no pantalla en blanco.

El estado (`normal` / `grace` / `submitting`) se escribe en
`data-gracepenalty-state` del contenedor, que es sobre lo que asserta la suite
E2E: comprueba que la transición ocurre **sin navegar**, que es lo único que
distingue un aviso vivo de uno pintado en el render.

Además, cada descuento dispara el evento
`\quizaccess_gracepenalty\event\penalty_applied`, así que queda registrado en
*Informes → Registros*: un cambio automático de calificación tiene que ser
auditable desde la interfaz.

## 6. Base de datos

| Tabla | Contenido |
|---|---|
| `quizaccess_gracepenalty` | Ajustes por cuestionario: activada, duración de la prórroga, porcentaje, modo y tope. |
| `quizaccess_gracepenalty_att` | Bitácora por intento: segundos de retraso, porcentaje aplicado, nota bruta y nota resultante. |

## 7. CLI

> **Una línea por comando, a propósito.** En PowerShell la continuación de línea
> es backtick (`` ` ``), no la barra invertida de bash: un `\` al final de la
> línea acaba en `Could not open input file: \`.

```powershell
# Estado: configuración efectiva y penalizaciones aplicadas
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --status

# Reaplicar el descuento (idempotente)
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --reconcile --quiz=3

# Cerrar YA los intentos vencidos, sin esperar al cron (lo usa la suite e2e)
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --run-overdue

# Por que este intento se penalizo (o no): vencimiento nominal, retraso y veredicto
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --attempt=1

# Ayuda
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --help
```

### El detalle del symlink

`__DIR__` **resuelve los enlaces simbólicos**. Como el plugin real vive en
`/plugins/quiz/accessrule/gracepenalty` y solo está enlazado dentro del dirroot,
`dirname(__DIR__, 5)` acaba en `/`, no en `/bitnami/moodle`, y el clásico
`require(__DIR__ . '/../../../../../config.php')` muere con:

```
Failed to open stream: No such file or directory
```

El script busca `config.php` en varias rutas candidatas, empezando por
`$_SERVER['SCRIPT_FILENAME']`, que **sí** conserva el enlace tal y como se
invocó. Como último recurso acepta `MOODLE_DIRROOT=/ruta/a/moodle`. Es el mismo
patrón que usa `local/quiz_tools/cli/diagnose.php`.

## 8. Pruebas

```powershell
docker compose exec moodle php /bitnami/moodle/admin/tool/phpunit/cli/init.php
docker compose exec moodle vendor/bin/phpunit --testsuite quizaccess_gracepenalty_testsuite
```

| Prueba | Qué garantiza |
|---|---|
| `test_the_attempt_deadline_is_extended_by_the_grace_period` | **La prueba central.** El vencimiento efectivo pasa de 600 s a 1500 s, comprobado a través de `access_manager`, que es quien decide. Si esto se rompe, el alumno no puede seguir respondiendo. |
| `test_the_time_limit_rule_is_superceded` | La sustitución de `quizaccess_timelimit` sigue en pie, y su aviso se hereda. |
| `test_make_returns_null_without_a_time_limit` | Sin límite no se instancia la regla ni se sustituye a nadie. |
| `test_validation_requires_autosubmit` / `..._a_time_limit` | Las combinaciones imposibles se rechazan al guardar. |
| `test_compute_penalty_fixed/progressive` | La aritmética, incluido el minuto empezado y el tope. |
| `test_penalty_applied_and_pushed_to_gradebook` | El descuento llega al libro de calificaciones, no solo a la tabla del intento. |
| `test_on_time_attempt_is_not_penalised` | Sin falsos positivos. |
| `test_reconcile_is_idempotent` | Cinco reconciliaciones = una. |
| `test_penalty_is_reapplied_after_core_recalculation` | El caso del Cambio 1: corregir un ensayo no borra ni duplica el descuento. |
| `test_disabling_the_rule_reverts_the_grade` | Apagar la regla devuelve la nota original. |
| `test_settings_roundtrip_through_access_manager` | Los nombres del formulario y los alias de `get_settings_sql()` no se desalinean (fallo silencioso clásico). |

## 9. Limitaciones conocidas

- Solo actúa sobre exámenes **con límite de tiempo** y en modo `autosubmit`. El
  formulario lo valida; el CLI (`--status`) marca los mal configurados.
- Sustituir a `quizaccess_timelimit` implica que **ninguna otra regla puede
  sustituirla a la vez**. Hoy ningún plugin del catálogo lo hace, pero si en el
  futuro conviviera con uno que sí, ganaría el orden de carga. Sería el primer
  sitio donde mirar.
- El margen de cortesía (`tolerance`, 5 s por defecto) es deliberado: una
  entrega que se pasa 3 s no se penaliza. Es la respuesta correcta, pero se
  presta a leerse como un fallo — conviene tenerlo presente al validar a mano,
  y la suite E2E lo supera a propósito para que su caso sea de verdad tardío.
- El descuento se aplica sobre la nota del intento, así que en la revisión la
  suma de marcas por pregunta no cuadra con el total. Mitigado con el desglose.
- El auto-envío al final de la prórroga llega por el temporizador del navegador
  si el alumno sigue conectado, y por el cron si se fue. Sin cron corriendo, un
  intento abandonado a medias se cierra en la siguiente pasada, no al segundo.
