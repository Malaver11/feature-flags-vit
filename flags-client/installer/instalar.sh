#!/bin/sh
# Conexión con el portal de feature flags: doble clic aquí (o ./instalar.sh).
# Descomprime el zip DENTRO de la carpeta del sistema (la que tiene artisan) y ábrelo:
# instalar.php busca el sistema solo y hace todos los pasos.
cd "$(dirname "$0")" || exit 1

# Abierto con doble clic no hay terminal donde ver los pasos: se abre una.
if [ ! -t 1 ] && [ -z "$FLAGS_EN_TERMINAL" ]; then
    export FLAGS_EN_TERMINAL=1
    for terminal in x-terminal-emulator gnome-terminal konsole xfce4-terminal mate-terminal kitty alacritty xterm; do
        if command -v "$terminal" >/dev/null 2>&1; then
            case "$terminal" in
                gnome-terminal) exec gnome-terminal -- sh "$0" ;;
                *) exec "$terminal" -e sh "$0" ;;
            esac
        fi
    done
fi

if ! command -v php >/dev/null 2>&1; then
    echo "No se encuentra PHP en este equipo. Instálalo y vuelve a abrir este archivo."
else
    php instalar.php
fi

echo
printf "Pulsa Enter para cerrar. "
read -r _
