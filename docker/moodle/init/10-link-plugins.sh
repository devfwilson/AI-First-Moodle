#!/bin/bash
# ---------------------------------------------------------------------------
#  Hook de Bitnami: /docker-entrypoint-init.d/*.sh se ejecuta DESPUES de que
#  el entrypoint instalo/restauro Moodle y ANTES de arrancar Apache.
#
#  Por que enlaces simbolicos y no un bind-mount directo:
#  Bitnami persiste el dirroot completo en el volumen /bitnami/moodle y decide
#  si debe instalar Moodle preguntando "esta vacio este directorio?". Si
#  montamos ./plugins/... dentro de /bitnami/moodle, el directorio NO esta
#  vacio en el primer arranque, Bitnami cree que hay una instalacion previa,
#  intenta restaurarla y el bootstrap falla. Montamos en /plugins (fuera del
#  dirroot) y enlazamos desde aqui.
#
#  Ojo: este script puede ser "sourced" por el entrypoint -> nada de `set -e`
#  ni de `exit`, romperia el arranque del contenedor.
# ---------------------------------------------------------------------------

MOODLE_DIR="${MOODLE_BASE_DIR:-/bitnami/moodle}"
PLUGIN_SRC="/plugins"

link_plugin() {
    _src="$1"
    _dst="$2"

    if [ ! -d "$_src" ]; then
        echo "[plugins] omitido, no existe el origen: $_src"
        _unlink_stale "$_dst"
        return 0
    fi

    # Un directorio SIN version.php no es un plugin: es un esqueleto vacio.
    # Si lo enlazamos igual, core\plugin_manager lo detecta, intenta incluir
    # version.php y Moodle escupe en TODAS las paginas:
    #   Warning: include(): Failed opening '.../version.php'
    #   Plugin xxx does not declare valid $plugin->component in its version.php
    # Mejor no enlazarlo hasta que el plugin exista de verdad.
    if [ ! -f "$_src/version.php" ]; then
        echo "[plugins] omitido, todavia no hay version.php en: $_src"
        _unlink_stale "$_dst"
        return 0
    fi

    if [ -L "$_dst" ]; then
        rm -f "$_dst"
    elif [ -e "$_dst" ]; then
        echo "[plugins] AVISO: $_dst ya existe y no es un enlace. No se toca."
        return 0
    fi

    mkdir -p "$(dirname "$_dst")"
    if ln -s "$_src" "$_dst"; then
        echo "[plugins] enlazado  $_dst  ->  $_src"
    else
        echo "[plugins] ERROR al enlazar $_dst"
    fi
}

# Quita un enlace que quedo de un arranque anterior y que ahora apunta a un
# plugin incompleto. Solo borra enlaces simbolicos, nunca directorios reales.
_unlink_stale() {
    if [ -L "$1" ]; then
        rm -f "$1" && echo "[plugins] enlace obsoleto retirado: $1"
    fi
}

echo "[plugins] dirroot detectado: $MOODLE_DIR"

# Cambios 1, 2 y 3  ->  plugin local
link_plugin "$PLUGIN_SRC/local/quiz_tools"              "$MOODLE_DIR/local/quiz_tools"

# Cambio 4  ->  subplugin de regla de acceso del quiz
# (mientras la carpeta este vacia, la linea de arriba lo detecta y no lo enlaza)
link_plugin "$PLUGIN_SRC/quiz/accessrule/gracepenalty"  "$MOODLE_DIR/mod/quiz/accessrule/gracepenalty"

echo "[plugins] listo."
