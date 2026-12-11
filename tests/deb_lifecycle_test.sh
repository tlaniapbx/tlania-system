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
# shellcheck disable=SC2016,SC2034,SC2317  # check() evalúa más tarde el texto de su condición, en eval (ahí se leen las variables)
# Instalación, actualización, eliminación, reinstalación y purga del .deb de tlania-system en un sistema Debian 13
# arrancado (systemd como PID 1, root, apt con acceso a un espejo de Debian).
#
#   TLANIA_DEB_DIR=<directorio con los archivos .deb> tests/deb_lifecycle_test.sh
#
# Destructiva para el sistema en el que se ejecuta: ejecútela solo en un contenedor desechable iniciado desde
# tlania/base:deb13-clean (figura en .github/ci/skip: el contenedor de CI no tiene systemd como PID 1).
# tlania-framework y tlania-config-helpers se toman de $TLANIA_DEB_DIR/siblings cuando no
# están instalados. Verifica, con una entrada de respaldo sembrada (una fila de respaldo automático en FTP.db, un respaldo
# en /var/www/backup y un punto de restauración en /var/lib/tlania/backupengine):
# - instalación: el paso del framework aplica el módulo (menús, bases de datos, tablas de ACL en acl.db,
#   registro); auxiliares 0755 root; directorio de puntos de restauración root 0700 con su statoverride;
#   genconf_parameters sembrado porque /etc/dahdi existe;
# - actualización (el mismo .deb reinstalado, la ruta de código de actualización): los datos se conservan, un
#   genconf_parameters editado queda intacto, el automatic_backup.cron con punto migra a
#   tlania-automatic-backup (el cron de Debian ignora los nombres con punto) y el motor lo escribe;
# - eliminación: los menús desaparecen, las bases de datos, los respaldos y los puntos de restauración se conservan, registro "removed";
# - reinstalación: el paso actualiza (nunca instala sobre las bases de datos conservadas), datos intactos;
# - purga: se eliminan las bases de datos del módulo, se conserva acl.db, se conservan los respaldos y puntos de restauración (y se avisa),
#   se eliminan los archivos cron generados, desaparece el statoverride, genconf_parameters se elimina solo mientras
#   sea la semilla sin cambios.
set -u
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
check() { if eval "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1"; return 1; fi; }
finish() { echo "tests: pass=$pass fail=$fail"; [ "$fail" -eq 0 ]; exit $?; }

P=tlania-system
[ "$(id -u)" = 0 ] || { bad "runs as root"; finish; }
[ -d /run/systemd/system ] || { bad "systemd is PID 1"; finish; }
D=${TLANIA_DEB_DIR:-}
[ -n "$D" ] || { bad "TLANIA_DEB_DIR names the directory of the built packages"; finish; }
deb=""
for f in "$D"/${P}_*_all.deb; do [ -f "$f" ] && deb=$f; done
[ -f "$deb" ] || { bad "built package $P in $D"; finish; }
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
export DEBIAN_FRONTEND=noninteractive
DB=/var/www/db
BE=/var/lib/tlania/backupengine
REC=/var/lib/tlania/modules/$P.version
SLOG=/var/log/tlania/module-sync.log
GENCONF=/etc/dahdi/genconf_parameters
MODDBS="dashboard FTP hardware_detector network"
menus() { sqlite3 $DB/menu.db "select count(*) from menu where id in ('system','dashboard','backup_restore','network_parameters')"; }
autob() { sqlite3 $DB/FTP.db "select count(*) from automatic_backup where id=1 and status='DAILY'"; }
sibs=""
for f in "$D"/siblings/tlania-config-helpers_*.deb "$D"/siblings/tlania-framework_*.deb; do
    [ -f "$f" ] && sibs="$sibs $f"
done
mkdir -p /etc/dahdi   # como si dahdi-tools estuviera instalado

# --- install ---
apt-get -qq update > "$T/update.log" 2>&1 || true
apt-get -y -q install $sibs "$deb" > "$T/install.log" 2>&1; rc=$?
check "apt-get install resolves every dependency (rc=$rc)" '[ $rc = 0 ]'
[ $rc = 0 ] || { tail -20 "$T/install.log"; finish; }
check "$P installed" '[ "$(dpkg-query -W -f="\${db:Status-Status}" $P)" = installed ]'
check "module record = installed version" '[ "$(cat $REC)" = "$(dpkg-query -W -f="\${Version}" $P)" ]'
check "system menus merged" '[ "$(menus)" = 4 ]'
for n in $MODDBS; do
    check "$n.db created by the pass" '[ -s $DB/$n.db ]'
done
check "ACL tables of tlania-system in acl.db" '[ -n "$(sqlite3 $DB/acl.db "select name from sqlite_master where name=\"acl_user_profile\"")" ]'
check "tlania-module-sync --check exits 0" 'tlania-module-sync --check'
check "privileged helpers root:root 0755" \
    '[ -z "$(find /usr/share/tlania/privileged -maxdepth 1 -type f \( -name backupengine -o -name netconfig -o -name dhcpconfig \) ! -perm 0755)" ] && [ "$(stat -c "%U:%G %a" /usr/share/tlania/privileged/backupengine)" = "root:root 755" ]'
check "restore point directory root:root 0700" '[ "$(stat -c "%U:%G %a" $BE)" = "root:root 700" ]'
check "restore point directory statoverride" 'dpkg-statoverride --list $BE | grep -qE "^root root 0?700 $BE\$"'
check "genconf_parameters seeded on first install (oslec)" 'grep -qx "echo_can oslec" $GENCONF'
check "genconf_parameters seeded with the Mexican tone zone (lc_country mx)" 'grep -qx "lc_country mx" $GENCONF'

# DHCP: dhcpconfig escribe /etc/kea/kea-dhcp4.tlania; kea-dhcp4.conf, un conffile de
# kea-dhcp4-server, permanece idéntico byte a byte y el drop-in hace que kea-dhcp4 lea el archivo de Tlania
KEA_STOCK=/etc/kea/kea-dhcp4.conf KEA_OWN=/etc/kea/kea-dhcp4.tlania
stockmd5() { dpkg-query -W -f='${Conffiles}\n' kea-dhcp4-server | awk -v f="$KEA_STOCK" '$1 == f { print $2 }'; }
stockok() { [ -n "$(stockmd5)" ] && [ "$(md5sum < "$KEA_STOCK" | cut -d" " -f1)" = "$(stockmd5)" ]; }
check "kea-dhcp4.conf is a conffile of kea-dhcp4-server, unmodified after install" 'stockok'
check "kea unit: skipped (not failed) while Tlania's file does not exist" \
    '[ ! -e $KEA_OWN ] && ! systemctl is-failed --quiet kea-dhcp4-server'
cidr=$(ip -4 -o addr show scope global | awk 'NR == 1 { print $4 }')
net=${cidr%.*}
/usr/share/tlania/privileged/dhcpconfig --config --ip-start "$net.200" --ip-end "$net.210" --lease-time 7200 \
    > "$T/dhcp.log" 2>&1; rc=$?
check "dhcpconfig --config on $cidr succeeds (rc=$rc)" '[ $rc = 0 ]'
[ $rc = 0 ] || tail -5 "$T/dhcp.log"
check "dhcpconfig: Tlania's file written root:root 0644 with the range" \
    '[ "$(stat -c "%U:%G %a" $KEA_OWN)" = "root:root 644" ] && grep -q "$net.200 - $net.210" $KEA_OWN'
check "dhcpconfig: kea-dhcp4.conf of kea-dhcp4-server left byte-identical" 'stockok'
check "kea-dhcp4-server runs kea-dhcp4 -c $KEA_OWN (drop-in)" \
    'systemctl show -p ExecStart --value kea-dhcp4-server | grep -q -- "-c $KEA_OWN"'
check "kea-dhcp4 -t accepts the effective configuration" 'kea-dhcp4 -t $KEA_OWN'
/usr/share/tlania/privileged/dhcpconfig --start > "$T/dhcpstart.log" 2>&1; rc=$?
check "dhcpconfig --start: kea-dhcp4-server active as _kea on Tlania's file (rc=$rc)" \
    '[ $rc = 0 ] && systemctl is-active --quiet kea-dhcp4-server && ps -o user=,args= -C kea-dhcp4 | grep -q "^_kea .*-c $KEA_OWN"'
# T3-16: el nombre del PID sale del archivo de configuración; el perfil de AppArmor de kea-dhcp4 solo permite este
check "kea-dhcp4 wrote /run/kea/kea-dhcp4.kea-dhcp4.pid, the PID file its AppArmor profile allows" \
    '[ -s /run/kea/kea-dhcp4.kea-dhcp4.pid ]'
/usr/share/tlania/privileged/dhcpconfig --stop > /dev/null 2>&1

# seeded backup entry
sqlite3 $DB/FTP.db "insert or replace into automatic_backup (id, status) values (1, 'DAILY')"
mkdir -p /var/www/backup; : > /var/www/backup/back-lifecycle-seed.tar
mkdir -p $BE/lifecycle-seed; : > $BE/lifecycle-seed/manifest
# el nombre de archivo cron con punto de versiones anteriores (el cron de Debian nunca lo ejecutó): migra en la actualización
printf '%s\n' "59 23 * * * root /usr/share/tlania/privileged/backupengine --automatic" > /etc/cron.d/automatic_backup.cron
: > /etc/cron.daily/rm_backups
check "seed: automatic backup row written" '[ "$(autob)" = 1 ]'

# --- actualización: el mismo .deb otra vez toma la ruta de actualización ($2 = versión instalada) ---
echo "echo_can mg2" > $GENCONF
dpkg -i "$deb" > "$T/upgrade.log" 2>&1; rc=$?
check "upgrade succeeds (rc=$rc)" '[ $rc = 0 ]'
check "upgrade: backup row, backup and restore point kept" '[ "$(autob)" = 1 ] && [ -f /var/www/backup/back-lifecycle-seed.tar ] && [ -f $BE/lifecycle-seed/manifest ]'
check "upgrade: an edited genconf_parameters is left alone" '[ "$(cat $GENCONF)" = "echo_can mg2" ]'
check "upgrade: restore point directory still 0700" '[ "$(stat -c %a $BE)" = 700 ]'
check "upgrade: menus still there" '[ "$(menus)" = 4 ]'
check "upgrade: automatic backup cron migrated to a name Debian cron runs (run-parts)" \
    '[ ! -e /etc/cron.d/automatic_backup.cron ] && run-parts --list /etc/cron.d | grep -qx /etc/cron.d/tlania-automatic-backup && grep -q "^59 23 \* \* \* root /usr/share/tlania/privileged/backupengine --automatic\$" /etc/cron.d/tlania-automatic-backup'
/usr/share/tlania/privileged/backupengine --autobackup weekly > "$T/autobackup.log" 2>&1; rc=$?
check "backupengine --autobackup weekly writes the run-parts valid cron file (rc=$rc)" \
    '[ $rc = 0 ] && run-parts --list /etc/cron.d | grep -qx /etc/cron.d/tlania-automatic-backup && grep -q "^59 23 \* \* 7 root " /etc/cron.d/tlania-automatic-backup && [ -z "$(find /etc/cron.d -name "tlania-automatic-backup.*")" ]'

# --- remove ---
# "system" es aquí el único menú de primer nivel: paloMenu::deleteMenu de tlania-framework >= 5.0.0.34
# detiene su ascenso en la raíz (las versiones anteriores lo rebasaban y no eliminaban nada)
check "before remove: system is the only top-level menu" \
    '[ "$(sqlite3 $DB/menu.db "select group_concat(id) from menu where IdParent = '"''"' or IdParent is null")" = system ]'
dpkg -r $P > "$T/remove.log" 2>&1; rc=$?
check "remove succeeds (rc=$rc)" '[ $rc = 0 ]'
check "remove: system menus gone" '[ "$(menus)" = 0 ]'
check "remove: databases, backup row, backup and restore point kept" \
    '[ "$(autob)" = 1 ] && [ -f /var/www/backup/back-lifecycle-seed.tar ] && [ -f $BE/lifecycle-seed/manifest ]'
check "remove: generated cron files kept until purge" '[ -f /etc/cron.d/tlania-automatic-backup ] && [ -f /etc/cron.daily/rm_backups ]'
check "remove: record kept as removed" '[ -e /var/lib/tlania/modules/$P.removed ]'

# --- reinstalación tras eliminar: actualiza, nunca instala sobre las bases de datos conservadas ---
n0=$(wc -l < $SLOG)
dpkg -i "$deb" > "$T/reinstall.log" 2>&1; rc=$?
check "reinstall succeeds (rc=$rc)" '[ $rc = 0 ]'
check "reinstall: the pass logs update for $P, never install" \
    'tail -n +$((n0 + 1)) $SLOG | grep "$P" | grep -q update && ! tail -n +$((n0 + 1)) $SLOG | grep "$P" | grep -qw install'
check "reinstall: menus back, backup row intact" '[ "$(menus)" = 4 ] && [ "$(autob)" = 1 ]'

# --- purga (genconf_parameters vuelve a la semilla: se elimina) ---
printf '%s\n' "echo_can oslec" "bri_sig_style bri" "context_lines from-analog" "context_phones default" "lc_country mx" > $GENCONF
dpkg --purge $P > "$T/purge.log" 2>&1; rc=$?
check "purge succeeds (rc=$rc)" '[ $rc = 0 ]'
for n in $MODDBS; do
    check "purge: $n.db dropped by the pass" '[ ! -e $DB/$n.db ]'
done
check "purge: acl.db kept (deletable = no)" '[ -s $DB/acl.db ]'
check "purge: backup in /var/www/backup kept, and said" '[ -f /var/www/backup/back-lifecycle-seed.tar ] && grep -q "backups kept in /var/www/backup" "$T/purge.log"'
check "purge: restore point kept, and said" '[ -f $BE/lifecycle-seed/manifest ] && grep -q "restore points kept in $BE" "$T/purge.log"'
check "purge: statoverride removed" '! dpkg-statoverride --list $BE'
check "purge: generated cron files deleted" '[ ! -e /etc/cron.d/tlania-automatic-backup ] && [ ! -e /etc/cron.d/automatic_backup.cron ] && [ ! -e /etc/cron.daily/rm_backups ]'
check "purge: Tlania's Kea file deleted, kea-dhcp4.conf of kea-dhcp4-server byte-identical" '[ ! -e $KEA_OWN ] && stockok'
check "purge: unchanged genconf_parameters seed deleted" '[ ! -e $GENCONF ]'
check "purge: module record gone" '[ ! -e $REC ] && [ ! -e /var/lib/tlania/modules/$P.purge ]'
check "purge: tlania-module-sync --check exits 0" 'tlania-module-sync --check'
finish
