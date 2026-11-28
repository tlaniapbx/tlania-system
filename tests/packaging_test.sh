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
# shellcheck disable=SC2016,SC2034,SC2317  # check() evaluates its condition text (and the variables and functions it names) later, in eval
# Built .deb of tlania-system (R2-R9; T15.4d): control fields, contents, modes and maintainer
# scripts read with dpkg-deb from the package itself (no spec parsing); the postinst and postrm
# run on a fake root (genconf_parameters seed, automatic backup cron migration, purge of
# generated files only, restore points kept, links never followed); then the static checks of
# the installer, the privileged helpers and the modules.
# Packages: $TLANIA_DEB_DIR (exported by .github/ci/deb13.sh). Fails, never skips, when unset.
#   TLANIA_DEB_DIR=<dir with the .deb> bash tests/packaging_test.sh
set -u
top=$(cd "$(dirname "$0")/.." && pwd)
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
check() { if eval "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1"; fi; }
finish() { echo "tests: pass=$pass fail=$fail"; [ "$fail" -eq 0 ]; exit $?; }

P=tlania-system
INSTALLER=$top/setup/installer.php
PRIV=$top/setup/usr/share/tlania/privileged
MOD=$top/modules
[ -n "${TLANIA_DEB_DIR:-}" ] || { bad "TLANIA_DEB_DIR names the directory of the built packages"; finish; }
ver=$(dpkg-parsechangelog -l "$top/debian/changelog" -S Version 2>/dev/null)
deb=$TLANIA_DEB_DIR/${P}_${ver}_all.deb
[ -f "$deb" ] || { bad "built package $(basename "$deb") in $TLANIA_DEB_DIR"; finish; }
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
dpkg-deb -c "$deb" | awk '{ print $1, $2, $6 }' | sed 's| \./| /|' > "$T/list"
dpkg-deb -e "$deb" "$T/ctl"
dpkg-deb -x "$deb" "$T/root"
has()   { awk '{ print $3 }' "$T/list" | grep -qx "$1"; }
mode()  { awk -v p="$1" '$3 == p { print $1 }' "$T/list"; }
field() { dpkg-deb -f "$deb" "$1"; }
inst=/usr/share/tlania/module_installer/$P

# --- control fields (D24, R1-R3) ---
check "version continues the RPM line (5.0.0-28 -> 5.0.0.29 or later)" 'dpkg --compare-versions "$ver" ge 5.0.0.29'
check "changelog distribution trixie" '[ "$(dpkg-parsechangelog -l "$top/debian/changelog" -S Distribution)" = trixie ]'
check "source format 3.0 (native)" '[ "$(cat "$top/debian/source/format")" = "3.0 (native)" ]'
check "Architecture: all" '[ "$(field Architecture)" = all ]'
check "Section: admin" '[ "$(field Section)" = admin ]'
dep=$(field Depends); rec=$(field Recommends)
for p in tlania-framework tlania-config-helpers php-cli php8.4-cli php8.4-sqlite3 php-pear php8.4-soap \
         dmsetup procps iproute2 network-manager kea-dhcp4-server iputils-ping iputils-tracepath gawk chrony at hdparm \
         lshw mariadb-client sasl2-bin; do
    check "Depends names $p" 'tr "," "\n" <<< "$dep" | grep -qE "^ *$p( |\$)"'
done
check "tlania-framework (>= 5.0.0.34): migration, tlania-import and a deleteMenu that removes the only top-level menu" \
    'grep -q "tlania-framework (>= 5.0.0.34)" <<< "$dep"'
for p in postfix cyrus-imapd tlania-email-admin; do
    check "$p is a Recommends, not a Depends" \
        'tr "," "\n" <<< "$rec" | grep -qE "^ *$p( |\$)" && ! tr "," "\n" <<< "$dep" | grep -qE "^ *$p( |\$)"'
done
check "Suggests libphp-simplepie (php-simplepie is not in Debian)" '[ "$(field Suggests)" = libphp-simplepie ]'
for p in rpm dnf dnf-plugins-core policycoreutils php-pecl-imap php8.4-imap php-imap yum chkconfig \
         net-tools dahdi wanpipe openfire hylafax tar hostname coreutils util-linux; do
    check "no relation names $p" '! { field Depends; field Recommends; field Suggests; } | tr "," "\n" | grep -qE "^ *$p( |\$)"'
done
check "R3: no Provides/Replaces/Breaks/Conflicts" '[ -z "$(for f in Provides Replaces Breaks Conflicts; do field $f; done)" ]'
check "R3: no relation names issabel or elastix" '! { field Depends; field Recommends; field Suggests; } | grep -qiE "issabel|elastix"'

# --- contents (R5, R7, R9, D25) ---
for d in "$MOD"/*/; do
    m=$(basename "$d")
    check "ships module $m" 'has /var/www/html/modules/$m/'
done
check "does not ship the userlist module (tlania-framework's)" '! has /var/www/html/modules/userlist/'
check "ships libs/paloSantoNetwork.class.php 0644" '[ "$(mode /var/www/html/libs/paloSantoNetwork.class.php)" = -rw-r--r-- ]'
for h in "$PRIV"/*; do
    n=$(basename "$h")
    check "privileged helper $n 0755" '[ "$(mode /usr/share/tlania/privileged/$n)" = -rwxr-xr-x ]'
done
for h in "$top"/setup/usr/sbin/*; do
    n=$(basename "$h")
    check "/usr/sbin/$n 0755" '[ "$(mode /usr/sbin/$n)" = -rwxr-xr-x ]'
done
check "automatic_backup.php is not shipped (cron runs the root-owned backupengine)" '! awk "{print \$3}" "$T/list" | grep -q automatic_backup.php'
check "/var/lib/tlania/backupengine shipped as a directory" 'has /var/lib/tlania/backupengine/'
check "nothing under /var/www/backup or /etc/dahdi in the archive" '! awk "{print \$3}" "$T/list" | grep -qE "^/(var/www/backup|etc/dahdi)/"'
check "installer directory without version: menu.xml, module.conf, setup/db/db.info" \
    'has "$inst/menu.xml" && has "$inst/module.conf" && has "$inst/setup/db/db.info"'
check "no installer.php shipped (installer=none)" '! awk "{print \$3}" "$T/list" | grep -q "installer\.php$"'
mc=$T/root$inst/module.conf
check "module.conf: menu_remove=system" 'grep -qx "menu_remove=system" "$mc"'
check "module.conf: db=setup/db, installer=none" 'grep -qx "db=setup/db" "$mc" && grep -qx "installer=none" "$mc"'
check "db.info: acl.db is never deleted (deletable = no)" \
    'awk "/^\[acl\]/{a=1;next} /^\[/{a=0} a" "$T/root$inst/setup/db/db.info" | grep -qE "^deletable *= *no"'
check "R9: nothing under /usr/local, /tftpboot or /etc/init.d" '! awk "{print \$3}" "$T/list" | grep -qE "^/(usr/local|tftpboot|etc/init\.d)(/|$)"'
check "every file root:root in the archive (R7)" '! awk "\$2 != \"root/root\"" "$T/list" | grep -q .'
check "no world-writable file" '! awk "\$1 ~ /^-.......w/" "$T/list" | grep -q .'
check "no executable file under /var/www" '! awk "\$1 ~ /^-..x/ && \$3 ~ /^\/var\/www\//" "$T/list" | grep -q .'
check "no conffile" '[ ! -s "$T/ctl/conffiles" ]'
check "copyright: DEP-5 with every component of THIRD_PARTY.md" \
    'c=$T/root/usr/share/doc/$P/copyright; grep -q "^Format: https://www.debian.org/doc/packaging-manuals/copyright-format/1.0/" $c && for f in 2_jquery.flot.js 4_raphael-2.1.4.min.js 5_justgage-1.1.0.min.js jquery-filestyle.min.js jquery1.facebox.js jquery2.javascript.js; do grep -q "$f" $c || exit 1; done'

# --- maintainer scripts (R4-R8) ---
check "no preinst" '[ ! -e "$T/ctl/preinst" ]'
for s in postinst postrm; do
    check "$s: shellcheck -s sh clean" 'shellcheck -s sh "$T/ctl/$s"'
    check "$s: never runs the menu/DB tools (R5)" '! grep -qE "tlania-(menumerge|menuremove|dbprocess)|installer\.php" "$T/ctl/$s"'
    check "$s: no secret in argv, no mysql client (root-safety 2, 5)" '! grep -qE "mysql|mariadb" "$T/ctl/$s"'
    check "$s: no lock in /run/lock (root-safety 3)" '! grep -q /run/lock "$T/ctl/$s"'
    check "$s: never writes, deletes or chowns inside /var/www (asterisk-owned; root-safety 1)" \
        '! grep -v "^ *#" "$T/ctl/$s" | grep -qE "(rm|chown|chmod|sqlite3|install|mv|cp|touch|>) .*/var/www"'
done
check "postinst handles configure, triggered and abort-* (R4)" \
    'grep -q "abort-upgrade|abort-remove|abort-deconfigure|triggered)" "$T/ctl/postinst"'
check "postrm handles every case of \$1 (R4)" \
    'grep -q "remove|upgrade|failed-upgrade|abort-install|abort-upgrade|disappear)" "$T/ctl/postrm"'
check "postrm purge files the purge request and activates the trigger" \
    'grep -q "$P.purge" "$T/ctl/postrm" && grep -q "dpkg-trigger --no-await /usr/share/tlania/module_installer" "$T/ctl/postrm"'
check "postrm never deletes the backups or restore points recursively" '! grep -qE "rm -[a-z]*r" "$T/ctl/postrm"'

# fake root: maintainer scripts with every absolute path moved under $r and a dpkg-statoverride
# stub that records its calls (state file: one "user group mode path" line per override)
mkdir -p "$T/bin"
cat > "$T/bin/dpkg-statoverride" <<'EOS'
#!/bin/sh
st=$STATOVERRIDE_DB; touch "$st"
case "$1" in
    --list) grep -q " $2\$" "$st" && grep " $2\$" "$st" ;;
    --update) shift; shift; echo "$1 $2 $3 $4" >> "$st"; chmod "$3" "$4" 2>/dev/null; exit 0 ;;
    --remove) grep -v " $2\$" "$st" > "$st.n"; mv "$st.n" "$st" ;;
esac
EOS
chmod 0755 "$T/bin/dpkg-statoverride"
cat > "$T/bin/dpkg-query" <<'EOS'
#!/bin/sh
# only the conffile list of kea-dhcp4-server is asked for; KEA_DIST_MD5 is its shipped hash
[ -n "$KEA_DIST_MD5" ] || exit 1
printf ' /etc/kea/kea-dhcp4.conf %s\n' "$KEA_DIST_MD5"
EOS
chmod 0755 "$T/bin/dpkg-query"
# the asterisk user exists (tlania-framework's sysusers)
printf '#!/bin/sh\n[ "$1 $2" = "passwd asterisk" ] && echo "asterisk:x:999:999::/var/lib/asterisk:/usr/sbin/nologin"\n' > "$T/bin/getent"
chmod 0755 "$T/bin/getent"
relocate() { # <script> <root>
    sed -n '1,/^#DEBHELPER#/p' "$T/ctl/$1" | sed \
        -e "s|/var/lib/tlania|$2/var/lib/tlania|g" -e "s|/etc/dahdi|$2/etc/dahdi|g" \
        -e "s|/etc/cron\.daily/|$2/etc/cron.daily/|g" -e "s|/etc/cron\.d/|$2/etc/cron.d/|g" -e "s|/etc/kea/|$2/etc/kea/|g" -e "s|mktemp /etc/\.tlania-kea|mktemp $2/etc/.tlania-kea|g" \
        -e "s|\([ -]\)/var/www/backup\([ \"]\)|\1$2/var/www/backup\2|g" -e "s|^BK_DIR=/var/www/backup\$|BK_DIR=$2/var/www/backup|" -e 's|command -v dpkg-trigger|false|'
}
mkroot() { # <name> -> root path
    local r=$T/fake-$1
    mkdir -p "$r/var/lib/tlania/backupengine" "$r/var/lib/tlania/modules" "$r/etc/cron.d" "$r/etc/cron.daily" "$r/var/www/backup" "$r/etc/kea"
    relocate postinst "$r" > "$r/postinst"; relocate postrm "$r" > "$r/postrm"
    echo "$r"
}
run() { # <root> <script> <args...>
    local r=$1 s=$2; shift 2
    PATH=$T/bin:$PATH STATOVERRIDE_DB=$r/statoverride KEA_DIST_MD5=${KEA_DIST_MD5:-} sh "$r/$s" "$@" 2>"$r/$s.err"
}
seed=$(printf '%s\n' "echo_can oslec" "bri_sig_style bri" "context_lines from-pstn" "context_phones default")

# first install with /etc/dahdi present: seed written, override 0700 added
r=$(mkroot first); mkdir -p "$r/etc/dahdi"; chmod 0755 "$r/var/lib/tlania/backupengine"
run "$r" postinst configure ""; rc=$?
check "postinst configure (first install) succeeds" '[ $rc = 0 ]'
check "first install: genconf_parameters seeded (oslec)" '[ "$(cat "$r/etc/dahdi/genconf_parameters")" = "$seed" ]'
check "first install: statoverride root root 0700 on the restore point directory" \
    'grep -qx "root root 0700 $r/var/lib/tlania/backupengine" "$r/statoverride" && [ "$(stat -c %a "$r/var/lib/tlania/backupengine")" = 700 ]'
check "first install: statoverride asterisk asterisk 0750 on /var/www/backup (GUI uploads and deletes, T15.5 B1)" \
    'grep -qx "asterisk asterisk 0750 $r/var/www/backup" "$r/statoverride" && [ "$(stat -c %a "$r/var/www/backup")" = 750 ]'
run "$r" postinst configure 5.0.0.29
check "configure again: an administrator's override is kept (one line each)" '[ "$(wc -l < "$r/statoverride")" = 2 ]'
r=$(mkroot bkadmin); echo "root root 0700 $r/var/www/backup" > "$r/statoverride"; run "$r" postinst configure ""
check "an administrator's override on /var/www/backup is kept" '[ "$(grep -c "/var/www/backup\$" "$r/statoverride")" = 1 ] && grep -qx "root root 0700 $r/var/www/backup" "$r/statoverride"'
r=$(mkroot bklink); rmdir "$r/var/www/backup"; mkdir "$r/victim"; ln -s "$r/victim" "$r/var/www/backup"; run "$r" postinst configure ""
check "a link at /var/www/backup gets no override" '! grep -q "/var/www/backup\$" "$r/statoverride"'

# first install without /etc/dahdi: nothing created; existing file or link: kept
r=$(mkroot nodahdi); run "$r" postinst configure ""
check "first install without /etc/dahdi: /etc/dahdi not created" '[ ! -e "$r/etc/dahdi" ]'
r=$(mkroot admin); mkdir -p "$r/etc/dahdi"; echo "echo_can mg2" > "$r/etc/dahdi/genconf_parameters"
run "$r" postinst configure ""
check "first install: an existing genconf_parameters is kept" '[ "$(cat "$r/etc/dahdi/genconf_parameters")" = "echo_can mg2" ]'
r=$(mkroot link); mkdir -p "$r/etc/dahdi" "$r/victim"; ln -s "$r/victim/x" "$r/etc/dahdi/genconf_parameters"
run "$r" postinst configure ""
check "first install: a dangling genconf_parameters link is not followed" '[ ! -e "$r/victim/x" ]'
r=$(mkroot upgrade); mkdir -p "$r/etc/dahdi"; run "$r" postinst configure 5.0.0.29
check "upgrade: genconf_parameters never seeded" '[ ! -e "$r/etc/dahdi/genconf_parameters" ]'

# Kea (R6): kea-dhcp4.conf is a conffile of kea-dhcp4-server; a drop-in (not a conffile) points
# kea-dhcp4 at Tlania's own /etc/kea/tlania-dhcp4.conf
KD=/usr/lib/systemd/system/kea-dhcp4-server.service.d/tlania.conf
check "kea drop-in shipped 0644 under /usr/lib/systemd/system" '[ "$(mode $KD)" = -rw-r--r-- ]'
check "kea drop-in is not a conffile, and no file under /etc/kea is shipped" \
    '! grep -q "$KD" "$T/ctl/conffiles" 2>/dev/null && ! awk "{print \$3}" "$T/list" | grep -q "^/etc/kea"'
check "kea drop-in: ExecStart reset to /etc/kea/tlania-dhcp4.conf, skipped until it exists" \
    'grep -qx "ExecStart=" "$T/root$KD" && grep -qx "ExecStart=/usr/sbin/kea-dhcp4 -c /etc/kea/tlania-dhcp4.conf" "$T/root$KD" && grep -qx "ConditionPathExists=/etc/kea/tlania-dhcp4.conf" "$T/root$KD"'
check "dhcpconfig writes /etc/kea/tlania-dhcp4.conf, never the conffile" \
    'grep -q "'"'"'kea_conf'"'"' *=> '"'"'/etc/kea/tlania-dhcp4.conf'"'"'" "$T/root/usr/share/tlania/privileged/dhcpconfig"'
# automatic backup cron file: Debian cron ignores /etc/cron.d names with a dot (run-parts
# naming), so the engine writes tlania-automatic-backup; postinst migrates the dotted
# automatic_backup.cron of older releases (rewriting its old automatic_backup.php line)
NEWC=etc/cron.d/tlania-automatic-backup OLDC=etc/cron.d/automatic_backup.cron
check "the automatic backup cron file name is valid for Debian cron (^[A-Za-z0-9_-]+\$)" \
    'grep -q "^CRON=/etc/cron\.d/tlania-automatic-backup\$" "$T/ctl/postinst" && echo tlania-automatic-backup | grep -Eqx "[A-Za-z0-9_-]+"'
check "the backup engine writes the dotless cron file name" \
    'grep -q "^\$BE_AUTOBACKUP_CRON = '"'"'/etc/cron.d/tlania-automatic-backup'"'"';" "$T/root/usr/share/tlania/privileged/backupengine"'
r=$(mkroot cron)
printf '%s\n' "59 23 * * * root /usr/bin/php -q /var/www/backup/automatic_backup.php" > "$r/$OLDC"
run "$r" postinst configure 5.0.0.29
check "postinst migrates the old cron line to the root-owned backupengine under the new name (same schedule)" \
    '[ "$(cat "$r/$NEWC")" = "59 23 * * * root /usr/share/tlania/privileged/backupengine --automatic" ] && [ ! -e "$r/$OLDC" ]'
check "run-parts accepts the migrated cron file name" '[ "$(run-parts --list "$r/etc/cron.d")" = "$r/$NEWC" ]'
check "the migrated cron file keeps mode 0644" '[ "$(stat -c %a "$r/$NEWC")" = 644 ]'
r=$(mkroot cronboth)
echo "new" > "$r/$NEWC"; echo "59 23 * * 7 root /usr/share/tlania/privileged/backupengine --automatic" > "$r/$OLDC"
run "$r" postinst configure 5.0.0.29
check "postinst removes the dotted cron file when the new one exists (new one kept)" \
    '[ "$(cat "$r/$NEWC")" = new ] && [ ! -e "$r/$OLDC" ]'
r=$(mkroot cronlink); mkdir -p "$r/victim"
printf '%s\n' "x /var/www/backup/automatic_backup.php" > "$r/victim/f"; ln -s "$r/victim/f" "$r/$OLDC"
run "$r" postinst configure 5.0.0.29
check "postinst does not edit or move through a link named automatic_backup.cron" \
    '[ "$(cat "$r/victim/f")" = "x /var/www/backup/automatic_backup.php" ] && [ ! -e "$r/$NEWC" ]'
# gentle-ai R1-001: the migration activates the old file under a name cron runs, so it only
# moves a file whose every command line is the engine's own; anything else stays inert
r=$(mkroot cronforeign)
printf '%s\n' "59 23 * * * root /usr/share/tlania/privileged/backupengine --automatic" "* * * * * root /tmp/foreign" > "$r/$OLDC"
run "$r" postinst configure 5.0.0.29
check "postinst leaves a dotted cron file with a foreign root command inert (not renamed)" \
    '[ -e "$r/$OLDC" ] && [ ! -e "$r/$NEWC" ] && grep -q "automatic_backup.cron" "$r/postinst.err"'
# gentle-ai R3/R4-kea-upgrade-outage: a configured kea-dhcp4.conf (written by an older
# dhcpconfig or by hand) is copied once to tlania-dhcp4.conf, so the drop-in keeps serving it
KC=etc/kea/kea-dhcp4.conf TC=etc/kea/tlania-dhcp4.conf
r=$(mkroot keacfg); echo '{"Dhcp4":{"subnet4":[{"id":1}]}}' > "$r/$KC"
KEA_DIST_MD5=0123456789abcdef0123456789abcdef run "$r" postinst configure 5.0.0.29
check "upgrade: a configured kea-dhcp4.conf is copied to tlania-dhcp4.conf (no DHCP outage)" \
    'cmp -s "$r/$KC" "$r/$TC" && [ "$(stat -c %a "$r/$TC")" = 644 ]'
r=$(mkroot keastock); echo stock > "$r/$KC"
KEA_DIST_MD5=$(md5sum < "$r/$KC" | cut -d" " -f1) run "$r" postinst configure 5.0.0.29
check "upgrade: the unmodified stock kea-dhcp4.conf is not copied (DHCP stays off)" '[ ! -e "$r/$TC" ]'
r=$(mkroot keaboth); echo old > "$r/$KC"; echo mine > "$r/$TC"
KEA_DIST_MD5=0123456789abcdef0123456789abcdef run "$r" postinst configure 5.0.0.29
check "upgrade: an existing tlania-dhcp4.conf is kept" '[ "$(cat "$r/$TC")" = mine ]'
r=$(mkroot kealink); mkdir -p "$r/victim"; echo old > "$r/$KC"; ln -s "$r/victim/k" "$r/$TC"
KEA_DIST_MD5=0123456789abcdef0123456789abcdef run "$r" postinst configure 5.0.0.29
check "upgrade: a link at tlania-dhcp4.conf is not followed" '[ ! -e "$r/victim/k" ]'
check "postinst reloads systemd so the kea drop-in takes effect (R3-dropin-no-reload)" \
    'grep -q "systemctl --system daemon-reload" "$T/ctl/postinst"'
# gentle-ai R1-kea-postinst-tmp-symlink: /etc/kea may be writable by _kea, so the copy is
# built in root-owned /etc with mktemp and renamed in with mv -T (a rename never follows a link)
check "kea copy: no predictable temporary name, mktemp outside /etc/kea, rename with mv -T" \
    '! grep -q "tmp\.\$\$" "$T/ctl/postinst" && grep -q "mktemp /etc/\.tlania-kea" "$T/ctl/postinst" && grep -q "mv -T" "$T/ctl/postinst"'
r=$(mkroot keanotice); echo '{"Dhcp4":{}}' > "$r/etc/kea/kea-dhcp4.conf"
KEA_DIST_MD5=0123456789abcdef0123456789abcdef run "$r" postinst configure 5.0.0.29
check "kea copy: a notice names both files (R4-kea-copy-diverges)" \
    'grep -q "tlania-dhcp4.conf" "$r/postinst.err" && grep -q "kea-dhcp4.conf" "$r/postinst.err"'
check "postrm reloads systemd on remove and purge so kea drops the drop-in (R3-postrm-no-daemon-reload)" \
    'grep -q "systemctl --system daemon-reload" "$T/ctl/postrm"'

# purge: generated files go, user data stays
purge_case() { # <name> <genconf content> <restore point: 0|1>
    local r; r=$(mkroot "$1"); mkdir -p "$r/etc/dahdi"
    printf '%s\n' "$2" > "$r/etc/dahdi/genconf_parameters"
    printf '%s\n' "root root 0700 $r/var/lib/tlania/backupengine" "asterisk asterisk 0750 $r/var/www/backup" > "$r/statoverride"
    [ "$3" = 1 ] && mkdir "$r/var/lib/tlania/backupengine/rp1"
    : > "$r/var/www/backup/back.tar"
    echo stock > "$r/etc/kea/kea-dhcp4.conf"
    for c in etc/kea/tlania-dhcp4.conf etc/cron.d/tlania-automatic-backup etc/cron.d/automatic_backup.cron etc/cron.daily/rm_recordings etc/cron.daily/rm_backups etc/cron.daily/rm_faxes; do
        : > "$r/$c"
    done
    run "$r" postrm purge || echo "rc!=0"
    echo "$r"
}
r=$(purge_case seeded "$seed" 0 | tail -1)
check "purge: generated cron files deleted" \
    '[ ! -e "$r/etc/cron.d/tlania-automatic-backup" ] && [ ! -e "$r/etc/cron.d/automatic_backup.cron" ] && [ ! -e "$r/etc/cron.daily/rm_recordings" ] && [ ! -e "$r/etc/cron.daily/rm_backups" ] && [ ! -e "$r/etc/cron.daily/rm_faxes" ]'
check "purge: Tlania's Kea configuration deleted, kea-dhcp4.conf of kea-dhcp4-server untouched" \
    '[ ! -e "$r/etc/kea/tlania-dhcp4.conf" ] && [ "$(cat "$r/etc/kea/kea-dhcp4.conf")" = stock ]'
check "purge: unchanged genconf_parameters seed deleted" '[ ! -e "$r/etc/dahdi/genconf_parameters" ]'
check "purge: both statoverrides removed, empty restore point directory removed" '[ ! -s "$r/statoverride" ] && [ ! -e "$r/var/lib/tlania/backupengine" ]'
check "purge: backups in /var/www/backup kept, and said" '[ -f "$r/var/www/backup/back.tar" ] && grep -q "backups kept in" "$r/postrm.err"'
check "purge: purge request written" '[ -f "$r/var/lib/tlania/modules/$P.purge" ]'
r=$(purge_case changed "echo_can mg2" 1 | tail -1)
check "purge: a changed genconf_parameters is kept" '[ "$(cat "$r/etc/dahdi/genconf_parameters")" = "echo_can mg2" ]'
check "purge: restore points kept, and said" '[ -d "$r/var/lib/tlania/backupengine/rp1" ] && grep -q "restore points kept in" "$r/postrm.err"'
for a in remove upgrade; do
    r=$(mkroot "post$a"); : > "$r/etc/cron.daily/rm_backups"; mkdir "$r/var/lib/tlania/backupengine/rp1"
    run "$r" postrm $a
    check "postrm $a: nothing deleted" '[ -e "$r/etc/cron.daily/rm_backups" ] && [ -d "$r/var/lib/tlania/backupengine/rp1" ] && [ ! -e "$r/var/lib/tlania/modules/$P.purge" ]'
done

# --- installer.php (kept in the repository, not shipped) ---
check "installer: no shell execution functions" \
    '! grep -Eq "(^|[^a-zA-Z_>:])(exec|system|passthru|shell_exec|popen|proc_open)[[:space:]]*\(|\`" "$INSTALLER"'
check "installer: no /tmp paths" '! grep -q /tmp "$INSTALLER"'
check "installer: refuses to run as root" 'grep -q posix_geteuid "$INSTALLER"'
check "installer: php -l" 'php -l "$INSTALLER"'

# --- privileged helpers of this unit ---
for h in dateconfig rchkconfig tlania_apt betachannel; do
    check "$h: php -l" 'php -l -d error_reporting=E_ALL "$PRIV/$h"'
    check "$h: no shell-string execution" \
        '! grep -Eq "(^|[^a-zA-Z_>:])(exec|system|passthru|shell_exec|popen)[[:space:]]*\(|\`" "$PRIV/$h"'
done
check "dateconfig: no /etc/sysconfig/clock" '! grep -q /etc/sysconfig/clock "$PRIV/dateconfig"'
check "dateconfig: no date -s" '! grep -Eq /bin/date "$PRIV/dateconfig"'
check "dateconfig: uses timedatectl" 'grep -q /usr/bin/timedatectl "$PRIV/dateconfig"'
check "rchkconfig: no chkconfig binary" '! grep -q /sbin/chkconfig "$PRIV/rchkconfig"'
check "rchkconfig: uses systemctl" 'grep -q /usr/bin/systemctl "$PRIV/rchkconfig"'
# T14.2: apt replaces dnf; ryum and repoconfig (dnf, /etc/yum.repos.d) are gone
check "ryum and repoconfig removed" '[ ! -e "$PRIV/ryum" ] && [ ! -e "$PRIV/repoconfig" ]'
check "tlania_apt: no dnf/yum/rpm" '! grep -Eq "/usr/bin/(dnf|yum|rpm)" "$PRIV/tlania_apt"'
check "tlania_apt: apt-get from the platform layer" 'grep -q "'"'"'bin.pkg_manager'"'"'" "$PRIV/tlania_apt"'
check "betachannel: deb822 Enabled: of apt.testing_suite in file.apt_sources" \
    'grep -q "TlaniaPlatform::get('"'"'apt.testing_suite'"'"')" "$PRIV/betachannel"'
check "betachannel: no dnf" '! grep -q dnf "$PRIV/betachannel"'
check "backupengine: untrusted SQL loaded with mysql --sandbox (T18.3 F1)" 'grep -q -- "--sandbox" "$PRIV/backupengine"'

# --- modules of this unit ---
check "shutdown: no at/echo pipeline" '! grep -Eq "\| *at now" "$MOD/shutdown/index.php"'
check "time_config: no strftime" '! grep -q strftime "$MOD/time_config/index.php"'
check "currency: no SQL built from the request" \
    '! grep -Eq "values\('"'"'currency'"'"','"'"'\\\$curr'"'"'\)|value='"'"'\\\$curr'"'"'" "$MOD/currency/libs/paloSantoCurrency.class.php"'
check "ping: es.lang translates Invalid host" 'grep -q "\"Invalid host\"=> \"Host inválido\"" "$MOD/ping/lang/es.lang"'
# the migration scripts read mysqlrootpwd with spaces around "=" (tlania.conf edited by hand)
for m in tlania_migration.sh tlania_migration_fpbx.sh; do
    expr=$(grep -o "s/^\[\[:space:\]\]\*mysqlrootpwd[^']*//p" "$top/setup/usr/sbin/$m" | head -1)
    check "$m: mysqlrootpwd read with optional spaces around =" \
        '[ "$(printf "mysqlrootpwd = s3 cr3t\n" | sed -n "$expr")" = "s3 cr3t" ]'
done
check "menu.xml: well-formed" 'php -r "exit(simplexml_load_file(\$argv[1]) === false ? 1 : 0);" "$top/menu.xml"'
finish
