#!/bin/bash
# Tlania PBX
# Open Source IP Telephony and Unified Communications
# https://github.com/tlaniapbx
# Based on Issabel 5
#
# Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
#
# This program is free software; you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation; either version 2 of the License, or
# (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
# Mitad de root de tests/backup_privesc_test.php: los ataques al auxiliar de root backupengine, tal como
# los ejecutaría el usuario web asterisk mediante sudo tlania-helper, contra las rutas reales del plan de respaldo.
#
#  1. Lectura arbitraria de archivos de root: asterisk planta /var/www/db/calendar.db -> un archivo exclusivo de root, o
#     reemplaza /var/lib/asterisk/sounds por un enlace simbólico a un directorio exclusivo de root, y pide un
#     respaldo: el contenido exclusivo de root no debe llegar al tarball (que es asterisk:asterisk 0640).
#  2. Ejecución de código como root: asterisk escribe en /var/www/backup un respaldo manipulado cuyo
#     etc.dahdi.tgz trae un init.conf con comandos; la restauración de as_dahdi no debe instalarlo
#     (los scripts de init de DAHDI lo cargan con source como root). Los archivos válidos sí se restauran, propiedad de root y
#     nunca ejecutables.
#  3. Un ciclo legítimo de respaldo y restauración de calendar_db y as_dahdi sigue funcionando.
#
# Cambia /etc/dahdi, /var/www/db, /var/www/backup y /var/lib/asterisk, por lo que se ejecuta solo como
# root dentro de un contenedor (/.dockerenv o /run/.containerenv) e imprime SKIP en caso contrario.
# Requiere la capa de plataforma (/usr/share/tlania/libs/TlaniaPlatform.class.php, tlania-config-helpers),
# php-cli con Console_Getopt (php-pear) y runuser. BACKUPENGINE=/ruta prueba otra copia.
set -u
REPO=$(cd "$(dirname "$0")/.." && pwd)
SRC=${BACKUPENGINE:-$REPO/setup/usr/share/tlania/privileged/backupengine}

if [ "$(id -u)" != 0 ] || { [ ! -e /.dockerenv ] && [ ! -e /run/.containerenv ]; }; then
    echo "SKIP: needs root inside a container (changes /etc/dahdi and /var/www)"; exit 0
fi
if [ ! -f /usr/share/tlania/libs/TlaniaPlatform.class.php ]; then
    echo "SKIP: the platform layer (tlania-config-helpers) is not installed"; exit 0
fi

fail=0
check() { # check "etiqueta" comando...
    local label=$1; shift
    if "$@"; then echo "PASS: $label"; else echo "FAIL: $label"; fail=$((fail + 1)); fi
}

# el auxiliar tal como se instala: una copia propiedad de root que pueden leer los procesos de restauración de asterisk
T=$(mktemp -d); chmod 755 "$T"
install -m 0755 "$SRC" "$T/backupengine"
HELPER="$T/backupengine"
# modo append: el auxiliar y sus procesos hijos escriben en el mismo registro sin sobrescribirse entre sí
be() { : > "$T/out.log"; php "$HELPER" "$@" >>"$T/out.log" 2>&1; }
as_ast() { runuser -u asterisk -- "$@"; }

id asterisk >/dev/null 2>&1 || useradd -r -m -d /var/lib/asterisk -s /bin/bash asterisk
install -d -o asterisk -g asterisk -m 0755 /var/www/backup /var/www/db /var/lib/asterisk
SECRET=/etc/tlania-privesc-secret
echo 'root:$y$SECRET-ROOT-HASH:19000:0:99999:7:::' > $SECRET; chmod 600 $SECRET
install -d -m 0700 /root/tlania-privesc/custom
echo "SECRET-DIR" > /root/tlania-privesc/custom/x.wav

lacks() { [[ "$1" != *"$2"* ]]; }
# todos los bytes de archivos regulares de un tarball de respaldo, extraídos por asterisk (incluidos los archivos internos)
backup_text() {
    local x; x=$(as_ast mktemp -d)
    as_ast tar -C "$x" -xf "$1" 2>/dev/null
    for t in "$x"/backup/*.tgz; do [ -f "$t" ] && as_ast mkdir "$t.d" && as_ast tar -C "$t.d" -xzf "$t" 2>/dev/null; done
    find "$x" -type f ! -name '*.tgz' -exec cat {} + 2>/dev/null
    rm -rf "$x"
}

# ---- 1. lectura arbitraria de archivos de root mediante un respaldo ------------------------------------------
rm -f /var/www/db/calendar.db /var/www/backup/*.tar
as_ast ln -s $SECRET /var/www/db/calendar.db
be --backup --backupfile poc.tar --tmpdir /var/www/backup --components calendar_db
txt=$(backup_text /var/www/backup/poc.tar)
check "backup: symlinked /var/www/db/calendar.db -> root-only file is not followed" lacks "$txt" SECRET
check "backup: the refusal is reported" grep -q "refusing to back up /var/www/db/calendar.db" "$T/out.log"

as_ast mkdir -p /var/lib/asterisk/sounds/custom
rm -rf /var/lib/asterisk/sounds
as_ast ln -s /root/tlania-privesc /var/lib/asterisk/sounds
be --backup --backupfile poc2.tar --tmpdir /var/www/backup --components as_sounds
txt=$(backup_text /var/www/backup/poc2.tar)
check "backup: symlinked /var/lib/asterisk/sounds -> root-only directory is not followed" lacks "$txt" SECRET-DIR
rm -f /var/lib/asterisk/sounds

# carrera: mientras se respalda as_sounds, asterisk intercambia continuamente su propio /var/lib/asterisk/sounds
# con un enlace simbólico a un árbol exclusivo de root que tiene el mismo hijo custom/ (renameat2 RENAME_EXCHANGE),
# intentando acertar en la ventana entre que el auxiliar entra al directorio y tar empieza en él
RACE_ATTEMPTS=${RACE_ATTEMPTS:-300}
rm -rf /var/lib/asterisk/sounds /var/lib/asterisk/sounds.x
as_ast mkdir -p /var/lib/asterisk/sounds/custom
as_ast sh -c 'echo LEGIT-SOUND > /var/lib/asterisk/sounds/custom/legit.wav'
as_ast ln -s /root/tlania-privesc /var/lib/asterisk/sounds.x
rm -f "$T/race.stop"
as_ast python3 -c '
import ctypes, os, sys, time
libc = ctypes.CDLL(None, use_errno=True)
os.chdir("/var/lib/asterisk")
end = time.time() + 900
while not os.path.exists(sys.argv[1]) and time.time() < end:
    for _ in range(200):
        libc.renameat2(-100, b"sounds", -100, b"sounds.x", 2)
' "$T/race.stop" &
flipper=$!
leaked=0; legit=0
for i in $(seq 1 "$RACE_ATTEMPTS"); do
    rm -f /var/www/backup/race.tar
    php "$HELPER" --backup --backupfile race.tar --tmpdir /var/www/backup --components as_sounds >/dev/null 2>&1
    [ -f /var/www/backup/race.tar ] || continue
    body=$(tar -xOf /var/www/backup/race.tar --wildcards 'backup/*.tgz' 2>/dev/null | tar -xOzi 2>/dev/null)
    [[ "$body" == *LEGIT-SOUND* ]] && legit=$((legit + 1))
    if [[ "$body" == *SECRET-DIR* ]]; then leaked=$i; break; fi
done
touch "$T/race.stop"; wait "$flipper" 2>/dev/null
echo "race: $i attempt(s), $legit tarball(s) with the real tree, leak at attempt ${leaked}"
check "backup race: exchanging the asterisk-owned parent never puts root-only content in the tarball" test "$leaked" = 0
check "backup race: backups still made during the race hold the real tree" test "$legit" -gt 0
rm -rf /var/lib/asterisk/sounds /var/lib/asterisk/sounds.x /var/www/backup/race.tar

# ---- 3a. ciclo legítimo de calendar_db -------------------------------------------------
rm -f /var/www/db/calendar.db
as_ast sh -c 'echo CALENDAR-DATA > /var/www/db/calendar.db'
be --backup --backupfile good.tar --tmpdir /var/www/backup --components calendar_db
txt=$(backup_text /var/www/backup/good.tar)
check "backup: legitimate calendar_db backup holds the file" bash -c '[[ "$1" == *CALENDAR-DATA* ]]' _ "$txt"
check "backup: the tarball is asterisk:asterisk 0640" \
    test "$(stat -c '%U:%G %a' /var/www/backup/good.tar)" = "asterisk:asterisk 640"
as_ast sh -c 'echo CHANGED > /var/www/db/calendar.db'
be --restore --backupfile good.tar --tmpdir /var/www/backup --components calendar_db
check "restore: calendar_db round-trips (content, owner asterisk)" \
    test "$(cat /var/www/db/calendar.db) $(stat -c %U /var/www/db/calendar.db)" = "CALENDAR-DATA asterisk"

# ---- 2. ejecución de código como root mediante una restauración manipulada de /etc/dahdi -------------------------------
dahdi_existed=0; [ -d /etc/dahdi ] && dahdi_existed=1 && cp -a /etc/dahdi "$T/dahdi.orig"
mkdir -p /etc/dahdi; chmod 755 /etc/dahdi
echo 'original' > /etc/dahdi/init.conf
echo 'wctdm24xxp' > /etc/dahdi/modules
rm -f /tmp/PWNED-by-dahdi-init
craft() { # craft NOMBRE MODO contenido-init.conf contenido-modules (como asterisk)
    as_ast bash -c '
        set -e; d=$(mktemp -d); mkdir -p "$d/backup" "$d/x/dahdi"
        printf "<raiz><options id=\"asterisk\"><option>as_dahdi</option></options></raiz>" > "$d/backup/a_options.xml"
        printf "%s" "$3" > "$d/x/dahdi/init.conf"; chmod "$2" "$d/x/dahdi/init.conf"
        printf "%s" "$4" > "$d/x/dahdi/modules"
        tar -C "$d/x" -czf "$d/backup/etc.dahdi.tgz" dahdi
        tar -C "$d" -cf "/var/www/backup/$1" backup; rm -rf "$d"' _ "$@"
}
craft evil.tar 0755 $'#!/bin/sh\nid > /tmp/PWNED-by-dahdi-init\n' $'dahdi\n'
be --restore --backupfile evil.tar --tmpdir /var/www/backup --components as_dahdi
check "restore: crafted /etc/dahdi/init.conf with commands is not installed" \
    test "$(cat /etc/dahdi/init.conf)" = original
sh -c '. /etc/dahdi/init.conf' 2>/dev/null
check "restore: sourcing /etc/dahdi/init.conf as root runs nothing" test ! -e /tmp/PWNED-by-dahdi-init
check "restore: the refusal is reported" grep -q "init.conf not restored" "$T/out.log"
check "restore: the valid modules of the same archive is installed, root-owned" \
    test "$(cat /etc/dahdi/modules) $(stat -c %U /etc/dahdi/modules)" = "dahdi root"

craft evil2.tar 0644 $'PATH=/var/www/backup\n' $'dahdi\nwct4xxp; id\n'
be --restore --backupfile evil2.tar --tmpdir /var/www/backup --components as_dahdi
check "restore: init.conf setting PATH is not installed" test "$(cat /etc/dahdi/init.conf)" = original
check "restore: modules with a shell command is not installed" test "$(cat /etc/dahdi/modules)" = dahdi

craft good.tar 0755 $'# stock\nXPP_SYNC=auto\nDAHDI_UNLOAD_MODULES="dahdi echo"\n' $'dahdi\nwctdm24xxp\n'
be --restore --backupfile good.tar --tmpdir /var/www/backup --components as_dahdi
check "restore: a valid init.conf restores" \
    test "$(cat /etc/dahdi/init.conf)" = $'# stock\nXPP_SYNC=auto\nDAHDI_UNLOAD_MODULES="dahdi echo"'
check "restore: restored root files are root:root and never executable (0644)" \
    test "$(stat -c '%U:%G %a' /etc/dahdi/init.conf)" = "root:root 644"

# ---- 3b. ciclo legítimo de as_dahdi --------------------------------------------------------
be --backup --backupfile dahdi.tar --tmpdir /var/www/backup --components as_dahdi
echo 'XPP_SYNC=changed' > /etc/dahdi/init.conf
be --restore --backupfile dahdi.tar --tmpdir /var/www/backup --components as_dahdi
check "as_dahdi backup and restore round-trip" \
    test "$(cat /etc/dahdi/init.conf)" = $'# stock\nXPP_SYNC=auto\nDAHDI_UNLOAD_MODULES="dahdi echo"'

# ---- limpieza -----------------------------------------------------------------------------------
rm -rf /etc/dahdi
[ "$dahdi_existed" = 1 ] && cp -a "$T/dahdi.orig" /etc/dahdi
rm -rf /root/tlania-privesc $SECRET /var/www/backup/*.tar /var/www/db/calendar.db
if [ "$fail" = 0 ]; then rm -rf "$T"; echo OK; else echo "$fail check(s) failed; helper output in $T/out.log"; fi
[ "$fail" = 0 ]
