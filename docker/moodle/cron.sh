#!/bin/bash
# ---------------------------------------------------------------------------
#  Runner del cron de Moodle (servicio moodle-cron del docker-compose).
#
#  POR QUE EXISTE: las adhoc tasks solo se ejecutan cuando corre el cron. Sin
#  esto, el Cambio 3 encola la tarea al entregar el examen y ahi se queda hasta
#  que alguien escribe a mano `php admin/cli/cron.php`. El requisito es que el
#  resultado llegue al endpoint externo y a la base SIN intervencion manual, y
#  eso exige un cron corriendo de verdad.
#
#  Se ejecuta en un contenedor aparte que monta los mismos volumenes que Moodle
#  (dirroot + moodledata) y comparte la red, de modo que usa el mismo config.php
#  y ve la misma base de datos.
#
#  --keep-alive=0 -> una pasada y salir. Sin ese flag, cron.php se queda vivo
#  180 s haciendo polling (el "Continuing to check for tasks for 180 more
#  seconds" de la salida), lo que llena el log y retrasa el apagado.
# ---------------------------------------------------------------------------

set -u

MOODLE_DIR="${MOODLE_BASE_DIR:-/bitnami/moodle}"
INTERVAL="${MOODLE_CRON_INTERVAL:-20}"
PHP_BIN="$(command -v php || echo /opt/bitnami/php/bin/php)"

echo "[cron] esperando a que Moodle termine de instalarse..."

# El primer arranque tarda minutos: no basta con que exista config.php, hace
# falta que el esquema este creado. Se sondea con una consulta barata.
until [ -f "$MOODLE_DIR/config.php" ] \
    && "$PHP_BIN" "$MOODLE_DIR/admin/cli/cfg.php" --name=siteidentifier > /dev/null 2>&1; do
    sleep 5
done

echo "[cron] Moodle listo. Pasada cada ${INTERVAL}s. Solo se muestran las lineas relevantes."

while true; do
    # Lista blanca a proposito: una pasada en vacio son ~6 lineas de ruido cada
    # 20 s. Se conservan las tareas adhoc y cualquier cosa que huela a fallo.
    "$PHP_BIN" "$MOODLE_DIR/admin/cli/cron.php" --keep-alive=0 2>&1 \
        | grep -Ei 'local_quiz_tools|adhoc task|exception|error|fail|warning' \
        | sed 's/^/[cron] /' \
        || true

    sleep "$INTERVAL"
done
