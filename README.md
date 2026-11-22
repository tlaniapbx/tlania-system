```
  ___               _          _ 
 |_ _|___ ___  __ _| |__   ___| |
  | |/ __/ __|/ _` | '_ \ / _ \ |
  | |\__ \__ \ (_| | |_) |  __/ |
 |___|___/___/\__,_|_.__/ \___|_|
```

Tlania es una distribución y una interfaz gráfica de código abierto para sistemas de comunicaciones unificadas, basada en [Issabel](https://www.issabel.org/ "Sitio de Issabel").

Usa como núcleo el software de PBX de código abierto [Asterisk©](http://www.asterisk.org/ "Página de Asterisk").

System
----

Módulos de sistema de la interfaz de Tlania: red, DHCP, fecha y hora, apagado, respaldos
(backup y restore), repositorios y canal beta, panel (dashboard), detección de hardware,
moneda y ping.

Modernización (rama `modernization`)
----

Este repositorio ([tlaniapbx/tlania-system](https://github.com/tlaniapbx/tlania-system)) porta
el módulo a **AlmaLinux 10 + PHP 8.5 (Remi) + MariaDB 11.8 + systemd**, junto con
`tlania-framework`, `tlania-firstboot`, `tlania-config_helpers`, `tlaniaPBX` y `tlania-pbx`.
Desde 5.0.0-27 el paquete se llama `tlania-system` y reemplaza al paquete del nombre anterior al
actualizar (`Obsoletes`/`Provides`).

**Comandos que instala:** `/usr/sbin/tlania_migration.sh [-d] -b respaldo.tar` y
`/usr/sbin/tlania_migration_fpbx.sh [-d] -b respaldo.tgz` (migran un respaldo de Elastix/Issabel 4
o de FreePBX; `-h` muestra la ayuda), `switch_wanpipe_media`, y los programas privilegiados de
`/usr/share/tlania/privileged` (`backupengine`, `netconfig`, `dhcpconfig`, ...) que se ejecutan con
`tlania-helper`.

**Servicios del sistema en EL10:**

- **Red con NetworkManager:** EL10 no tiene `network-scripts` ni archivos `ifcfg`. El helper
  `netconfig` lee con `ip -j` y `nmcli` y escribe perfiles con `nmcli connection modify`; el
  nombre de host se fija con `hostnamectl` y `/etc/resolv.conf` queda a cargo de
  NetworkManager.
- **DHCP con Kea:** el servidor ISC `dhcpd` ya no existe en EL10. `dhcpconfig` genera
  `/etc/kea/kea-dhcp4.conf` (JSON), lo valida con `kea-dhcp4 -t` antes de reemplazarlo y
  maneja con systemctl el servicio de Kea que indica la capa de plataforma (`kea-dhcp4-server`
  en Debian 13). La lista de clientes lee el archivo de
  concesiones de Kea. Una configuración vieja de `dhcpd.conf` se usa una vez para migrar.
- **Fecha y hora:** `timedatectl` y chrony (sin `/etc/sysconfig/clock`). Poner la hora a mano
  apaga NTP y, si falla, lo deja como estaba.
- **Servicios y paquetes:** systemctl en lugar de service y chkconfig. Las versiones de los
  paquetes se consultan con `dpkg-query` y los paquetes `tlania*` se actualizan con el helper
  `tlania_apt` (`apt-get`), que reemplaza a `ryum`; el helper `repoconfig` se quitó.
- **Opcionales:** IMAP para PHP (`php-pecl-imap` de Remi), DAHDI, fax, agenda, correo,
  y SimplePie no existen en EL10 o no están portados: el panel y los respaldos siguen
  funcionando y avisan lo que falta. El panel ya no usa JpGraph: los indicadores se dibujan
  en el navegador (JustGage y flot) y se quitó el código JpGraph que había quedado sin uso.

**Seguridad (helpers que corren como root):**

- Todos los comandos se ejecutan con su lista de argumentos, sin shell, y las entradas se
  validan con listas permitidas (servicios, operaciones de apt, repositorios, nombres de
  respaldo, días de los crons).
- La contraseña root de MariaDB nunca va en la línea de comandos: se pasa en un archivo de
  opciones privado en `/run`.
- El restore revisa cada archivo de un respaldo (sin rutas absolutas, `..`, dispositivos ni
  enlaces), lo extrae en un directorio privado de root y lo instala archivo por archivo con
  el dueño de cada árbol. El restore del correo queda deshabilitado hasta portar
  `email_admin`.
- Los volcados SQL de un respaldo se cargan con una cuenta temporal de MariaDB que solo
  tiene permisos sobre la base que se restaura (nunca como root): un volcado alterado no
  puede crear cuentas, dar permisos, escribir archivos ni tocar otras bases.
- Un nombre de respaldo subido nunca llega a un shell: se guarda como
  `tlaniabackup-<fecha>-up.tar`.
- Los respaldos nuevos se llaman `tlaniabackup-<fecha>-xx.tar`; la lista, la descarga y el
  restore aceptan también los `issabelbackup-*` de Issabel 5 (los respaldos del sistema anterior).

**Empaquetado:** dependencias por paquete (no por ruta), `mariadb-any`, sin SysV ni archivos
en `/tmp` como root, y el RPM ya no reclama directorios del framework.

**Pruebas:** scripts en `tests/` (`php tests/<archivo>.php`, `bash tests/packaging_test.sh`).
La capa de docker `systemmodule` (repositorio de trabajo) instala el RPM sobre la imagen de
`pbx` para probarlo en vivo. Los cambios de red, poner la hora y apagar se prueban en una VM.

Paquete Debian (rama `debian13`)
----

En Debian 13 el módulo se publica como el paquete `tlania-system` (`all`, versión `5.0.0.29`,
que continúa la numeración del RPM 5.0.0-28). El directorio `debian/` vive junto al código
(formato `3.0 (native)`).

- **Menús y bases de datos:** el paquete instala `/usr/share/tlania/module_installer/tlania-system/`
  (`menu.xml`, `module.conf`, `setup/db`) y el activador de dpkg de `tlania-framework` hace el
  resto: menús, `dashboard.db`, `FTP.db`, `hardware_detector.db`, `network.db` y las tablas de
  perfiles en `acl.db`. Al quitar el paquete se borran los menús; las bases solo se borran con
  `purge` (`acl.db` nunca).
- **Respaldos:** los puntos de restauración del motor de respaldos viven en
  `/var/lib/tlania/backupengine` (root, 0700, con `dpkg-statoverride`) y los respaldos en
  `/var/www/backup`. Ni `remove` ni `purge` los borran: `purge` quita el directorio de puntos
  de restauración solo si está vacío y avisa dónde quedan los datos.
- **Archivos generados:** `purge` borra los archivos de cron que generan los ayudantes
  (`/etc/cron.d/tlania-automatic-backup`, `/etc/cron.daily/rm_*`). El cron de Debian ignora los
  nombres con punto, así que el `postinst` renombra un `automatic_backup.cron` anterior a
  `tlania-automatic-backup` (reescribiendo antes su línea antigua hacia `backupengine --automatic`).
- **DAHDI:** en la primera instalación, si existe `/etc/dahdi` y no hay
  `genconf_parameters`, se crea con `echo_can oslec`; `purge` lo borra solo si sigue idéntico.
- **Dependencias:** `tlania-framework (>= 5.0.0.32)` (trae `/usr/share/tlania/migration` y
  `tlania-import`), `tlania-config-helpers`, `network-manager`, `kea-dhcp4-server`, `chrony`,
  `at`, `mariadb-client`, `sasl2-bin` y las herramientas que usan los ayudantes; recomienda
  `postfix`, `cyrus-imapd` y `tlania-email-admin`; sugiere `libphp-simplepie`. Ya no hay
  `rpm`, `dnf`, `policycoreutils` ni `php-pecl-imap`.

Construcción e instalación (necesita los paquetes de Tlania de los que depende):

    sudo apt-get build-dep ./
    dpkg-buildpackage -us -uc -b
    sudo apt-get install ../tlania-system_5.0.0.29_all.deb

**Pruebas de empaquetado:** `TLANIA_DEB_DIR=.. bash tests/packaging_test.sh` (campos de control,
contenido, modos y scripts del mantenedor del `.deb`; el `postinst` y el `postrm` se ejecutan
sobre una raíz falsa). `tests/deb_lifecycle_test.sh` recorre instalación, actualización,
retirada, reinstalación y purga con un respaldo sembrado; necesita systemd como PID 1
(contenedor `tlania/base:deb13-clean`), por eso la CI lo salta.

License
----

GPLv2 or Later

>This program is free software; you can redistribute it and/or
>modify it under the terms of the GNU General Public License
>as published by the Free Software Foundation; either version 2
>of the License, or (at your option) any later version.

>This program is distributed in the hope that it will be useful,
>but WITHOUT ANY WARRANTY; without even the implied warranty of
>MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
>GNU General Public License for more details.

>You should have received a copy of the GNU General Public License
>along with this program; if not, write to the Free Software
>Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.

### jQuery 3 (noviembre 2026)

Requiere `tlania-framework >= 5.0.0-11` (jQuery 3.7.1, jQuery UI 1.14.2). Se reemplazó jquery.ibutton por un interruptor on/off propio compatible con jQuery 3 y se modernizó el código jQuery de los módulos (flot, facebox y jquery-filestyle parchados).
- Canal beta: el helper `betachannel` cambia el campo `Enabled:` de la sección del canal de pruebas en `/etc/apt/sources.list.d/tlania.sources` (formato deb822) y deja igual el resto del archivo; si falta el archivo o esa sección, desactivarlo no da error y activarlo informa que no está configurado.
- `hardware_detector` (corre como root) ya no sigue enlaces simbólicos en `/etc/asterisk` (que es de `asterisk`): escribe con un archivo temporal que renombra encima y lee con `O_NOFOLLOW`.
- DHCP "solo teléfonos" sin ningún prefijo MAC de teléfono válido se rechaza; antes dejaba el rango abierto a cualquier equipo.
- Respaldo de correo: incluye la base SASL (`/etc/sasldb2` en Debian 13; el miembro `sasldb2` de un respaldo de EL10, que venía de `/etc/sasl2/sasldb2`, se restaura en esa ruta); la restauración acepta cuentas sin contraseña en `email.db` (desde email_admin 5.0.0-12 solo están en `sasldb2`); los respaldos viejos siguen recreando las contraseñas desde `email.db` y después se borran esas copias en claro.

Créditos y licencia
----

Tlania está basada en [Issabel](https://www.issabel.org/) y es software de código abierto. Este repositorio conserva las licencias y los avisos de copyright del software original (ver el archivo `LICENSE`, la etiqueta `License` del paquete y las cabeceras de cada archivo).

La modernización de esta versión (AlmaLinux 10, PHP 8.5, Asterisk 24 y MariaDB 11.8) fue realizada por **Evert Daniel Romero Garrido** ([taniapbx@gmail.com](mailto:taniapbx@gmail.com)).
