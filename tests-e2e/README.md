# tests-e2e/ — Fase 5 · Suite Playwright

Automatiza los **12 flujos del scope** del módulo Quiz y los **4 cambios del mes**,
con seeder/teardown PHP vía Docker (APIs de Moodle, sin tocar el core).

## Prerrequisitos

1. Stack levantado (`docker compose up -d`) y Moodle healthy.
2. Volume `/e2e-php` montado (está en `docker-compose.yml`). Si el contenedor
   ya corría antes de añadir el volume:

```powershell
docker compose up -d moodle
```

## Los tres comandos

```powershell
cd tests-e2e
npm install

npm run seed       # 1) siembra el entorno
npm test           # 2) corre la suite y LO DEJA EN PIE para revisar a mano
npm run teardown   # 3) borra todo, cuando la revisión humana terminó
```

Hay un cuarto comando, de diagnóstico y **solo lectura**:

```powershell
npm run inspect    # vuelca en JSON el estado REAL del entorno (BD, no pantalla)
```

Sirve para saber, cuando algo falla, si el problema está en la interfaz o en los
datos: si aquí el intento aparece `finished` con su nota, el fallo es de la
pantalla; si no, es del flujo.

Tanto el seeder como el teardown imprimen **bitácora paso a paso** mientras
trabajan (por STDERR; el JSON que consumen los scripts va por STDOUT, para que
una llave en un mensaje no pueda romper el arranque de la suite).

`npm test` siembra solo si falta `.runtime/seed.json`, así que en la práctica
basta con `npm test` → revisar → `npm run teardown`.

### Por qué test y teardown son comandos separados

La suite **no borra nada al terminar**. Al acabar `npm test` el curso, los
usuarios y los intentos siguen ahí, y la consola imprime las credenciales:
podés entrar como `profesor1` o `estudiante1` y comprobar con tus propios ojos
lo que las pruebas afirman (la alerta de foco, la penalización del 10%, la
sugerencia de la IA, las filas en la BD). Esa es la constancia de que la corrida
fue real. Cuando terminás de mirar, `npm run teardown` deja la instancia como
estaba.

## Qué siembra el seeder (y nada más)

| Artefacto | Nombre | Para qué |
|---|---|---|
| Curso (1) | `QA-EXAMENES` — Curso QA Exámenes | contenedor de todo |
| Usuarios (2) | `profesor1` / `estudiante1` — contraseña `Moodle1*` | los dos roles del scope |
| Examen 1 | `Examen Demo` — V/F + **ensayo** + opción múltiple, 45 s de límite, prórroga 60 s con 10 %, 3 intentos | los 4 cambios del mes y la corrección manual |
| Examen 2 | `Examen con Contraseña` — opción múltiple + respuesta corta + numérica + **1 aleatoria**, contraseña `secreto123`, ventana 17/08/2026 – 30/08/2026, sin límite, 3 intentos | flujos 3, 4, 6, 8, 9 y 12 |
| Banco | 6 tipos: truefalse, essay, multichoice, shortanswer, numerical, match | flujo 2 |
| Comodines | categoría `Comodines E2E`, 2 verdadero/falso equivalentes | pozo del sorteo aleatorio |

**Revisión (ambos exámenes).** El alumno ve su calificación y puede revisar su
intento al terminar, pero **no** ve cuál era la respuesta correcta. Se apaga en
los tres momentos, no solo en "inmediatamente después": esa ventana dura 2
minutos, así que restringir solo esa haría que el mismo test pasara o fallara
según lo cargada que estuviera la máquina.

**Por qué el ensayo solo va en el Examen Demo.** Con una pregunta de corrección
manual, `sumgrades` es NULL al entregar —el core no calcula la nota mientras
algo esté en `needsgrading`— y no habría nota exacta que afirmar. El Examen
Demo lo necesita (es lo que ejercita el Cambio 1 y el flujo 10); el segundo se
autocalifica entero y por eso su nota esperada es un número, no un "más o
menos".

**Por qué los comodines son dos preguntas equivalentes.** La ranura aleatoria
sortea, así que el spec no sabe qué le va a tocar. Si el pozo tuviera preguntas
distintas, la nota esperada dejaría de ser predecible y el assert de
autocalificación habría que aflojarlo hasta no probar nada. Con dos verdadero/
falso que se responden igual y valen lo mismo, el sorteo sigue siendo real y la
nota final sigue siendo exacta.

Los nombres son **fijos**, no llevan tag por corrida: cada `npm run seed`
reemplaza al anterior en vez de acumular cursos y usuarios. El inventario vive
en un solo sitio, `php/names.php`, que comparten seeder y teardown.

## Qué borra el teardown (y qué no)

**Solo borra lo que lleva su marca.** Cada candidato tiene que cumplir dos
condiciones a la vez: nombre exacto (`QA-EXAMENES`, `profesor1`, `estudiante1`)
**y** `idnumber = E2E-QA-SEED`, que solo escribe el seeder. Un `profesor1`
creado a mano no lleva la marca y sobrevive al teardown.

Los barridos por patrón (`e2e%`) quedan detrás de una opción explícita:

```powershell
npm run teardown -- --legacy   # además, restos de la versión con tag por corrida
```

Un patrón no distingue lo propio de lo ajeno, así que no se ejecuta por defecto
ni cuando el seeder limpia antes de sembrar.

`npm run teardown` elimina:

- El curso, sus **dos** exámenes, el banco de preguntas (incluida la categoría
  de comodines y la ranura aleatoria), los intentos y las notas.
- Las **anulaciones** que crea la suite: `quiz_overrides` (flujo 11) y las filas
  de `grade_grades` con nota puesta a mano. Se borran y se **cuentan** antes de
  borrar el curso: un resumen que dijera "0 anulaciones" habiendo creado una
  sería un resumen que miente.
- Los dos usuarios con **borrado duro**: `delete_user()` solo marca
  `deleted = 1`, así que después se elimina la fila de `mdl_user` y sus
  satélites (preferencias, matrículas, role_assignments, sesiones, log).
- Las filas de las tablas de los plugins, que `delete_course()` no toca:
  `mdl_local_quiz_tools_focus`, `mdl_local_quiz_tools_wh_logs`,
  `mdl_quizaccess_gracepenalty`, `mdl_quizaccess_gracepenalty_att`.
- Las filas **huérfanas** de esas tablas (intentos o exámenes ya inexistentes).
- La configuración que activó el seeder — y solo esa: si Moodle ya tenía la key
  de Gemini puesta a mano, no se toca (el seeder anota en
  `local_quiz_tools/e2eseededconfig` qué ajustes puso él).
- El historial del receptor de webhooks. Primero por `DELETE /deliveries`; si el
  contenedor que corre es anterior a ese endpoint —lo normal justo después de
  tocar el receptor, porque Node no recarga solo— el teardown **reinicia el
  servicio**, que al tener el historial en memoria arranca en cero. Si el
  receptor no responde, el resumen lo dice en mayúsculas en vez de darlo por
  limpio.
- `.runtime/seed.json`.

Nunca toca el curso del sitio, ni el usuario admin, ni el guest.

## Tiempos del examen demo (y el margen de cortesía)

Acelerados para CI: **45 s** límite + **60 s** prórroga (override en `.env`).

`quizaccess_gracepenalty` tiene además un **margen de cortesía** (`tolerance`,
5 s por defecto) por debajo del cual **no penaliza a propósito**. El seeder lo
lee del plugin y lo publica en `seed.json` como `toleranceSeconds`, y
`waitPastNominalLimit()` lo supera con holgura.

Esto no es un detalle menor: la versión anterior esperaba `límite + 2 s`, la
entrega caía dentro de la tolerancia, el plugin hacía lo correcto —no
descontar— y el spec pasaba en verde porque no comprobaba la penalización. Un
intento de 48 s con límite de 45 s se quedaba sin descuento y parecía un bug del
plugin.

Al corregir eso salió a la luz un fallo real del plugin, que ningún test veía:
con una pregunta de **ensayo**, al entregar `sumgrades` es NULL —el core no
calcula la nota mientras algo esté en `needsgrading`— y el descuento se perdía
en silencio. Ahora el retraso queda registrado como *pendiente* al entregar y se
aplica al corregir el ensayo. La suite lo cubre en dos puntos:

- **Intento 1** entrega dentro de la prórroga y comprueba el aviso vivo.
- **"La revisión reconoce la entrega tardía"** asserta el aviso de descuento
  pendiente.
- **Intento 2** asserta lo contrario (sin retraso, sin aviso), que es lo que
  descarta un plugin que penalizara siempre.
- **Test del profesor con IA** acepta la sugerencia de Gemini sobre *ese mismo*
  intento tardío (se le pasa su URL de revisión; si no, se corregiría el primer
  ensayo pendiente de la lista, que es un orden que no controlamos). Si Gemini
  no responde, anota un skip **con el texto de estado del panel**, para que el
  motivo quede por escrito.
- **Calificación manual del ensayo** (flujo 10 del scope) corrige el ensayo por
  `comment.php` sin depender de ningún servicio externo. Existe porque el paso
  anterior puede saltarse: sin nota no hay nada sobre lo que aplicar la
  penalización, y la verificación del Cambio 4 se quedaba colgando de que la API
  respondiera.
- **"El descuento queda aplicado sobre la nota final"** asserta la aritmética:
  nota final = nota bruta × (1 − porcentaje).

### Dos trampas que producían verdes falsos

**La espera tras entregar terminaba una pantalla antes.** `submitAttempt()`
esperaba `/(review|summary|view)\.php/`, y la ruta de entrega pasa por
`summary.php` (el resumen previo) antes de llegar a `review.php`. La condición
se cumplía ya en el resumen, así que `page.url()` devolvía la del resumen y todo
lo que venía después miraba la página equivocada: el aviso de penalización no
aparecía —en el resumen no se pinta, y con razón— y la comprobación de "sin
descuento" del alumno modelo daba verde porque ahí tampoco hay ningún aviso.
Ahora la espera excluye el resumen y la función **devuelve la URL de la
revisión**, con salida por la tabla de intentos si las opciones de revisión no
permitieran verla al terminar.

**El estado compartido no sobrevivía a un fallo.** Playwright descarta el worker
y arranca otro en cuanto un test falla, para que ningún estado contaminado se
propague. Eso se llevaba por delante la variable con la URL del intento tardío,
y los tests siguientes se saltaban alegando "depende del Intento 1" cuando el
Intento 1 había pasado — un diagnóstico que apuntaba al sitio equivocado. Ahora
va en `.runtime/demo-state.json`, que sobrevive al reinicio.

Los tests del demo comparten estado en Moodle y corren en orden de declaración
con un solo worker, pero **no** usan `describe.serial`: con serial, el primer
fallo salta todos los demás y una regresión en la penalización dejaría sin
ejecutar la cobertura de la IA y del alumno modelo, que son independientes. Cada
test declara lo que necesita y se salta solo si no lo tiene, así una corrida
siempre informa de todo lo que puede.

## Asserts sobre la base de datos, no sobre píxeles

`php/inspect.php` es un CLI de **solo lectura** que publica en JSON el estado
real del entorno: configuración efectiva de cada examen (incluida la matriz de
opciones de revisión decodificada), ranuras distinguiendo las fijas de las
aleatorias, intentos con su estado, duración, `sumgrades`, ranuras marcadas
"para revisar" y pendientes de corrección, notas del libro, anulaciones y las
filas de los tres cambios que tocan base de datos.

Existe porque una suite que solo mira el HTML demuestra que la interfaz *dice*
algo, no que *haya pasado*: «la tabla del informe es visible» pasa igual con la
tabla vacía. Ejemplos de lo que permite afirmar:

| En vez de… | Se afirma… |
|---|---|
| "hay una tabla de intentos" | `state = 'finished'`, `sumgrades = 5`, `preview = 0` |
| "se marcó la bandera" | `question_attempts.flagged = 1` en la ranura 2 |
| "el examen se auto-envió" | `timefinish − timestart ≈ límite`, sin clics de por medio |
| "se anuló la nota" | `grade_grades.overridden > 0` y `finalgrade = 8` |
| "hay una ranura aleatoria" | existe `question_set_references` para esa ranura |
| "el webhook llegó" | fila en `wh_logs` con `status = success` y HTTP 2xx |

## Gemini (Cambio 1)

1. **Camino normal**: `docker-compose.yml` pasa `API_KEY_GEMINI` del `.env` raíz
   al contenedor como `LQT_GEMINI_API_KEY`, y
   `docker/moodle/init/20-quiz-tools-webhook.sh` la escribe en
   `local_quiz_tools/geminiapikey` al arrancar. Cero pasos manuales.
2. Si el seeder se ejecuta contra una instancia levantada antes de ese arreglo y
   Moodle no tiene key, la inyecta él desde `API_KEY_GEMINI` (y lo anota en
   `local_quiz_tools/e2eseededconfig` para revertirlo en el teardown).
3. Si tampoco hay key → el test del profesor **aserta el panel IA** y anota skip
   documentado (no falla la suite).

La key **nunca** se imprime en claro: los logs enseñan longitud y últimos 4
caracteres, porque estos logs acaban en capturas de pantalla.

## Webhook (Cambio 3)

`src/webhook.ts` hace polling a `http://localhost:3000/deliveries` cada **5 s**
hasta **60 s**, disparando `admin/cli/cron.php` en cada ciclo (adhoc task).

## Mapa de cobertura

La suite imprime esta misma tabla al terminar (`printCoverageMap()`), para que
el reporte de cobertura salga de la corrida y no de un documento que envejece.

| Flujo PDF | Spec | Qué se afirma de verdad |
|---|---|---|
| 1 Crear y configurar examen | `01-quiz-setup` | el formulario refleja límite (convertido desde su unidad), intentos y método de calificación, y la BD dice lo mismo |
| 2 Banco (6 tipos) | `01-quiz-setup` | los 6 tipos existen y se listan en el banco |
| 3 Añadir del banco **y aleatorias** | `01-quiz-setup` | ranuras fijas + ≥1 con `question_set_references`; la suma de puntuaciones cuadra con la nota esperada |
| 4 Opciones de revisión | `04-student-attempt` | con "Respuesta correcta" apagada, el bloque `.rightanswer` **no existe**, y sí la puntuación |
| 5 Vista previa | `01-quiz-setup` | el intento queda registrado con `preview = 1` |
| 6 Iniciar / responder / navegar / marcar | `04-student-attempt` | se contestan los 4 tipos (incluido el sorteado), se navega por el bloque lateral, se vuelve atrás y **la respuesta sigue ahí**, y la bandera aparece en `question_attempts.flagged` |
| 7 Timer y auto-envío | `00-demo` + `05-timer-autosubmit` | el Intento 1 se pasa del límite y ve el aviso cambiar a prórroga sin recargar; el spec 05 lee el rastro (`secondslate`, duración) y la configuración |
| 8 Enviar intento | `00-demo` + `04-student-attempt` | entrega real por resumen y confirmación |
| 9 Calificación automática | `04-student-attempt` | `sumgrades` exacta, 0 respuestas pendientes, nota en `quiz_grades` |
| 10 Ver intentos / calificar / **recalificar** | `06-teacher-grading-reports` + `00-demo` | el informe trae nombre y notas; la recalificación masiva **no altera las notas ni pierde la penalización del Cambio 4** |
| 11 Anulaciones e informes | `08-overrides-reports` | anulación de examen en `quiz_overrides`, anulación de nota en el libro, e informe de respuestas mostrando **lo que el alumno escribió** |
| 12 Contraseña y fechas | `04-student-attempt` | la ventana por sus fechas exactas; con contraseña incorrecta **no nace ningún intento**, con la correcta sí |
| Cambios 1–4 | `00-demo-four-changes` | además de la pantalla: `focus_losses`, `wh_logs` con HTTP 2xx y `gracepenalty_att` con el descuento aplicado |

### Lo que queda fuera, y por qué

La suite está calibrada para correr en pocos minutos, así que dos cosas se
quedan deliberadamente en el plan manual en vez de gastar esperas de reloj:

- **Auto-envío con el navegador cerrado.** El temporizador ya se demuestra en
  el Intento 1 de la demo, que se pasa del límite y ve el aviso cambiar de fase
  en vivo. Rendir otro intento sólo para ver el envío automático son 40-100 s de
  espera para volver a probar el mismo reloj. **Plan manual** (~3 min): empezar
  un intento en el Examen Demo, cerrar la pestaña, esperar el vencimiento de la
  prórroga y comprobar en el informe que quedó entregado.
- **Calidad de la sugerencia de la IA.** La suite comprueba que el panel
  aparece, llama al proveedor y que la nota sugerida se puede aplicar. Que la
  nota sea *razonable* es criterio humano.

Fuera de la ventana 17/08/2026 – 30/08/2026 el segundo examen está cerrado por
diseño: los specs que necesitan entrar se **saltan diciendo exactamente eso**,
en vez de fallar culpando a la contraseña.

## Verificación humana (~2 h del 40 h → 2 h)

Tras `npm test`, con el entorno todavía en pie:

1. Profesor → informe de intentos: Intento 1 marcado por pérdida de foco (>3).
2. Profesor → calificación manual del ensayo: nota y feedback sugeridos por IA.
3. Estudiante → Intento 1 con penalización del 10 % por entregar en prórroga.
   Para verlo en vivo: empezá un intento y quedate quieto en una pregunta. Al
   agotarse los 45 s, sin recargar, el aviso pasa a rojo y el temporizador se
   marca con "Prórroga −10,0%".
4. pgAdmin http://localhost:5050 (`root@admin.com` / `admin`) → tablas
   `mdl_local_quiz_tools_focus`, `mdl_local_quiz_tools_wh_logs`,
   `mdl_quizaccess_gracepenalty_att`.
5. Receptor de webhooks: http://localhost:3000/deliveries

Y para cerrar: `npm run teardown`.
