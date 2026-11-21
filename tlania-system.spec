%define modname system
Name: tlania-system
Summary: Tlania System Module
Version: 5.0.0
Release: 28
License: GPL-2.0-only AND GPL-3.0-or-later
Group:   Applications/System
Source0: tlania-%{modname}-%{version}.tar.gz
BuildArch: noarch

# %%pre: rpm -q; %%post: tlania-menumerge, tlania-dbprocess
Requires(pre): coreutils
Requires(pre): rpm
Requires(post): tlania-framework >= 5.0.0-11
Requires(post): coreutils
Requires(preun): tlania-framework >= 5.0.0-11
Requires: tlania-framework >= 5.0.0-11
Conflicts: elastix-agenda < 2.2.0-1
Conflicts: elastix-pbx <= 2.4.0-15
Obsoletes: elastix-system
# Paquete con el nombre anterior (D5): la actualización lo reemplaza
Obsoletes: issabel-system < 5.0.0-27
Provides: issabel-system = %{version}-%{release}

# Páginas PHP y los helpers privilegiados (#!/usr/bin/php, pcntl_exec)
Requires: php-cli
Requires: php-pdo
Requires: php-pear
# Applet TelephonyHardware del dashboard (SoapClient)
Requires: php-soap
# Applets Emails y System: ext-imap no se compila para EL10 (no hay php-imap);
# Remi lo distribuye como php-pecl-imap. Los applets se degradan sin él.
Recommends: php-pecl-imap
# Applet News del dashboard: no hay paquete SimplePie para EL10 (solo el repositorio
# el8 de tlania, cuya clave SHA1 EL10 rechaza); el applet se degrada sin él.
Suggests: php-simplepie

# commands: date stat du rm chown df tar
Requires: coreutils
Requires: tar
# commands: dmsetup
Requires: device-mapper
# commands: rpm
Requires: rpm
# commands: dnf (ryum), dnf config-manager (betachannel; dnf4 on EL10)
Requires: dnf
Requires: dnf-plugins-core
# commands: systemctl, hostnamectl, timedatectl, systemd-run, shutdown
Requires: systemd
# commands: hostname
Requires: hostname
# commands: pidof, ps, free
Requires: procps-ng
# commands: runuser, setsid, lsblk
Requires: util-linux
# commands: ip
Requires: iproute
# configuración de red: nmcli (sin ifcfg/network-scripts en EL10)
Requires: NetworkManager
# Servidor DHCP: Kea DHCPv4 (ISC dhcpd no está disponible en EL10)
Requires: kea
# ping/tracepath para el módulo ping
Requires: iputils
# backupengine y los scripts de migración
Requires: findutils sed gawk php-process
# restorecon tras reescribir /etc/hosts y main.cf de postfix (opcional)
Recommends: policycoreutils
# Cliente NTP: chronyc
Requires: chrony
# commands: at, atq
Requires: at
# commands: hdparm
Requires: hdparm
# commands: lshw
Requires: lshw
# commands: mysqldump mysql (mariadb-any: lo proveen tanto el cliente mariadb
# 10.11 de EL10 como mariadb11.8, por lo que puede instalarse cualquiera de los dos stacks)
Requires: mariadb-any
# commands: saslpasswd2 (respaldo/restauración de las cuentas de correo)
Requires: cyrus-sasl

# Correo: netconfig y los respaldos usan postfix y cyrus-imapd cuando están presentes;
# el respaldo/restauración de email necesita las bibliotecas propiedad de root de tlania-email_admin
# (se omite con una advertencia cuando no está instalado).
Recommends: postfix
Recommends: cyrus-imapd
Recommends: tlania-email_admin

# DAHDI, wanpipe, mISDN, openfire y hylafax no tienen paquetes para EL10: el
# detector de hardware y las listas de servicios se degradan sin ellos, por lo que no
# son dependencias (ni siquiera débiles: dnf traería sus builds el8).

%description
Tlania System Module

%prep
%setup -n %{name}-%{version}

%install
rm -rf %{buildroot}

# Archivos provistos por todos los módulos de Tlania
mkdir -p %{buildroot}/var/www/html/libs/
mkdir -p %{buildroot}/var/www/backup
rm -rf modules/userlist/
mv modules/ %{buildroot}/var/www/html/

install -m 0644 setup/paloSantoNetwork.class.php %{buildroot}/var/www/html/libs/
# automatic_backup.php ya no se instala en /var/www/backup escribible por
# asterisk: cron ejecuta el backupengine --automatic propiedad de root
install -d -m 0700 %{buildroot}/var/lib/tlania/backupengine
rm -f setup/paloSantoNetwork.class.php setup/automatic_backup.php

# Helpers privilegiados (se ejecutan como root mediante tlania-helper, que requiere
# 0755 root:root)
install -d %{buildroot}/usr/share/tlania/privileged/
install -m 0755 setup/usr/share/tlania/privileged/* %{buildroot}/usr/share/tlania/privileged/

# switch_wanpipe_media, tlania_migration*.sh
install -d %{buildroot}/usr/sbin/
install -m 0755 setup/usr/sbin/* %{buildroot}/usr/sbin/
rm -rf setup/usr

# La siguiente carpeta debe contener todos los datos que requiere el instalador,
# que no pueden ser manejados por RPM.
install -d %{buildroot}/usr/share/tlania/module_installer/%{name}-%{version}-%{release}/
mv setup/ menu.xml %{buildroot}/usr/share/tlania/module_installer/%{name}-%{version}-%{release}/

%pre
mkdir -p /usr/share/tlania/module_installer/%{name}-%{version}-%{release}/
touch /usr/share/tlania/module_installer/%{name}-%{version}-%{release}/preversion_%{modname}.info
if [ $1 -eq 2 ]; then
    rpm -q --queryformat='%%{VERSION}-%%{RELEASE}' %{name} > /usr/share/tlania/module_installer/%{name}-%{version}-%{release}/preversion_%{modname}.info
fi

%post
pathModule="/usr/share/tlania/module_installer/%{name}-%{version}-%{release}"
preversion=$(cat "$pathModule/preversion_%{modname}.info" 2>/dev/null)
rm -f "$pathModule/preversion_%{modname}.info"

# Agregar el módulo a los menús de Tlania.
tlania-menumerge "$pathModule/menu.xml"

if [ $1 -eq 1 ]; then #install
    # La base de datos del instalador
    tlania-dbprocess "install" "$pathModule/setup/db"

    # DAHDI es opcional (sin paquete para EL10). Cuando dahdi-tools está instalado y
    # aún no tiene genconf_parameters, seleccionar oslec como cancelador de eco por defecto.
    # Un archivo existente es del administrador (o de dahdi-tools) y se conserva.
    if [ -d /etc/dahdi ] && [ ! -e /etc/dahdi/genconf_parameters ]; then
        printf '%%s\n' "echo_can oslec" "bri_sig_style bri" \
            "context_lines from-pstn" "context_phones default" > /etc/dahdi/genconf_parameters
    fi
elif [ $1 -eq 2 ]; then #update
    tlania-dbprocess "update" "$pathModule/setup/db" "$preversion"
fi

# Los respaldos automáticos solían ejecutar /var/www/backup/automatic_backup.php como root
# desde cron, un archivo que el usuario asterisk puede reemplazar: apuntar las entradas existentes
# al helper propiedad de root (mismo horario)
if [ -f /etc/cron.d/automatic_backup.cron ] && grep -q '/var/www/backup/automatic_backup.php' /etc/cron.d/automatic_backup.cron; then
    sed -i 's#root[[:space:]].*/var/www/backup/automatic_backup\.php.*$#root /usr/share/tlania/privileged/backupengine --automatic#' /etc/cron.d/automatic_backup.cron
fi
rm -f /var/www/backup/automatic_backup.php

# setup/installer.php ya no tiene pasos (los menús y las bases de datos se manejan
# arriba), por lo que el RPM no lo ejecuta.

%preun
pathModule="/usr/share/tlania/module_installer/%{name}-%{version}-%{release}"
if [ $1 -eq 0 ] ; then # Validation for desinstall this rpm
  echo "Delete System menus"
  tlania-menuremove "%{modname}"

  echo "Dump and delete %{name} databases"
  tlania-dbprocess "delete" "$pathModule/setup/db"
fi

%files
%defattr(-, root, root, -)
/var/www/html/modules/*
/var/www/html/libs/paloSantoNetwork.class.php
%dir %attr(0755, root, root) /var/lib/tlania
%dir %attr(0700, root, root) /var/lib/tlania/backupengine
/usr/share/tlania/module_installer/*
%attr(0755, root, root) /usr/share/tlania/privileged/*
%attr(0755, root, root) /usr/sbin/*

%changelog
* Sat Nov 21 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-28
- dashboard: the upstream MIT license text of JustGage 1.1.0 ships next to the vendored
  copy; THIRD_PARTY.md has no license left "not stated" (T6.11).

* Sat Nov 21 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-27
- Renamed from issabel-system; part of Tlania 0.1.0 alpha.
- Restore also accepts the issabelbackup-* tarballs of Issabel 5 (new backups
  are named tlaniabackup-*).
- betachannel switches the tlania-testing repository shipped by tlania-release
  (it pointed at a renamed tlania-cinco-beta id that no repository provides).

* Sat Nov 21 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-26
- Dashboard TelephonyHardware applet: local detection only; the card
  registration form against the Issabel SOAP webservice
  (cloud.issabel.org) is removed.
- Dashboard News applet: the feed comes from the issabel_news_channel
  setting, default the project releases Atom feed (no more cloud.issabel.org;
  an old Issabel value is cleared on first use); "off" disables it. Fetched
  server side with a 3 s timeout and a 1 h cache, so the dashboard does not
  hang without Internet access.
- Ping/traceroute page starts with an empty host instead of www.issabel.org;
  the backup Decrypt help no longer names the my.issabel.com portal.
- issabel_migration.sh: after restoring an Elastix/Issabel backup MODULE_REPO is
  set empty instead of the Issabel module repository (no online module
  check; modules come from dnf).
- License tag in SPDX form (GPL-2.0-only AND GPL-3.0-or-later), matching the license texts and source headers.

* Fri Nov 20 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-25
- backupengine: the chan_sip warning after a restore points to the sip2pjsip converter.

* Fri Nov 20 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-24
- backupengine: after restoring a backup from an older install it warns about tech=sip
  devices and trunks and about custom dialplan that calls removed Asterisk APIs (Macro).

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-23
- ping: "Invalid host" translated.
- Migration scripts read mysqlrootpwd with spaces around "=".

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-22
- Email restore: the restored sasldb2 gets root:mail 0640 before the Cyrus
  admin logs in (every IMAP login failed with a root:root sasldb2).

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-21
- Email restore: /etc/sasl2 is root-only, sasldb2 is allowlisted (the
  restore refused it).

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-20
- Email backup/restore: the backup carries /etc/sasl2/sasldb2 and the
  restore accepts accounts without a password in email.db (email_admin
  5.0.0-12 keeps none there); older backups still recreate the SASL users
  from email.db, whose clear copies are then removed.

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-19
- DHCP for phones only without a valid phone MAC prefix is refused; it
  used to leave the pool open to every client.

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-18
- hardware_detector (root) no longer follows symlinks in /etc/asterisk,
  which asterisk owns: files are written through a temporary file renamed
  over the destination and read with O_NOFOLLOW.

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-17
- betachannel: disabling the Issabel beta repository when it does not exist
  (EL10 installs no Issabel EL8 repositories) succeeds; enabling it reports
  that the repository is not configured.

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-16
- issabel_migration.sh no longer sets the issabelPBX admin password to
  sha1(md5_password) (the hash itself, and sha1('') now that most users keep
  only the salted password_hash).

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-15
- backupengine: a restore of acl.db keeps the current admin web password in
  both formats (md5_password and the salted password_hash, added to an older
  acl.db); when it cannot be read the restored admin row is kept instead of
  writing a fixed default.

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-14
- backupengine: MariaDB accounts restore again from MariaDB >= 10.4 backups
  (the DEFINER view definitions of the mysql schema dump are not loaded).

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-13
- backupengine: SQL dumps are restored with a throwaway MariaDB account
  limited to the target database, never as MariaDB root (a tampered dump
  can no longer create accounts, grant privileges or reach other databases).

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-12
- jQuery 3: betachannel switch replaces jquery.ibutton; flot, facebox,
  jquery-filestyle and the dashboard applets patched for jQuery 3; module JS
  ported.
- Requires issabel-framework >= 5.0.0-11 (jQuery 3.7.1, jQuery UI 1.14.2).

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-11
- backupengine (SECURITY): mysql_db restore no longer runs GRANT ... TO root
  IDENTIFIED BY (it created root@'%'); a leftover root@'%' with the current
  root password is dropped. The mysql dump loads into a scratch database and
  only application accounts are recreated (mysql.user is a view on MariaDB
  11). em_db without em_mailbox keeps the live mailboxes. --tmpdir is only
  /var/www/backup; restores refuse archives over 1,000,000 members or that
  would leave under 256 MiB free.

* Tue Nov 17 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-10
- dashboard: remove the dead JpGraph code (DashboardHelper graph helpers,
  action=graphic); the gauges are JustGage and the graph is flot, in the
  browser.

* Mon Nov 16 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-9
- Email restore: Cyrus spool restored 0600/0700, delayed-delete mailboxes
  expunged before the restore (cyr_expire -D 0), per-account quota repair
  fallback, refused email.db rows removed from the restored database.

* Mon Nov 16 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-8
- backupengine: email backup/restore enabled again through the root-owned
  issabel-email_admin libraries (/usr/share/issabel/libs/email), never the
  web tree; names from email.db are validated before IMAP, saslpasswd2 and
  postconf; EL10 cyrus-imapd 3.8 tools run as cyrus; el7/el8 spools are
  registered with reconstruct -P and upgraded with reconstruct -V max.
- Recommends issabel-email_admin.

* Sun Nov 15 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-7
- Requires mariadb-any (EL10 mariadb 10.11 or mariadb11.8); own
  /var/lib/issabel.
- Dashboard graphs degrade when JpGraph is not installed; CommunicationActivity
  works without issabel-reports.
- backupengine: optional components (DAHDI, faxes, tftpboot, FOP, IMAP spool)
  are skipped with a warning on backup and restore, the restore working tree
  is removed on every exit path, --autobackup off removes the cron file.
- Uploaded backups are stored as issabelbackup-<date>-up.tar so the GUI can
  restore and delete them; dateconfig restores NTP when set-time fails; UTC
  is selectable in time_config.
- EL10 packaging: package requires instead of /bin and /sbin paths; drop
  yum, chkconfig, dhcp, net-tools and dahdi; Kea, NetworkManager, chrony,
  dnf and systemd instead; postfix, cyrus-imapd and php-pecl-imap as
  Recommends, php-simplepie as Suggests.
- %%post: no openfire service/chkconfig handling, no /tmp/new_module, no
  installer.php run as root; /etc/dahdi/genconf_parameters is only created
  when DAHDI is installed and the file is absent.
- %%pre queryformat escaped; %%files lists only the files of this package
  (no /var/www/html/*, /var/www/html/libs or /var/www/backup directories).
- dateconfig uses timedatectl (set-timezone, set-ntp, set-time) instead of
  /etc/sysconfig/clock and date -s; rchkconfig uses systemctl, ryum uses dnf
  with an allowlist of Issabel packages, repoconfig only edits Issabel
  repositories, betachannel uses dnf config-manager --set-enabled.
