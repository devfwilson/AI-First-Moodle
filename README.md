# Prueba Técnica — Moodle · QA automatizado AI-first

Entorno local reproducible para implementar los 4 cambios del módulo de exámenes
(`mod_quiz`) de Moodle 5.0.2 y automatizar su QA. **No se modifica el core de
Moodle en ningún punto.**


---

## 1. Requisitos

- Docker Desktop (Windows/macOS) o Docker Engine + Compose v2
- ~4 GB de RAM libres y ~3 GB de disco
- Puertos libres: `8080`, `8443`, `5050`, `5432`, `3000`
- Una API key de Gemini **solo** si se quiere probar el Cambio 1

## 2. Secuencia de ejecución, desde cero

Esta es la secuencia. Cinco pasos, sin nada manual dentro de Moodle salvo la
API key opcional del Cambio 1.

```powershell
cd "C:\2026\Prueba Técnica - Moodle"

# 1. Destruir cualquier entorno anterior, volúmenes incluidos.
#    Borra Moodle y su base de datos.
docker compose down -v

# 2. Levantar el stack completo (Moodle, PostgreSQL, pgAdmin, webhook-receiver)
docker compose up -d --build

# 3. ESPERAR a la instalación desatendida: 3 a 6 minutos.
#    Listo cuando aparece "** Moodle setup finished! **". Ctrl+C para salir.
docker compose logs -f moodle

# 4. Comprobar que todo está sano y que los DOS symlinks de plugin existen
docker compose exec moodle ls -l /bitnami/moodle/local /bitnami/moodle/mod/quiz/accessrule

# 5. Comprobar que los dos plugins quedaron instalados
docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/diagnose.php
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --status
```

El paso 4 tiene que mostrar estas dos líneas. Si falta alguna, nada de lo demás
puede funcionar:

```
lrwxrwxrwx  quiz_tools    -> /plugins/local/quiz_tools
lrwxrwxrwx  gracepenalty  -> /plugins/quiz/accessrule/gracepenalty
```

**No probar nada antes del paso 3.** Mientras corre la instalación Moodle
responde 500 o se queda colgado, y es fácil confundir eso con un fallo de los
plugins.

### 2.1 Por qué la secuencia es destructiva

Un subplugin nuevo toca cuatro cosas que Moodle cachea de forma agresiva o que
solo se resuelven al arrancar el contenedor:

1. El esquema de base de datos (`db/install.xml`).
2. El registro de event observers (`db/events.php`).
3. El registro de hooks de salida (`db/hooks.php`).
4. El **symlink**, que `docker/moodle/init/10-link-plugins.sh` solo crea al
   arrancar el contenedor, y solo si la carpeta del plugin ya tiene
   `version.php`.

`down -v` elimina las cuatro variables de golpe.

### 2.2 Alternativa no destructiva

Cuando ya hay datos que no se quieren perder (es el caso normal después del
primer arranque):

```powershell
docker compose restart moodle
docker compose logs moodle | Select-String "\[plugins\]"
docker compose exec moodle php /bitnami/moodle/admin/cli/upgrade.php --non-interactive
docker compose exec moodle php /bitnami/moodle/admin/cli/purge_caches.php
docker compose exec --user root moodle chown -R daemon:root /bitnami/moodledata
```

Sirve para cualquier cambio de código o de esquema en los plugins. El
`restart` solo hace falta si se ha añadido una carpeta de plugin nueva.

## 3. Accesos

| Servicio | URL | Usuario | Contraseña |
|---|---|---|---|
| Moodle | http://localhost:8080 | `admin` | `Admin*2026` |
| pgAdmin 4 | http://localhost:5050 | `root@admin.com` | `admin` |
| PostgreSQL (directo) | `localhost:5432` | `moodle` | `moodlepass` |
| Receptor de webhooks | http://localhost:3000 | — | — |

## 4. Estructura

```
Prueba Técnica - Moodle/
├── docker-compose.yml            # Stack completo (5 servicios + 1 opcional)
├── .env                          # Puertos, credenciales y tags de imagen
├── .gitignore
├── README.md
├── docker/
│   ├── moodle/
│   │   ├── cron.sh               # Runner de cron del perfil opcional "cron"
│   │   └── init/
│   │       ├── 10-link-plugins.sh        # Enlaza los plugins al dirroot
│   │       └── 20-quiz-tools-webhook.sh  # Preconfigura el webhook del Cambio 3
│   └── pgadmin/
│       └── servers.json          # Conexiones precargadas de pgAdmin
├── plugins/
│   ├── local/quiz_tools/                 # -> local_quiz_tools        (Cambios 1, 2, 3)
│   └── quiz/accessrule/gracepenalty/     # -> quizaccess_gracepenalty (Cambio 4)
├── webhook-receiver/             # Node.js + Express (receptor del Cambio 3)
└── tests-e2e/                    # Playwright (Fase 5)
    ├── php/seed.php + teardown.php
    ├── specs/                    # demo 4 cambios + cobertura scope
    └── src/                      # CLI helpers, webhook polling, pages
```
## 5. Decisiones técnicas del entorno

### 5.1 Bitnami dejó de ser gratis — usamos `bitnamilegacy/*` pineado

El **28 de agosto de 2025** Broadcom reestructuró el catálogo Bitnami: las
imágenes gratuitas salieron de Docker Hub. Hoy `bitnami/moodle` es un
repositorio **vacío** y todo el histórico se archivó en `bitnamilegacy/*`, sin
mantenimiento. Un `docker-compose.yml` con `image: bitnami/moodle:latest`
**no levanta**.

Decisión: usar el catálogo archivado con **tags exactos**, no `latest`.

| Servicio | Imagen |
|---|---|
| Moodle | `bitnamilegacy/moodle:5.0.2-debian-12-r2` |
| PostgreSQL | `bitnamilegacy/postgresql:17.5.0-debian-12-r20` |
| pgAdmin 4 | `dpage/pgadmin4:9.17` (oficial, sí mantenida) |

### 5.2 Los plugins se enlazan, no se montan dentro del dirroot

Lo intuitivo sería `./plugins/quiz_tools:/bitnami/moodle/local/quiz_tools`.
**Eso rompe el primer arranque.**

Bitnami persiste el dirroot completo en el volumen `/bitnami/moodle` y decide si
tiene que instalar Moodle preguntando *"¿está vacío este directorio?"*. Un
bind-mount lo deja no-vacío antes de que el entrypoint corra, Bitnami asume que
hay una instalación previa, intenta restaurarla y el bootstrap falla.

Solución:

1. `./plugins` se monta en **`/plugins`**, fuera del dirroot → el volumen sigue
   vacío en el primer arranque y la autoinstalación funciona.
2. `docker/moodle/init/10-link-plugins.sh` se monta en
   `/docker-entrypoint-init.d/`, el hook oficial de Bitnami que corre **después**
   de instalar Moodle y **antes** de levantar Apache, y crea los symlinks.

El script **no enlaza** una carpeta sin `version.php`: un directorio vacío
enlazado hace que `core\plugin_manager` escupa warnings en todas las páginas.

Ventaja secundaria: se edita el plugin en Windows y el cambio se ve en el
contenedor sin rebuild ni copia.

### 5.3 Consecuencia del symlink: `__DIR__` miente

`__DIR__` **resuelve los enlaces simbólicos**. Como los plugins viven de verdad
en `/plugins/...`, el clásico `require(__DIR__ . '/../../../config.php')` de un
script CLI no llega al dirroot y muere con `Failed to open stream`.

Los CLI de **ambos** plugins buscan `config.php` en varias rutas candidatas,
empezando por `$_SERVER['SCRIPT_FILENAME']`, que sí conserva el enlace tal y
como se invocó. Como último recurso aceptan `MOODLE_DIRROOT=/ruta/a/moodle`.

### 5.4 Dos plugins, no uno

- **Cambios 1, 2 y 3** viven en `local_quiz_tools`: endpoints AJAX, tablas
  propias, event observers y una adhoc task. Un plugin `local` es la capa
  correcta para todo eso.
- **Cambio 4** necesita **cambiar el vencimiento de un intento**, y esa decisión
  solo la toman las reglas de acceso: un plugin `local` podría descontar la
  nota, pero no alargar el examen. La capa correcta es un subplugin
  `quizaccess_*`, que Moodle obliga a vivir en `mod/quiz/accessrule/`. De ahí la
  segunda montura.

---

## 6. Los 4 cambios

### 6.1 Cambio 1 · Sugerencia de calificación con IA para ensayos

**Qué hace.** En la pantalla de calificación manual del examen, cada respuesta
de ensayo muestra una **nota sugerida y un feedback corto** generados con
Gemini a partir del enunciado, la nota máxima y la respuesta del alumno. El
profesor acepta la sugerencia o la edita antes de guardar: **nada se aplica al
gradebook automáticamente**.

**Dónde vive.** `local_quiz_tools`: `classes/ai/gemini_client.php`,
`amd/src/ai_grader.js`, `ajax.php`, inyectado por `classes/hook_callbacks.php`
en las páginas `mod-quiz-report` y `mod-quiz-comment`.

**Configuración.** *Administración del sitio → Extensiones → Locales →
Herramientas de Examen* (`/admin/settings.php?section=local_quiz_tools`):
activar, pegar la API key de Gemini, elegir modelo y decidir si la sugerencia se
genera sola al abrir la pantalla o solo a petición.

La clave **no está en el repositorio**: vive en `mdl_config_plugins` y el campo
es `configpasswordunmask`.

**Cómo probarlo.** Añadir una pregunta de ensayo al examen, responderla como
alumno, y como profesor ir a *Resultados → Calificación manual*.

### 6.2 Cambio 2 · Señal de integridad por pérdida de foco

**Qué hace.** Mientras el alumno rinde, registra cada vez que el examen pierde
el foco (cambio de pestaña o de ventana) y guarda el conteo por intento. En la
pantalla del profesor se muestra ese conteo y se **marcan en rojo** los intentos
con más de 3 pérdidas. **No afecta la nota**: es una señal.

**Dónde vive.** `local_quiz_tools`: `amd/src/focus_tracker.js` (captura),
`amd/src/focus_report.js` (lectura), `classes/focus_tracker.php`, tabla
`mdl_local_quiz_tools_focus`.

**Configuración.** Misma página de ajustes: activar/desactivar, mostrar o no el
contador en vivo al alumno, y el umbral de alerta (por defecto 3, que es lo que
pide el enunciado).

**Cómo probarlo.** Rendir un intento cambiando de pestaña varias veces. El
conteo aparece en la revisión del intento y en la tabla de intentos del informe.
En la captura de la §6.4 se ve la fila **“Cambios de pestaña: 5”** con la
etiqueta roja *Revisar*.

### 6.3 Cambio 3 · Notificación de resultado a un sistema externo

**Qué hace.** Al enviar un intento, hace `POST` de un JSON (estudiante, examen,
nota del intento, nota final, timestamp) a un endpoint configurable por el
admin. El envío es **resiliente**: se hace en segundo plano, un fallo se
reintenta con backoff exponencial y **cada envío queda registrado** en
`mdl_local_quiz_tools_wh_logs` para poder inspeccionarlo.

**Dónde vive.** `local_quiz_tools`: observer de `\mod_quiz\event\attempt_submitted`
→ adhoc task `classes/task/send_webhook_task.php` → `classes/webhook.php`.
El receptor de demostración es el servicio `webhook-receiver` (Node + Express).

**Por qué una adhoc task y no un POST directo.** Un POST síncrono dentro de la
transacción que cierra el intento haría esperar al alumno por una red que no
controlamos, y un timeout podría tumbar su entrega. El observer solo encola.

**Contrato de códigos HTTP** (lo implementa el receptor, lo interpreta la tarea):

| Respuesta | Qué hace Moodle |
|---|---|
| `2xx` | `success` en la bitácora, fin. |
| `5xx`, `408`, `429`, timeout, conexión rechazada | Fallo **transitorio** → reintento con backoff (1m, 2m, 4m… hasta 24h). |
| `4xx` | Fallo **permanente** → se registra y **no** se reintenta. |

**Configuración.** La URL ya viene puesta por el init script
`20-quiz-tools-webhook.sh`: `http://webhook-receiver:3000/webhook`. Es el
**nombre de red**, no `localhost` — para el contenedor de Moodle, `localhost`
es él mismo.

**Cómo probarlo.**

```powershell
docker compose logs -f webhook-receiver
# entregar un intento como alumno; el payload aparece en el log
docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/webhook.php --status
```

### 6.4 Cambio 4 · Prórroga penalizada tras el límite de tiempo

Subplugin **`quizaccess_gracepenalty`**. README completo:
[`plugins/quiz/accessrule/gracepenalty/README.md`](plugins/quiz/accessrule/gracepenalty/README.md).

#### Qué hace

```
|<-------- límite de tiempo -------->|<------ prórroga ------>|
inicio                           vencimiento              autoenvío
                                  NOMINAL
\___ se responde, sin penalización __/\__ se SIGUE respondiendo,
                                            con penalización __/
```

1. Se acaba el límite de tiempo. El intento **no** se cierra: el alumno sigue
   respondiendo, cambiando respuestas y navegando.
2. Entregue cuando entregue dentro de la prórroga, se le descuenta el porcentaje
   configurado (10% por defecto).
3. Si también se agota la prórroga, el intento **se envía solo** con la
   penalización aplicada. Sigue contando: no se abandona.
4. El descuento se le **muestra al alumno** y **llega al gradebook**.

#### Por qué no vale el período de gracia nativo

Verificado en el código de Moodle 5.0.2, no en la documentación:

| `overduehandling` | Qué hace Moodle al expirar el tiempo |
|---|---|
| `autosubmit` | Envía y califica el intento automáticamente. |
| `graceperiod` | Pasa a `overdue`. Solo se puede *enviar*, **no responder**. Si el alumno no entrega, el cron lo **ABANDONA** (`process_abandon`), no lo envía. |
| `autoabandon` | Abandona el intento directamente. |

Ninguno de los tres permite seguir respondiendo, y en el único que tiene ventana
de gracia el intento acaba en la basura si el alumno no pulsa nada. Cobrar un
10% por una ventana en la que no se puede trabajar no tiene sentido.

Tampoco existe penalización nativa por entregar tarde: la única palabra
*penalty* en `mod_quiz` es `penaltyscheme`, que castiga **respuestas
incorrectas** en modo adaptativo, no el retraso.

Referencias: `quiz_attempt::handle_if_time_expired()` (líneas ~1658-1698) y
`quiz_attempt::process_attempt()` (líneas ~2185-2190).

#### Cómo se consigue sin tocar el core

`access_manager::get_end_time()` se queda con el **mínimo** de los `end_time()`
de todas las reglas de acceso, así que devolver una hora más tardía no basta:
`quizaccess_timelimit` seguiría ganando. La vía soportada es
**`get_superceded_rules()`**, con la que una regla declara que sustituye a otra.

```php
public function get_superceded_rules() {
    return ['timelimit'];
}

public function end_time($attempt) {
    return $attempt->timestart + $this->quiz->timelimit + $settings->graceperiod;
}
```

A partir de ahí ese es el vencimiento efectivo en toda la cadena del core: el
`timecheckstate` que despierta al cron, el `handle_if_time_expired()` que
auto-envía y el temporizador que ve el alumno.

Dos consecuencias que no son obvias:

- **El temporizador cuenta hasta el final de la prórroga**, no hasta el límite.
  No es negociable: el JS del core envía el intento en cuanto la cuenta atrás
  llega a cero, así que mostrar el tiempo nominal entregaría el examen antes de
  tiempo. El aviso de "estás en prórroga" lo pinta el plugin al renderizar.
- **Al sustituir a `quizaccess_timelimit` se heredan sus responsabilidades**: su
  texto en la página del examen y su confirmación previa, que la regla
  reimplementa.

La penalización se mide contra el vencimiento **nominal**, nunca contra el
extendido: si no, no habría retraso que penalizar.

#### Dónde se configura

**Por cuestionario** (lo que manda) — *Editar ajustes del examen → Restricciones
extra sobre los intentos*:

| Campo | Valor de la demo |
|---|---|
| Límite de tiempo *(bloque Temporalización)* | `2 minutos` |
| Cuando el tiempo ha terminado *(bloque Temporalización)* | **El envío se realiza automáticamente** |
| Prórroga penalizada tras el límite de tiempo | **Sí** |
| Prórroga penalizada | `5 minutos` |
| Penalización (%) | `10` |
| Modo de penalización | `Fijo` |
| Penalización máxima (%) | solo visible en modo progresivo |

El formulario **rechaza** las combinaciones imposibles en vez de guardarlas: sin
límite de tiempo no hay nada que prorrogar, y `Cuando el tiempo ha terminado`
tiene que estar en *El envío se realiza automáticamente* — es el único modo en
el que el core cierra un intento vencido **enviándolo**.

**Por sitio** (solo valores por defecto) — *Administración del sitio →
Extensiones → Módulos de actividad → Cuestionario → Penalización por período de
gracia* (`/admin/settings.php?section=modsettingsquizcatgracepenalty`):
`defaultenabled`, `defaultgraceperiod` (5 min), `defaultpenalty` (10),
`defaultmode`, `defaultmaxpenalty`, `tolerance` y `shownoticetostudent`.

#### Cómo aplica el descuento

- **Detección**: observer de `attempt_graded`. No se usa
  `access_rule_base::current_attempt_finished()` porque **no recibe el intento**
  (`\mod_quiz\access_manager`, línea 418) y no se dispara desde el cron, que con
  esta regla es un camino habitual.
- **Aplicación**: se reescribe `quiz_attempts.sumgrades` y se llama a
  `grade_calculator::recompute_final_grade()`, que reevalúa `quiz_grades` según
  el método de calificación y empuja al gradebook con `quiz_update_grades()`.
- **Reaplicación**: observers de `attempt_regraded` y
  `question_manually_graded`. Esto último es el **enganche con el Cambio 1**: al
  aceptar la sugerencia de IA sobre un ensayo, el core recalcula `sumgrades` y
  borraría el descuento.
- **Idempotencia**: `quizaccess_gracepenalty_att` guarda la nota bruta y la
  penalizada; la penalizada actúa de centinela. Nunca se descuenta dos veces
  sobre la misma nota.
- **Reversión**: al desactivar la regla se devuelve la nota original.
- **Auditoría**: cada descuento dispara el evento
  `\quizaccess_gracepenalty\event\penalty_applied`, visible en *Informes →
  Registros*.

Coste asumido: al descontar sobre la nota del intento, la suma de las marcas por
pregunta deja de cuadrar con el total. Por eso el desglose al alumno no es
opcional.

#### Cómo probarlo

1. Configurar el examen con la tabla de arriba y añadirle preguntas.
2. Como alumno, iniciar el intento. **El temporizador arranca en 7:00**, no en
   2:00: esa es la señal de que la regla está activa.
3. Dejar pasar los 2 primeros minutos **sin entregar** y seguir respondiendo: se
   puede. Al cambiar de página aparece el aviso de que la prórroga corre.
4. Entregar. En la revisión aparece el desglose; el gradebook muestra la nota ya
   descontada.
5. Variante del auto-envío: no entregar nada y esperar los 7 minutos completos.

Sin esperar al cron, y para saber exactamente qué decidió el plugin:

```powershell
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --run-overdue
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --attempt=1
```

---

## 7. Operación y diagnóstico

```powershell
# Estado y salud
docker compose ps

# Logs
docker compose logs -f moodle
docker compose logs -f webhook-receiver
docker compose logs -f postgres

# Shell dentro de Moodle
docker compose exec moodle bash

# CLI de Moodle (tras tocar cualquier plugin)
docker compose exec moodle php /bitnami/moodle/admin/cli/upgrade.php --non-interactive
docker compose exec moodle php /bitnami/moodle/admin/cli/purge_caches.php

# Forzar una pasada de cron (adhoc tasks del Cambio 3, auto-envíos del Cambio 4)
docker compose exec moodle php /bitnami/moodle/admin/cli/cron.php --keep-alive=0

# psql directo
docker compose exec postgres psql -U moodle -d moodle

# Parar (conserva datos) / reset total
docker compose down
docker compose down -v
```

### 7.1 CLI de `local_quiz_tools` (Cambios 1, 2, 3)

```powershell
# Diagnóstico general: ajustes, tablas, observers, estado de la API key
docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/diagnose.php

# Escribir los ajustes por defecto que falten
docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/diagnose.php --fix

# Probar la conexión con Gemini
docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/diagnose.php --ai

# Inspeccionar un intento concreto
docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/diagnose.php --attempt=1

# Bitácora de webhooks y reenvíos
docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/webhook.php --status
```

### 7.2 CLI de `quizaccess_gracepenalty` (Cambio 4)

```powershell
# Configuración efectiva y penalizaciones aplicadas
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --status

# Por qué este intento se penalizó (o no): vencimiento, retraso y veredicto
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --attempt=1

# Reaplicar el descuento (idempotente)
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --reconcile --quiz=3

# Cerrar YA los intentos vencidos, sin esperar al cron (para la suite e2e)
docker compose exec moodle php /bitnami/moodle/mod/quiz/accessrule/gracepenalty/cli/gracepenalty.php --run-overdue
```

## 8. Pruebas automatizadas

### 8.1 PHPUnit (plugins)

```powershell
docker compose exec moodle php /bitnami/moodle/admin/tool/phpunit/cli/init.php
docker compose exec moodle vendor/bin/phpunit --testsuite quizaccess_gracepenalty_testsuite
docker compose exec moodle vendor/bin/phpunit --testsuite local_quiz_tools_testsuite
```

### 8.2 Playwright E2E (Fase 5)

```powershell
cd tests-e2e
npm install
npm run seed          # 1 curso, 2 usuarios (profesor1/estudiante1), 2 exámenes
npm test              # suite completa; NO borra nada al terminar
npm run teardown      # borra todo lo que creó el seed, incluidos los registros de la BD
```

La suite y la limpieza son **dos comandos separados a propósito**: al acabar
`npm test` el entorno sigue en pie y la consola imprime las credenciales, para
poder entrar como `profesor1` o `estudiante1` y comprobar a mano lo que las
pruebas afirman. `npm run teardown` se corre cuando esa revisión termina.

La suite E2E de Playwright (los 12 flujos del scope) llega en la Fase 5.

## 9. Problemas conocidos

| Síntoma | Causa | Solución |
|---|---|---|
| `docker compose up` falla al hacer pull | Se editó el tag a `bitnami/*` o a `latest` | Usar los tags `bitnamilegacy/*` de `.env` |
| Moodle tarda >6 min en responder | Instalación CLI en curso | `docker compose logs -f moodle` y esperar `Moodle setup finished!` |
| `Database tables already present` | Volumen de Moodle borrado pero el de PostgreSQL no | `docker compose down -v` y volver a levantar |
| Los symlinks de plugin no aparecen | El init script no corrió, o la carpeta no tenía `version.php` al arrancar | `docker compose logs moodle` y buscar `[plugins]`; si no, `down -v` |
| Redirecciones raras / logout constante | `MOODLE_PORT` cambiado sin actualizar `MOODLE_HOST` | Dejar ambos alineados y `down -v` |
| pgAdmin pide contraseña de la BD | `pgadmin-init` no corrió o el volumen quedó viejo | `docker compose up -d --force-recreate pgadmin-init pgadmin` |
| `Could not open input file: \` | Se copió un comando con la continuación de línea de bash | Poner el comando en una sola línea |
| Un CLI falla con `config.php ... No such file or directory` | `__DIR__` resuelve el symlink y sube desde `/plugins/...` | Ya contemplado (§5.3). Forzar con `MOODLE_DIRROOT=/bitnami/moodle` si hiciera falta |
| El webhook no sale | La URL apunta a `localhost` | Tiene que ser `http://webhook-receiver:3000/webhook` |
| Los campos de prórroga salen en gris | El examen no tiene límite de tiempo activado | Activarlo en **Temporalización** |
| Al guardar: *"Pon Cuando el tiempo ha terminado en El envío se realiza automáticamente"* | Validación del plugin | Cambiar ese desplegable |
| El temporizador arranca en el límite, no en límite + prórroga | La regla no está activa en ese examen | `--attempt=N` del CLI dice por qué |
| Se entregó tarde y no se aplicó el descuento | Casi siempre, la entrega cayó **dentro** del límite nominal | `--attempt=N` imprime vencimiento, retraso y veredicto |
| El intento se **abandona** en vez de entregarse | El examen quedó en modo `graceperiod` o `autoabandon` | Ponerlo en *El envío se realiza automáticamente* |
