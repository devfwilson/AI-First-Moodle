#!/bin/bash
# ---------------------------------------------------------------------------
#  Hook de Bitnami (Cambio 3): deja el webhook de resultados LISTO PARA USAR
#  en cuanto termina "docker compose up -d". Sin pasos manuales.
#
#  Corre despues de 10-link-plugins.sh (orden alfabetico) y por tanto con los
#  symlinks de plugin ya creados, pero ANTES de que arranque Apache.
#
#  Hace cinco cosas:
#    1. Instala/actualiza el plugin en la base de datos (crea sus tablas).
#    2. Abre el puerto 3000 y la subred de Docker en la seguridad de cURL.
#    3. Configura la URL del webhook apuntando al servicio webhook-receiver.
#    4. Escribe la API key de Gemini del .env (Cambio 1).
#    5. Deja moodledata escribible por el contenedor de cron.
#
#  Ojo: este script puede ser "sourced" por el entrypoint -> nada de `set -e`
#  ni de `exit`, romperia el arranque del contenedor.
# ---------------------------------------------------------------------------

MOODLE_DIR="${MOODLE_BASE_DIR:-/bitnami/moodle}"
MOODLE_DATA_DIR="${MOODLE_DATA_TO_PERSIST_DIR:-/bitnami/moodledata}"
WEBHOOK_URL="${LQT_WEBHOOK_URL:-http://webhook-receiver:3000/webhook}"
WEBHOOK_TIMEOUT="${LQT_WEBHOOK_TIMEOUT:-10}"

# Cambio 1. Se acepta tambien API_KEY_GEMINI a pelo por si alguien exporta la
# variable en su shell en vez de pasarla por docker-compose.yml.
GEMINI_API_KEY="${LQT_GEMINI_API_KEY:-${API_KEY_GEMINI:-}}"
GEMINI_MODEL="${LQT_GEMINI_MODEL:-}"

PHP_BIN="$(command -v php || echo /opt/bitnami/php/bin/php)"

lqt_cfg() {
    # $1 = nombre, $2 = valor, $3 = componente (vacio = core)
    if [ -n "$3" ]; then
        "$PHP_BIN" "$MOODLE_DIR/admin/cli/cfg.php" --component="$3" --name="$1" --set="$2" > /dev/null 2>&1
    else
        "$PHP_BIN" "$MOODLE_DIR/admin/cli/cfg.php" --name="$1" --set="$2" > /dev/null 2>&1
    fi

    if [ $? -eq 0 ]; then
        echo "[webhook] ajuste ${3:-core}/$1 = $(echo "$2" | tr '\n' ' ')"
    else
        echo "[webhook] ERROR al escribir el ajuste ${3:-core}/$1"
    fi
}

lqt_cfg_secret() {
    # Igual que lqt_cfg pero SIN imprimir el valor: es una credencial.
    # $1 = nombre, $2 = valor, $3 = componente
    local len=${#2}
    local tail="${2: -4}"

    "$PHP_BIN" "$MOODLE_DIR/admin/cli/cfg.php" --component="$3" --name="$1" --set="$2" > /dev/null 2>&1

    if [ $? -eq 0 ]; then
        echo "[webhook] ajuste $3/$1 = (oculto: $len caracteres, termina en ...$tail)"
        return 0
    fi

    echo "[webhook] ERROR al escribir el ajuste $3/$1"
    return 1
}

if [ ! -f "$MOODLE_DIR/config.php" ]; then
    echo "[webhook] no hay config.php todavia, se omite la configuracion."
    return 0 2>/dev/null || true
fi

# ---------------------------------------------------------------------------
# 1. Instalar/actualizar el plugin.
#
# El entrypoint de Bitnami instala Moodle ANTES de que existan los symlinks de
# 10-link-plugins.sh, asi que local_quiz_tools nunca llega instalado en la base.
# Sin esta llamada, la tabla local_quiz_tools_wh_logs no existe y la adhoc task
# muere con dml_exception en cada pasada del cron.
# ---------------------------------------------------------------------------
echo "[webhook] instalando/actualizando plugins en la base de datos..."
"$PHP_BIN" "$MOODLE_DIR/admin/cli/upgrade.php" --non-interactive --allow-unstable 2>&1 \
    | sed 's/^/[webhook]   /'

# ---------------------------------------------------------------------------
# 2. Seguridad de cURL del sitio.
#
# ESTE ES EL PUNTO QUE ROMPE EL CAMBIO 3 SI NO SE TOCA. Moodle 5.0 trae el
# filtro de cURL ACTIVADO por defecto y con el receptor pasa dos veces:
#
#   a) curlsecurityallowedport = "443, 80"  -> el puerto 3000 esta prohibido.
#   b) curlsecurityblockedhosts incluye 172.16.0.0/12 -> que es justo el rango
#      donde Docker crea sus redes bridge.
#
# El sintoma es un unico mensaje sin pistas: "Esta URL esta bloqueada", con
# http_code 0, indistinguible de un problema de red.
#
# La respuesta facil seria vaciar los dos campos. No se hace: eso abriria el
# sitio a SSRF contra cualquier IP interna. En su lugar se abre EXACTAMENTE lo
# necesario: el puerto 3000 y la subred 172.28.0.0/16, que es la que fija
# docker-compose.yml para esta pila. El resto de 172.16.0.0/12 sigue bloqueado,
# descompuesto en los cuatro rangos que lo cubren sin incluir el nuestro:
#   172.16.0.0/13 + 172.24.0.0/14 + 172.29.0.0/16 + 172.30.0.0/15
# ---------------------------------------------------------------------------
lqt_cfg curlsecurityallowedport "443
80
3000"

lqt_cfg curlsecurityblockedhosts "127.0.0.0/8
192.168.0.0/16
10.0.0.0/8
172.16.0.0/13
172.24.0.0/14
172.29.0.0/16
172.30.0.0/15
0.0.0.0
localhost
169.254.169.254
0000::1"

# ---------------------------------------------------------------------------
# 3. Ajustes del plugin.
#
# webhook-receiver es el NOMBRE DE SERVICIO de compose, resoluble dentro de la
# red moodle-net. localhost no serviria: dentro del contenedor de Moodle,
# localhost es el propio Moodle.
# ---------------------------------------------------------------------------
lqt_cfg webhookurl     "$WEBHOOK_URL"     local_quiz_tools
lqt_cfg webhooktimeout "$WEBHOOK_TIMEOUT" local_quiz_tools

# ---------------------------------------------------------------------------
# 4. Cambio 1: API key de Gemini.
#
# EL FALLO QUE ARREGLA ESTE BLOQUE: la key estaba en el .env de la raiz
# (API_KEY_GEMINI) y no la leia NADIE. docker-compose.yml no la pasaba al
# contenedor y este hook no la escribia, asi que
# `local_quiz_tools/geminiapikey` se quedaba con su valor por defecto —cadena
# vacia— y cli/diagnose.php reportaba:
#
#     [FALLA] API key de Gemini configurada -> vacia
#
# El unico camino que existia era teclearla a mano en la pantalla de
# administracion del plugin, justo lo que la secuencia de arranque promete que
# no hace falta. Ahora la cadena es: .env -> docker-compose.yml
# (LQT_GEMINI_API_KEY) -> este hook -> mdl_config_plugins.
#
# La key NUNCA se imprime en claro (lqt_cfg_secret solo enseña la longitud y
# los ultimos 4 caracteres): estos logs acaban en capturas de pantalla.
#
# Si el .env no trae key, no es un error fatal: el resto de la pila levanta
# igual y el Cambio 1 queda anunciado como desconfigurado, que es honesto.
# ---------------------------------------------------------------------------
if [ -n "$GEMINI_API_KEY" ]; then
    lqt_cfg_secret geminiapikey "$GEMINI_API_KEY" local_quiz_tools

    # Con key, las dos funciones del Cambio 1 se dan por activas: sin esto la
    # key estaria puesta pero el asistente podria seguir apagado.
    lqt_cfg enableaigrading 1 local_quiz_tools
    lqt_cfg aiautosuggest   1 local_quiz_tools

    if [ -n "$GEMINI_MODEL" ]; then
        lqt_cfg geminimodel "$GEMINI_MODEL" local_quiz_tools
    fi
else
    echo "[webhook] AVISO: no hay API_KEY_GEMINI en el .env."
    echo "[webhook]        El Cambio 1 arrancara SIN key y diagnose.php lo marcara"
    echo "[webhook]        como [FALLA]. Rellena API_KEY_GEMINI en .env y relanza"
    echo "[webhook]        con: docker compose down -v && docker compose up -d"
fi

# ---------------------------------------------------------------------------
# 5. Permisos de moodledata.
#
# El contenedor moodle-cron corre el mismo php contra el mismo moodledata. Este
# hook acaba de escribir cache como root, asi que sin esto el cron se encuentra
# archivos que no puede sobreescribir. a+rwX es agnostico del usuario, que es
# justo lo que hace falta cuando dos contenedores comparten el volumen.
# Es una pila de desarrollo local; en produccion se alinean los UID.
# ---------------------------------------------------------------------------
if [ -d "$MOODLE_DATA_DIR" ]; then
    chmod -R a+rwX "$MOODLE_DATA_DIR" 2>/dev/null \
        && echo "[webhook] permisos de $MOODLE_DATA_DIR ajustados para el cron." \
        || echo "[webhook] AVISO: no se pudieron ajustar los permisos de $MOODLE_DATA_DIR"
fi

"$PHP_BIN" "$MOODLE_DIR/admin/cli/purge_caches.php" > /dev/null 2>&1 \
    && echo "[webhook] caches purgadas."

echo "[webhook] Cambio 3 configurado: $WEBHOOK_URL"
if [ -n "$GEMINI_API_KEY" ]; then
    echo "[webhook] Cambio 1 configurado: API key de Gemini escrita desde el .env"
fi
echo "[webhook] Comprobalo con:"
echo "[webhook]   docker compose exec moodle php /bitnami/moodle/local/quiz_tools/cli/diagnose.php"
