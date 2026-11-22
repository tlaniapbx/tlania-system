#!/bin/bash
# Comprobaciones estáticas de empaquetado de tlania-system en EL10 (AlmaLinux 10, dnf, systemd).
# Uso: bash tests/packaging_test.sh   (desde cualquier lugar; termina con 1 ante cualquier FAIL)
set -u

REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
SPEC=$REPO/tlania-system.spec
INSTALLER=$REPO/setup/installer.php
PRIV=$REPO/setup/usr/share/tlania/privileged

fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
# check "descripción" comando...: PASS cuando el comando tiene éxito
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }
# refute "descripción" comando...: PASS cuando el comando falla (patrón ausente)
refute() { local d=$1; shift; if "$@" >/dev/null 2>&1; then fail "$d"; else pass "$d"; fi; }

# Spec sin %changelog (el historial puede mencionar cosas eliminadas).
BODY=$(mktemp)
trap 'rm -f "$BODY"' EXIT
sed '/^%changelog/,$d' "$SPEC" > "$BODY"
# Solo la sección %files.
FILES=$(sed -n '/^%files/,/^%changelog/p' "$SPEC")
# Solo la sección %post.
POST=$(sed -n '/^%post$/,/^%\(preun\|postun\|files\|clean\)/p' "$SPEC")
DEPRE='^(Requires|Recommends|Suggests)(\([a-z,]+\))?:[[:space:]]*'

# --- spec: dependencies ---
refute "spec: no file requires on /bin, /sbin, /usr/bin or /usr/sbin paths" \
    grep -Eq '^(Requires|Requires\([a-z,]+\)):[[:space:]]*/(usr/)?(s?bin)/' "$BODY"
for pkg in yum dhcp dhcp-server chkconfig net-tools dahdi wanpipe openfire hylafax; do
    refute "spec: no Requires on $pkg" grep -Eq "^Requires(\([a-z,]+\))?:[[:space:]]*$pkg([[:space:]]|$)" "$BODY"
done
# tampoco dependencias débiles de paquetes solo de el8: dnf trae sus builds de el8,
# cuya clave SHA1 EL10 rechaza
for pkg in dahdi dahdi-tools wanpipe openfire hylafax tlania-fax tlania-agenda php-simplepie; do
    refute "spec: no Requires/Recommends on el8-only $pkg" \
        grep -Eq "^(Requires|Recommends)(\([a-z,]+\))?:[[:space:]]*$pkg([[:space:]]|$)" "$BODY"
done
for pkg in kea NetworkManager iproute chrony at hdparm lshw util-linux procps-ng hostname systemd \
           cyrus-sasl dnf dnf-plugins-core coreutils tar rpm php-cli php-soap; do
    check "spec: requires $pkg" grep -Eq "^Requires(\([a-z,]+\))?:[[:space:]]*$pkg([[:space:]]|$)" "$BODY"
done
for pkg in postfix php-pecl-imap cyrus-imapd tlania-email_admin; do
    check "spec: $pkg is a Recommends" grep -Eq "^Recommends:[[:space:]]*$pkg([[:space:]]|$)" "$BODY"
    refute "spec: $pkg is not a hard Requires" grep -Eq "^Requires(\([a-z,]+\))?:[[:space:]]*$pkg([[:space:]]|$)" "$BODY"
done
refute "spec: no php-imap (not on EL10)" grep -Eq "${DEPRE}php-imap([[:space:]]|$)" "$BODY"

# --- spec: SysV, servicio, chown, /tmp ---
refute "spec: no /etc/init.d" grep -q 'init\.d' "$BODY"
refute "spec: no chkconfig" grep -q 'chkconfig' "$BODY"
refute "spec: no 'service' command" grep -Eq '(^|[;&|`[:space:]])(/sbin/)?service[[:space:]]+[a-z]' "$BODY"
refute "spec: no openfire handling" grep -Eqi '^[^#]*openfire' "$BODY"
refute "spec: no chown -R" grep -Eq 'chown[[:space:]]+(-[a-zA-Z]*R|.*[[:space:]]-R)' "$BODY"
refute "spec: no chown user.group syntax" grep -Eq 'chown[[:space:]].*asterisk\.asterisk' "$BODY"
refute "spec: no /tmp/ paths" grep -q '/tmp/' "$BODY"
refute "spec: no new_module" grep -q 'new_module' "$BODY"
check "spec: %pre queryformat is escaped" grep -q "queryformat='%%{VERSION}-%%{RELEASE}'" "$BODY"
refute "spec: no unescaped queryformat" grep -q "queryformat='%{VERSION}" "$BODY"
check "spec: %post merges menus" grep -q 'tlania-menumerge' <<<"$POST"
check "spec: %post installs databases with tlania-dbprocess" grep -q 'tlania-dbprocess "install"' <<<"$POST"
check "spec: %post updates databases with tlania-dbprocess" grep -q 'tlania-dbprocess "update"' <<<"$POST"
refute "spec: %post runs no PHP installer as root" grep -Eq '^[^#]*php[[:space:]]+[^ ]*installer\.php' <<<"$POST"
check "spec: genconf_parameters is only written when absent" \
    grep -Eq '\[ (! -e|! -f) /etc/dahdi/genconf_parameters \]' <<<"$POST"
refute "spec: genconf_parameters is not overwritten when present" \
    grep -Eq 'if \[ -f /etc/dahdi/genconf_parameters \]' <<<"$POST"

# --- spec: %files ---
refute "%files: does not claim /var/www/html/*" grep -Eq '^(%\{_localstatedir\}|/var)/www/html/\*' <<<"$FILES"
refute "%files: does not claim /var/www/html/modules as a directory" \
    grep -Eq '^(%dir[[:space:]]+)?(%attr\([^)]*\)[[:space:]]+)?/var/www/html/modules/?$' <<<"$FILES"
refute "%files: does not claim /var/www/html/libs as a directory" \
    grep -Eq '^(%dir[[:space:]]+)?(%attr\([^)]*\)[[:space:]]+)?/var/www/html/libs/?$' <<<"$FILES"
refute "%files: does not claim /var/www/backup as a directory" \
    grep -Eq '^(%dir[[:space:]]+)?(%attr\([^)]*\)[[:space:]]+)?/var/www/backup/?$' <<<"$FILES"
check "%files: lists this package's modules" grep -Eq '^/var/www/html/modules/\*' <<<"$FILES"
check "%files: lists paloSantoNetwork.class.php" grep -q '/var/www/html/libs/paloSantoNetwork.class.php' <<<"$FILES"
check "%files: privileged helpers are 0755 root:root" \
    grep -Eq '^%attr\(0?755, *root, *root\) /usr/share/tlania/privileged/\*' <<<"$FILES"
refute "%files: module code is not owned by asterisk" grep -Eq 'asterisk.*/var/www/html/modules' <<<"$FILES"
refute "spec: does not create /etc/dahdi in the payload" grep -Eq '(BUILD_ROOT|buildroot\})/etc/dahdi' "$BODY"

# --- installer.php ---
refute "installer: no shell execution functions" \
    grep -Eq '(^|[^a-zA-Z_>:])(exec|system|passthru|shell_exec|popen|proc_open)[[:space:]]*\(|`' "$INSTALLER"
refute "installer: no /tmp paths" grep -q '/tmp' "$INSTALLER"
check "installer: refuses to run as root" grep -q 'posix_geteuid' "$INSTALLER"
check "installer: php -l" php -l "$INSTALLER"

# --- helpers privilegiados de esta unidad ---
for h in dateconfig rchkconfig tlania_apt betachannel; do
    check "$h: php -l" php -l -d error_reporting=E_ALL "$PRIV/$h"
    refute "$h: no shell-string execution" \
        grep -Eq '(^|[^a-zA-Z_>:])(exec|system|passthru|shell_exec|popen)[[:space:]]*\(|`' "$PRIV/$h"
done
refute "dateconfig: no /etc/sysconfig/clock" grep -q '/etc/sysconfig/clock' "$PRIV/dateconfig"
refute "dateconfig: no date -s" grep -Eq '/bin/date' "$PRIV/dateconfig"
check "dateconfig: uses timedatectl" grep -q '/usr/bin/timedatectl' "$PRIV/dateconfig"
refute "rchkconfig: no chkconfig binary" grep -q '/sbin/chkconfig' "$PRIV/rchkconfig"
check "rchkconfig: uses systemctl" grep -q '/usr/bin/systemctl' "$PRIV/rchkconfig"
# T14.2: apt replaces dnf; ryum and repoconfig (dnf, /etc/yum.repos.d) are gone
refute "ryum and repoconfig removed" test -e "$PRIV/ryum" -o -e "$PRIV/repoconfig"
refute "tlania_apt: no dnf/yum/rpm" grep -Eq '/usr/bin/(dnf|yum|rpm)' "$PRIV/tlania_apt"
check "tlania_apt: apt-get from the platform layer" grep -q "'bin.pkg_manager'" "$PRIV/tlania_apt"
check "betachannel: deb822 Enabled: of apt.testing_suite in file.apt_sources" \
    grep -q "TlaniaPlatform::get('apt.testing_suite')" "$PRIV/betachannel"
refute "betachannel: no dnf" grep -q 'dnf' "$PRIV/betachannel"

# --- módulos de esta unidad ---
MOD=$REPO/modules
refute "shutdown: no at/echo pipeline" grep -Eq '\| *at now' "$MOD/shutdown/index.php"
refute "time_config: no strftime" grep -q 'strftime' "$MOD/time_config/index.php"
refute "currency: no SQL built from the request" grep -Eq "values\('currency','\\\$curr'\)|value='\\\$curr'" "$MOD/currency/libs/paloSantoCurrency.class.php"

# --- live-run fixes (L7) ---
check "spec: requires mariadb-any (works with mariadb 10.11 and mariadb11.8)" \
    grep -Eq '^Requires:[[:space:]]*mariadb-any([[:space:]]|$)' "$BODY"
refute "spec: no bare Requires on mariadb (conflicts with mariadb11.8)" \
    grep -Eq '^Requires:[[:space:]]*mariadb([[:space:]]|$)' "$BODY"
check "spec: owns /var/lib/tlania" grep -Eq '^%dir %attr\(0755, root, root\) /var/lib/tlania$' <<<"$FILES"

# --- herramientas RPM opcionales ---
if command -v rpmspec >/dev/null 2>&1; then
    check "rpmspec -P parses the spec" rpmspec -P "$SPEC"
else
    echo "SKIP: rpmspec not installed on this host"
fi

echo "----"
# ping: su mensaje "Invalid host" está traducido
check "ping: es.lang translates Invalid host" grep -q '"Invalid host"=> "Host inválido"' "$REPO/modules/ping/lang/es.lang"
# los scripts de migración leen mysqlrootpwd con espacios alrededor de "=" (tlania.conf editado a mano)
for m in tlania_migration.sh tlania_migration_fpbx.sh; do
    check "$m: mysqlrootpwd read with optional spaces around =" sh -c "printf 'mysqlrootpwd = s3 cr3t\n' | sed -n \"\$(grep -o \"s/^\\[\\[:space:\\]\\]\\*mysqlrootpwd[^']*//p\" '$REPO/setup/usr/sbin/$m' | head -1)\" | grep -qx 's3 cr3t'"
done

if [[ $fails -gt 0 ]]; then
    echo "$fails check(s) failed"
    exit 1
fi
echo "all checks passed"
