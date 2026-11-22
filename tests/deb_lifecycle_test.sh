#!/bin/bash
# shellcheck disable=SC2016,SC2034,SC2317  # check() evaluates its condition text later, in eval (variables are read there)
# Install, upgrade, remove, reinstall and purge of the tlania-system .deb on a booted Debian 13
# system (systemd as PID 1, root, apt able to reach a Debian mirror): T15.4d Verify.
#
#   TLANIA_DEB_DIR=<dir with the .deb files> tests/deb_lifecycle_test.sh
#
# Destructive for the system it runs on: run it only in a throwaway container started from
# tlania/base:deb13-clean (listed in .github/ci/skip: the CI container has no systemd as PID 1).
# tlania-framework and tlania-config-helpers come from $TLANIA_DEB_DIR/siblings when they are
# not installed. Asserts, with a seeded backup entry (an automatic backup row in FTP.db, a backup
# in /var/www/backup and a restore point in /var/lib/tlania/backupengine):
# - install: the framework pass applies the module (menus, databases, ACL tables in acl.db,
#   record); helpers 0755 root; restore point directory root 0700 with its statoverride;
#   genconf_parameters seeded because /etc/dahdi exists;
# - upgrade (same .deb reinstalled, the upgrade code path): data kept, an edited
#   genconf_parameters untouched;
# - remove: menus gone, databases, backups and restore points kept, record "removed";
# - reinstall: the pass updates (never installs over the kept databases), data intact;
# - purge: module databases dropped, acl.db kept, backups and restore points kept (and said),
#   generated cron files deleted, statoverride gone, genconf_parameters deleted only while it
#   is the unchanged seed.
set -u
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
check() { if eval "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1"; fi; }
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
mkdir -p /etc/dahdi   # as if dahdi-tools were installed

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

# seeded backup entry
sqlite3 $DB/FTP.db "insert or replace into automatic_backup (id, status) values (1, 'DAILY')"
mkdir -p /var/www/backup; : > /var/www/backup/back-lifecycle-seed.tar
mkdir -p $BE/lifecycle-seed; : > $BE/lifecycle-seed/manifest
printf '%s\n' "59 23 * * * root /usr/share/tlania/privileged/backupengine --automatic" > /etc/cron.d/automatic_backup.cron
: > /etc/cron.daily/rm_backups
check "seed: automatic backup row written" '[ "$(autob)" = 1 ]'

# --- upgrade: the same .deb again takes the upgrade path ($2 = installed version) ---
echo "echo_can mg2" > $GENCONF
dpkg -i "$deb" > "$T/upgrade.log" 2>&1; rc=$?
check "upgrade succeeds (rc=$rc)" '[ $rc = 0 ]'
check "upgrade: backup row, backup and restore point kept" '[ "$(autob)" = 1 ] && [ -f /var/www/backup/back-lifecycle-seed.tar ] && [ -f $BE/lifecycle-seed/manifest ]'
check "upgrade: an edited genconf_parameters is left alone" '[ "$(cat $GENCONF)" = "echo_can mg2" ]'
check "upgrade: restore point directory still 0700" '[ "$(stat -c %a $BE)" = 700 ]'
check "upgrade: menus still there" '[ "$(menus)" = 4 ]'

# --- remove ---
# paloMenu::deleteMenu (tlania-framework) climbs to the parent while the menu is the only child,
# so when "system" is the only top-level menu it climbs past the root and deletes nothing
# (reported to the parent as a framework defect). A real system always has other top-level
# menus (pbxconfig, reports, ...): one stand-in row reproduces that here.
sqlite3 $DB/menu.db "insert or ignore into menu (id, IdParent, Link, Name, Type, order_no) values ('lifecycle_top', '', '', 'stand-in', 'module', 99)"
dpkg -r $P > "$T/remove.log" 2>&1; rc=$?
check "remove succeeds (rc=$rc)" '[ $rc = 0 ]'
check "remove: system menus gone" '[ "$(menus)" = 0 ]'
check "remove: databases, backup row, backup and restore point kept (D40)" \
    '[ "$(autob)" = 1 ] && [ -f /var/www/backup/back-lifecycle-seed.tar ] && [ -f $BE/lifecycle-seed/manifest ]'
check "remove: generated cron files kept until purge" '[ -f /etc/cron.d/automatic_backup.cron ] && [ -f /etc/cron.daily/rm_backups ]'
check "remove: record kept as removed" '[ -e /var/lib/tlania/modules/$P.removed ]'

# --- reinstall after remove: update, never install over the kept databases ---
n0=$(wc -l < $SLOG)
dpkg -i "$deb" > "$T/reinstall.log" 2>&1; rc=$?
check "reinstall succeeds (rc=$rc)" '[ $rc = 0 ]'
check "reinstall: the pass logs update for $P, never install" \
    'tail -n +$((n0 + 1)) $SLOG | grep "$P" | grep -q update && ! tail -n +$((n0 + 1)) $SLOG | grep "$P" | grep -qw install'
check "reinstall: menus back, backup row intact" '[ "$(menus)" = 4 ] && [ "$(autob)" = 1 ]'

# --- purge (genconf_parameters back to the seed: it goes) ---
printf '%s\n' "echo_can oslec" "bri_sig_style bri" "context_lines from-pstn" "context_phones default" > $GENCONF
dpkg --purge $P > "$T/purge.log" 2>&1; rc=$?
check "purge succeeds (rc=$rc)" '[ $rc = 0 ]'
for n in $MODDBS; do
    check "purge: $n.db dropped by the pass" '[ ! -e $DB/$n.db ]'
done
check "purge: acl.db kept (deletable = no)" '[ -s $DB/acl.db ]'
check "purge: backup in /var/www/backup kept, and said" '[ -f /var/www/backup/back-lifecycle-seed.tar ] && grep -q "backups kept in /var/www/backup" "$T/purge.log"'
check "purge: restore point kept, and said" '[ -f $BE/lifecycle-seed/manifest ] && grep -q "restore points kept in $BE" "$T/purge.log"'
check "purge: statoverride removed" '! dpkg-statoverride --list $BE'
check "purge: generated cron files deleted" '[ ! -e /etc/cron.d/automatic_backup.cron ] && [ ! -e /etc/cron.daily/rm_backups ]'
check "purge: unchanged genconf_parameters seed deleted" '[ ! -e $GENCONF ]'
check "purge: module record gone" '[ ! -e $REC ] && [ ! -e /var/lib/tlania/modules/$P.purge ]'
check "purge: tlania-module-sync --check exits 0" 'tlania-module-sync --check'
finish
