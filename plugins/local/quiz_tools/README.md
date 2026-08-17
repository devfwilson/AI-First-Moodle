# local_quiz_tools

Plugin `local` que implementa los Cambios 1, 2 y 3 de la prueba técnica sin
tocar el core de Moodle. Esta fase entrega los **Cambios 1 y 2**.

Probado contra Moodle 5.0.2 + PostgreSQL 17.5 (el stack de `docker-compose.yml`).

---

## 1. Instalación

El `docker-compose.yml` ya monta `./plugins` en `/plugins` dentro del contenedor
y crea el symlink `/bitnami/moodle/local/quiz_tools`. Solo hay que reiniciar y
correr el upgrade:

```bash
docker compose restart moodle

# Verificar que el symlink existe
docker compose exec moodle ls -l /bitnami/moodle/local/

# Instalar el plugin (crea la tabla local_quiz_tools_focus)
docker compose exec moodle php /bitnami/moodle/admin/cli/upgrade.php --non-interactive

# Los hooks (db/hooks.php) están cacheados: purgar es obligatorio
docker compose exec moodle php /bitnami/moodle/admin/cli/purge_caches.php
```

Alternativa por interfaz: entrar como admin a http://localhost:8080 y Moodle
detecta el plugin nuevo y ofrece instalarlo.

Verificar la tabla desde pgAdmin o psql:

```bash
docker compose exec postgres psql -U moodle -d moodle -c "\d mdl_local_quiz_tools_focus"
```

## 2. Cómo obtener la API key de Gemini

**URL: https://aistudio.google.com/apikey**

1. Iniciá sesión con una cuenta de Google.
2. Aceptá los términos de Google AI Studio (solo la primera vez).
3. Clic en **Create API key** / *Crear clave de API*.
4. Elegí un proyecto de Google Cloud existente o dejá que cree uno nuevo
   (**Create API key in new project** es lo más rápido; no hace falta activar
   facturación para el nivel gratuito).
5. Copiá la clave — empieza con `AIza...`. **Se muestra una sola vez.**
6. En Moodle: *Administración del sitio → Extensiones → Locales →
   Herramientas de Examen*, o directo a
   `http://localhost:8080/admin/settings.php?section=local_quiz_tools`.
7. Pegala en **API key de Gemini** y guardá.

Notas:

- La clave **no** se guarda en el repositorio. Vive en `mdl_config_plugins` y el
  campo del formulario es `configpasswordunmask`, así que no se muestra en claro.
- El nivel gratuito tiene límites por minuto y por día; se consultan en
  https://aistudio.google.com/rate-limit. Para una demo y una suite E2E sobran.
- Si la clave se filtra, se revoca desde la misma pantalla de AI Studio.

Probar la clave sin pasar por Moodle:

```bash
curl https://generativelanguage.googleapis.com/v1beta/interactions \
  -H "Content-Type: application/json" \
  -H "x-goog-api-key: TU_API_KEY" \
  -d '{"model":"gemini-3.6-flash","input":"Responde solo: ok"}'
```

## 3. Estructura de archivos

| Ruta | Qué hace |
|---|---|
| `version.php` | Metadatos, dependencia de `mod_quiz`. |
| `settings.php` | Ajustes de admin: API key, modelo, endpoint, interruptores. |
| `lib.php` | Callback legacy `before_footer` (solo Moodle < 4.4). |
| `db/hooks.php` | Suscripción a `before_footer_html_generation` (Moodle ≥ 4.4). |
| `db/install.xml` | Tabla `local_quiz_tools_focus`. |
| `db/access.php` | Capacidades `:trackfocus`, `:viewfocus`, `:useaigrader`. |
| `db/events.php` | Observer de `attempt_deleted` (limpieza). |
| `ajax.php` | Los dos endpoints POST. |
| `classes/hook_callbacks.php` | Decide qué JS inyectar en cada página. |
| `classes/focus_tracker.php` | Acceso a la tabla (upsert atómico). |
| `classes/ai/gemini_client.php` | Cliente HTTP contra Gemini. |
| `classes/event/observer.php` | Borra el conteo al borrar el intento. |
| `classes/privacy/provider.php` | API de privacidad (RGPD). |
| `amd/src/focus_tracker.js` | Cambio 2 — detector de foco. |
| `amd/src/ai_grader.js` | Cambio 1 — panel de sugerencia. |
| `amd/build/*.min.js` | Módulos AMD compilados (nombrados + minificados). |
| `lang/en`, `lang/es` | Cadenas. |
| `tests/` | PHPUnit: contador de foco y parseo de respuestas de IA. |

## 4. Cambio 2 — pérdida de foco

**Flujo:** `visibilitychange` / `blur` → POST `ajax.php?action=focusloss` →
`focus_tracker::register_loss()` → `UPDATE ... SET focus_losses = focus_losses + 1`.

Decisiones que importan:

- **El navegador nunca envía el total**, solo el evento. El contador vive en el
  servidor. Manipular el JS solo permite inflarse el propio número, nunca bajarlo.
- **`document.hasFocus()` antes de contar un `blur`.** El editor por defecto de
  Moodle 5 (TinyMCE) es un *iframe*: hacer clic dentro del cuadro de respuesta
  dispara `blur` en la ventana padre sin que el alumno haya salido a ningún
  lado. Sin este chequeo el contador se dispara justo en las preguntas de
  ensayo, que es donde más caro sale un falso positivo.
- **Anti-rebote de 1 s**: cambiar de pestaña dispara `blur` *y*
  `visibilitychange` casi a la vez; sin la ventana contaría doble.
- **Índice UNIQUE sobre `attemptid`** + insert-first con `catch (dml_exception)`.
  `$DB->execute()` siempre devuelve `true` y no reporta filas afectadas, así que
  "UPDATE y si no afectó nada inserto" es imposible de implementar sin perder
  incrementos en concurrencia.
- **Se excluyen las vistas previas** (`is_preview()`): no son datos reales y
  además Moodle las purga, lo que dejaría filas huérfanas.
- **El contador es visible para el alumno** (configurable). La transparencia
  hace la medida defendible ante un reclamo.

## 5. Cambio 1 — calificación con IA

**Flujo:** botón en cada pregunta de ensayo → POST `ajax.php?action=aigrade`
con `(qubaid, slot)` → el servidor lee enunciado y respuesta de la base →
Gemini con *structured output* → `{mark, feedback, rationale}` → el docente
decide si aplica la nota y/o el comentario.

Decisiones que importan:

- **Desviación consciente del enunciado**: el endpoint NO recibe el enunciado ni
  la respuesta desde el navegador. Recibe `(qubaid, slot)` y los lee de la base.
  Si el texto viniera del cliente, cualquiera con sesión abierta podría enviar
  contenido arbitrario al proveedor a costa de nuestra cuota, y el puntaje
  máximo sería falsificable.
- **`qubaid` es `quiz_attempts.uniqueid`, no `quiz_attempts.id`.** Es el número
  que Moodle usa en `div#question-{qubaid}-{slot}` y en los campos
  `q{qubaid}:{slot}_-mark`. Confundirlos es el error clásico aquí.
- **Los `id` del DOM llevan dos puntos**, que es carácter ilegal en un selector
  CSS de id: `document.querySelector('#q12:3_-mark')` lanza excepción. El JS usa
  `getElementsByName()`.
- **Structured output** (`response_format.schema`): el modelo devuelve JSON
  validado contra un esquema. Aun así hay un parser tolerante a bloques
  ```` ```json ```` y a prosa alrededor, porque los modelos se desvían.
- **La nota se acota en el servidor** a `[0, maxmark]`. Nunca se confía en el rango
  que devuelve el modelo.
- **El feedback se inserta como texto, no como HTML.** El modelo leyó la
  respuesta del alumno; un alumno podría intentar inyección de prompt para colar
  marcado en el editor del docente y, al guardar, en `question_attempt_steps`.
- **La IA nunca guarda nada.** Escribe en los campos del formulario; guardar es
  un clic explícito del docente.

## 6. Inyección del JS: hook vs lib.php

Moodle 4.4 deprecó el callback `<plugin>_before_footer()` en favor del hook
`\core\hook\output\before_footer_html_generation`. En 5.0 el callback legacy
**sigue disparándose**, pero emite un aviso `DEBUG_DEVELOPER`.

El plugin declara **los dos**:

| Moodle | Qué se ejecuta | Aviso de deprecación |
|---|---|---|
| ≥ 4.4 | `db/hooks.php` → `hook_callbacks::before_footer_html_generation()` | No |
| 4.2 – 4.3 | `lib.php` → `local_quiz_tools_before_footer()` | No aplica |

No se duplica: `\core\hook\manager::is_deprecating_hook_present()` detecta la
suscripción al hook y descarta el callback legacy en silencio.

**Detección de página** (ni `attempt.php` ni `report.php` llaman a
`set_pagetype()`, así que el pagetype se deriva del script):

| Página | pagetype | Condición extra |
|---|---|---|
| Intento del alumno | `mod-quiz-attempt` | dueño del intento, no finalizado, no preview |
| Calificación manual | `mod-quiz-report` | `?mode=grading` **y** `?slot=N` |

Todos los informes del quiz comparten `mod-quiz-report`, por eso hace falta
mirar `mode`. Y `slot` no va en `$PAGE->url`: hay que leerlo con
`optional_param()`.

## 7. Módulos AMD sin grunt

Moodle sirve los módulos por `lib/requirejs.php`, que **exige que exista
`amd/build/<modulo>.min.js`** aunque el sitio esté en modo desarrollo. Sin ese
archivo la petición devuelve 404.

Este plugin trae `amd/build/*.min.js` ya compilados: `define()` nombrado y
minificados con terser. No hay `.map` a propósito, así que:

- **modo desarrollo** (`$CFG->cachejs = false`): se sirve `amd/src/*.js`,
  legible y depurable;
- **producción**: se sirve el build minificado.

Para regenerarlos con la cadena oficial, desde la raíz de Moodle:

```bash
npx grunt amd --root=local/quiz_tools
```

## 8. Verificación manual

**Cambio 2**

1. Entrar como alumno y empezar un intento.
2. Cambiar de pestaña 3 veces → aparece la píldora "Cambios de pestaña: 3".
3. Comprobar en la base:
   ```sql
   SELECT * FROM mdl_local_quiz_tools_focus;
   ```
4. Hacer clic dentro del editor de la respuesta → el contador **no** debe subir.

**Cambio 1**

1. Como docente: *Examen → Resultados → Calificación manual*.
2. Elegir una pregunta de ensayo con respuestas → *Calificar*.
3. Clic en **Sugerir nota con IA** → aparecen nota, justificación y comentario.
4. **Aplicar nota** rellena el campo de puntaje; **Insertar retroalimentación**
   escribe en el editor.
5. *Guardar y siguiente* persiste lo que el docente haya aceptado.

**Tests unitarios** (requieren un Moodle con PHPUnit inicializado):

```bash
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite local_quiz_tools_testsuite
```

## 9. Pendiente para la Fase 3

- Inyectar la columna de pérdidas de foco en el informe de intentos del docente
  (`focus_tracker::get_counts()` ya está lista para eso, sin N+1).
- Cambio 3: observer de `attempt_submitted` + adhoc task con reintentos hacia el
  `webhook-receiver`.
- Rate limit por usuario en `action=aigrade` para no quemar la cuota de Gemini.
