#!/bin/bash
# Tlania PBX
# Open Source IP Telephony and Unified Communications
# https://github.com/tlaniapbx
# Based on Issabel 5
#
# Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
# Modified for Tlania: first modification 2026-11-15, last modification 2026-11-21.
#
# SPDX-FileCopyrightText: Copyright (C) 2017 Issabel Foundation
# SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Copyright (C) 2017 Issabel Foundation
#
# This program is free software; you can redistribute it and/or
# modify it under the terms of the GNU General Public License
# as published by the Free Software Foundation; either
# version 2 of the License, or (at your option) any later
# version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program; if not, write to the Free Software Foundation,
# Inc., 59 Temple Place - Suite 330, Boston, MA 02111-1307, USA.

PATH=/usr/sbin:/usr/bin:/sbin:/bin
export PATH

# Capa de plataforma (solo la copia propiedad de root). El respaldo antiguo conserva los nombres de sus archivos
# (tftpboot.tgz, var.spool.imap.tgz: el formato de origen, que se lee tal cual); los directorios en los que se
# restauran, y la copia tomada antes de la migración, son los de este sistema.
# shellcheck source=/dev/null
. /usr/share/tlania/platform.sh
TFTP_ROOT=$(platform_get dir.tftp_root) || { echo "Error: platform layer unavailable (dir.tftp_root)"; exit 1; }
MAIL_PARTITION=$(platform_get dir.cyrus_partition) || { echo "Error: platform layer unavailable (dir.cyrus_partition)"; exit 1; }

# Se ejecuta como root (tlania-helper migration). La contraseña de root de MariaDB nunca
# va en una línea de comandos: mysql/mysqldump la leen de un archivo de opciones 0600 en un
# directorio privado bajo /run (tmpfs solo de root) que se elimina al salir.
MYSQL_CNF_DIR=$(mktemp -d /run/tlania-migration.XXXXXX) || {
    echo "Error: cannot create a private directory in /run"
    exit 1
}
trap 'rm -rf -- "$MYSQL_CNF_DIR"' EXIT
MYSQLPWD=$(sed -n 's/^[[:space:]]*mysqlrootpwd[[:space:]]*=[[:space:]]*//p' /etc/tlania.conf | head -n 1)
MYSQL_DEFAULTS=()
if [[ $MYSQLPWD == *\"* && $MYSQLPWD == *\'* ]]; then
    # la sintaxis del archivo de opciones no puede contener ambos tipos de comillas
    export MYSQL_PWD=$MYSQLPWD
else
    if [[ $MYSQLPWD == *\"* ]]; then _q="'"; else _q='"'; fi
    ( umask 077
      printf '[client]\nuser=root\npassword=%s%s%s\n' "$_q" "${MYSQLPWD//\\/\\\\}" "$_q" \
          > "$MYSQL_CNF_DIR/client.cnf" )
    MYSQL_DEFAULTS=(--defaults-extra-file="$MYSQL_CNF_DIR/client.cnf")
fi
unset MYSQLPWD _q
mysql() { command mysql "${MYSQL_DEFAULTS[@]}" "$@"; }
mysqldump() { command mysqldump "${MYSQL_DEFAULTS[@]}" "$@"; }

# Ejecutar un comando como el usuario asterisk, solo con argv
as_asterisk() { setsid -w runuser -u asterisk -- "$@"; }

DATADIR=$(mktemp -d "/var/spool/tlania_migration.$(date +%s).XXXXXX") || {
    echo "Error: cannot create the migration work directory"
    exit 1
}
TEMPDB=migration_asterisk_$RANDOM
#DATADIR="/var/spool/tlania_migration"
#BACKUPFILE=$1
PARSED_OPTIONS=$(getopt -n "$0"  -o dhb: --long "dadhi,help,backup-file:"  -- "$@")
alias cp=cp
alias mv=mv

MYLANG=$(sqlite3 /var/www/db/settings.db "select value from settings where key='language'")
[[ $MYLANG =~ ^[A-Za-z]{2,3}([_-][A-Za-z]{2,4})?$ ]] || MYLANG=en
CURDIR=$(pwd)
LANGFILE="$CURDIR/lang/$MYLANG.lang"

# Traducir un mensaje. El archivo de idioma es contenido web, por lo que lo carga
# PHP ejecutándose como asterisk, y el mensaje se pasa como argumento.
print () {
    as_asterisk php -r 'if (is_file($argv[1])) include $argv[1]; echo isset($arrLangModule[$argv[2]]) ? $arrLangModule[$argv[2]] : $argv[2];' -- "$LANGFILE" "$1"
}

function print_usage {
    echo "Usage:"
    echo "$0 [OPTIONS]"
    echo "OPTIONS:"
    echo "-d --dahdi: Restore DAHDI files"
    echo "-b --backup-file: Backup file to restore"
    echo "-h --help: Show help"
    exit 1
}

function open_backup_file {
    if ! [ -s "$BACKUPFILE" ]
    then
        print 'No file to restore'
	echo
        exit 1
    fi
    if [ "$BACKUPFILE" == "" ]
    then
        print 'No backup file in arguments'
	echo
        exit 1
    fi
    mkdir -p "$DATADIR"
    tar -xf "$BACKUPFILE" -C $DATADIR
    if [ ! -d $DATADIR/backup ]
    then
        mv $DATADIR/backup* /$DATADIR/backup
    fi
    cd $DATADIR/backup
    if [ -f $DATADIR/backup/mysqldb_asterisk.tgz ]
        then
    tar -xzf mysqldb_asterisk.tgz 2>&1 >/dev/null
    fi
    if [ -f $DATADIR/backup/mysql_mysql.tgz ]
        then
    tar -xzf mysql_mysql.tgz 2>&1 >/dev/null
    fi
    if [ -f $DATADIR/backup/endpointconfig_mysql.tgz ]
        then
    tar -xzf endpointconfig_mysql.tgz 2>&1 >/dev/null
    fi
    if [ -f $DATADIR/backup/roundcubedb_mysql.tgz ]
        then
    tar -xzf roundcubedb_mysql.tgz 2>&1 >/dev/null
    fi
    if [ -f $DATADIR/backup/meetme_mysql.tgz ]
        then
    tar -xzf meetme_mysql.tgz 2>&1 >/dev/null
    fi
}

function restore_asterisksql {
    if ! [ -f $DATADIR/backup/mysqldb_asterisk/asterisk.sql ]
    then
        return 1
    fi
    sed -i -e s/freepbx_settings/issabelpbx_settings/g $DATADIR/backup/mysqldb_asterisk/asterisk.sql
    sed -i -e s/freepbx_log/issabelpbx_log/g $DATADIR/backup/mysqldb_asterisk/asterisk.sql    
    mysql -uroot asterisk < $DATADIR/backup/mysqldb_asterisk/asterisk.sql
    # sin repositorio de módulos en línea: los módulos se actualizan con apt
    echo "update tlaniapbx_settings set value='',defaultval='',emptyok=1 where keyword='MODULE_REPO';" | mysql -uroot asterisk
    if ! [ -f $DATADIR/backup/mysqldb_asterisk/asteriskcdrdb.sql ] 
        then
                return 1
        fi
    mysql -uroot asteriskcdrdb < $DATADIR/backup/mysqldb_asterisk/asteriskcdrdb.sql
}

function restore_asteriskfiles {
    if ! [ -f $DATADIR/backup/etc.asterisk.tgz ]
    then
                return 1
        fi
    tar --exclude='manager.conf' --exclude='cdr_mysql.conf' --exclude='cbmysql.conf' -xzf $DATADIR/backup/etc.asterisk.tgz --strip-components=1 -C /etc/asterisk --wildcards "*_custom.conf" 2>&1 >/dev/null
    if [ "$RESTORE_DAHDI" != "1" ]
    then
        for i in $(ls $DATADIR/*dahdi*conf.pre)
        do
            cp -fp $i /etc/asterisk/$(basename $i .pre)
        done
    fi
}

function restore_sqlite_dbs {
    #REVISAR: creo que menu.db no va
    rm -f $DATADIR/backup/menu.db
    if [ -f $DATADIR/backup/acl.db ]; then
        mv $DATADIR/backup/acl.db $DATADIR/backup/acl.db.bkp
    fi
    # el acl.db del backup se apartó antes, por lo que la contraseña web actual
    # del administrador se mantiene tal cual. El administrador de tlaniaPBX (ampusers) conserva su propia
    # contraseña: antes se establecía como sha1(md5_password), es decir, como el
    # propio hash, y md5_password ahora es '' para la mayoría de usuarios (password_hash con sal).
    for i in $(ls $DATADIR/backup/*.db 2>/dev/null)
    do
        cp -bfp $i /var/www/db/
    done
    chown -R asterisk:asterisk /var/www/db
}

function restore_sounds {
    if ! [ -f $DATADIR/backup/var.lib.asterisk.sounds.custom.tgz ]
    then
                return 1
        fi
    tar -xzf $DATADIR/backup/var.lib.asterisk.sounds.custom.tgz --strip-components=1 -C /var/lib/asterisk/sounds/custom 2>&1 >/dev/null
}

function restore_astdb {
    if ! [ -f $DATADIR/backup/astdb.sqlite3 ]; then
        return 1
    fi
    cp -fp $DATADIR/backup/astdb.sqlite3 /var/lib/asterisk/
}

function restore_moh {
    if [ -f $DATADIR/backup/var.lib.asterisk.mohmp3.tgz -a -d /var/lib/asterisk/mohmp3 ]; then
        tar -xzf $DATADIR/backup/var.lib.asterisk.mohmp3.tgz --strip-components=1 -C /var/lib/asterisk/mohmp3 2>&1 >/dev/null
    fi

    if [ -f $DATADIR/backup/var.lib.asterisk.moh.tgz -a -d /var/lib/asterisk/moh ]; then
        tar -xzf $DATADIR/backup/var.lib.asterisk.moh.tgz --strip-components=1 -C /var/lib/asterisk/moh 2>&1 >/dev/null
    fi
}

function restore_endpoint {
    if ! [ -f $DATADIR/backup/tftpboot.tgz ]; then
        return 1
    fi

    if ! [ -d "$TFTP_ROOT" ]; then
        return 1
    fi

    tar -xzf $DATADIR/backup/tftpboot.tgz --strip-components=1 -C "$TFTP_ROOT" 2>&1 >/dev/null
    if ! [ -f $DATADIR/backup/endpointconfig.sql ]; then
        return 1
    fi
    mysql -uroot endpointconfig < $DATADIR/backup/endpointconfig.sql 
}

function restore_faxes {
    if ! [ -f $DATADIR/backup/var.www.faxes.tgz ]
    then
                return 1
        fi
    tar -xzf $DATADIR/backup/var.www.faxes.tgz --strip-components=1 -C /var/www/faxes 2>&1 >/dev/null
}

function restore_mail {
    if ! [ -f $DATADIR/backup/var.spool.imap.tgz ]
    then
                return 1
        fi
    tar -xzf $DATADIR/backup/var.spool.imap.tgz --strip-components=1 -C "$MAIL_PARTITION" 2>&1 >/dev/null
    if ! [ -f $DATADIR/backup/roundcubedb.sql ]
    then
                return 1
        fi
    mysql -uroot roundcubedb < $DATADIR/backup/roundcubedb.sql
}

function restore_mysqldb {
    if ! [ -f $DATADIR/backup/mysql.sql ]
    then
                return 1
        fi
    mysql -uroot mysql $DATADIR/backup/mysql.sql
}
function restore_dahdi {
    if ! [ -f $DATADIR/backup/etc.dahdi.tgz ]
        then
                return 1
        fi
        tar -xzf $DATADIR/backup/etc.dahdi.tgz --strip-components=1 -C /etc/dahdi 2>&1 >/dev/null
}
function restore_monitor {
        if ! [ -f $DATADIR/backup/var.spool.asterisk.monitor.tgz ]
        then
                return 1
        fi
        tar -xzf $DATADIR/backup/var.spool.asterisk.monitor.tgz --strip-components=1 -C /var/spool/asterisk/monitor 2>&1 >/dev/null
}
function restore_voicemail {
        if ! [ -f $DATADIR/backup/var.spool.asterisk.voicemail.tgz ]
        then
                return 1
        fi
        tar -xzf $DATADIR/backup/var.spool.asterisk.voicemail.tgz --strip-components=1 -C /var/spool/asterisk/voicemail 2>&1 >/dev/null
}

function check_versions {
    if grep -qE 'id="elastix" ver="4|id="elastix" ver="2.5|id="issabelpbx" ver="2.11' $DATADIR/backup/versions.xml
    then
            print 'Elastix Version OK'
	    echo
    else
            print 'Wrong Elastix Version or Backup File'
	    echo
            exit 1
    fi

    if grep -qE 'id="freepbx" ver="2.11|id="issabelpbx" ver="2.11' $DATADIR/backup/versions.xml
    then
            print 'FreePBX Version OK'
	    echo
    else
            print 'Wrong FreePBX Version or Backup File'
	    echo
            exit 1
    fi
}

function parse_args {
    #PARSED_OPTIONS=$(getopt -n "$0"  -o dhb: --long "dadhi,help,backup-file:"  -- "$@")
    #Argumentos incorrectos, algo ha ido mal con el comando getopt.
    if [ $? -ne 0 ];
    then
        print 'ERROR getting args'
        exit 1
    fi
    eval set -- "$PARSED_OPTIONS"

    while true
    do
          case "$1" in
            -h|--help)
            print_usage
                 shift;;
            -d|--dahdi)
            RESTORE_DAHDI=1
              shift;;
            -b|--backup-file)
                  if [ -n "$2" ];
                  then
                BACKUPFILE=$2
                  fi
                  shift 2;;
            --)
                  shift
                  break;;
            *) 
            echo "Invalid option $1"
            print_usage
            exit 1 ;;
          esac
    done
}

function keep_files {
    for i in $(ls /etc/asterisk/*dahdi*conf)
    do
        cp  -p $i $DATADIR/$(basename $i).pre
    done
    mysqldump --opt -uroot asterisk > $DATADIR/asterisk.sql.pre
        mysqldump --opt -uroot asteriskcdrdb > $DATADIR/asteriskcdrdb.sql.pre
    cd /
    tar -czf $DATADIR/etc.asterisk.tgz.pre etc/asterisk 2>&1 >/dev/null
    tar -czf $DATADIR/etc.dahdi.tgz.pre etc/dahdi 2>&1 >/dev/null
    tar -czf $DATADIR/etc.dahdi.tgz.pre etc/dahdi 2>&1 >/dev/null
    tar -czf $DATADIR/var.lib.asterisk.sounds.custom.tgz.pre var/lib/asterisk/sounds/custom 2>&1 >/dev/null
    if [ -d "$TFTP_ROOT" ]; then
        tar -czf $DATADIR/tftpboot.tgz.pre -C "$(dirname "$TFTP_ROOT")" "$(basename "$TFTP_ROOT")" 2>&1 >/dev/null
    fi
}

function update_acl {
# Importar users distintos a admin
    sqlite3 $DATADIR/backup/acl.db.bkp "select name,description,md5_password,extension from acl_user where name<>'admin'" | awk -F\| '{ print "INSERT INTO acl_user (name,description,md5_password,extension) VALUES (\"" $1"\",\""$2"\",\""$3"\",\""$4"\");"}' | sqlite3 /var/www/db/acl.db
# Relacion user/group
    sqlite3 $DATADIR/backup/acl.db.bkp "select id_user,id_group from acl_membership where id_user>1" | awk -F\| '{ print "INSERT INTO acl_membership (id_user,id_group) VALUES (\""$1"\",\""$2"\");"}' | sqlite3 /var/www/db/acl.db
# Creo grupos custom, sin asignarle modulos
    sqlite3 $DATADIR/backup/acl.db.bkp "select name,description from acl_group where id>3" | awk -F\| '{ print "INSERT INTO acl_group (name,description) VALUES (\""$1"\",\""$2"\");"}' | sqlite3 /var/www/db/acl.db
}

function restore_asterisktempsql {
        if ! [ -f $DATADIR/backup/mysqldb_asterisk/asterisk.sql ]
        then
        NOSQLFILE=1
                return 1
        fi
        MYSQLFILE=$DATADIR/backup/mysqldb_asterisk/asterisk.sql
        mysql -uroot -e "CREATE DATABASE $TEMPDB;"
        sed -i '/INSERT INTO `cel`/d' $MYSQLFILE
        sed -i '/INSERT INTO `endpoint_basefiles`/d' $MYSQLFILE
        sed -i '/INSERT INTO `soundlang_prompts`/d' $MYSQLFILE
        mysql -uroot $TEMPDB < $MYSQLFILE
}

function restore_sqlfromtemp {
    (
    if [ "NOSQLFILE" == "1" ]
    then
        return 1
    fi

    MYSQLFILE=$DATADIR/backup/mysqldb_asterisk/asterisk.sql
    TABLES=$(grep "^LOCK TABLES" $MYSQLFILE  | grep -v 'TABLES `notifications' | grep -v 'TABLES `modules' | grep -v 'TABLES `module_xml' | grep -v 'TABLES `issabelpbx_settings' | grep -v 'TABLES `admin' | cut -d' ' -f 3 | sed 's/`//g' | xargs)

    IFS=' ' read -r -a TABLE_ARRAY <<< "$TABLES"
    for TABLE in "${TABLE_ARRAY[@]}"; do
        TABLE_COUNT=$(mysql -NB -uroot -e "SELECT COUNT(TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA LIKE 'asterisk' AND TABLE_TYPE LIKE 'BASE TABLE' AND TABLE_NAME = '$TABLE'")
        if [ "$TABLE_COUNT" = "1" ]; then
            echo "Importing $TABLE"
            COMMON_FIELDS=$(mysql -NB -uroot -e "SELECT COLUMN_NAME,count(*) AS common FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA IN ('asterisk','$TEMPDB') AND TABLE_NAME='$TABLE' group by 1 having common=2" | cut -f 1 | xargs | sed 's/ /\`,\`/'g)
            mysql -uroot $TEMPDB -e "TRUNCATE TABLE asterisk.$TABLE;"
            mysql -uroot $TEMPDB -e "INSERT INTO asterisk.$TABLE (\`$COMMON_FIELDS\`) SELECT \`$COMMON_FIELDS\` FROM $TABLE;"
        else
            echo "Skip importing table $TABLE as it does not exist on destination" 
        fi
    done
    ) &> $DATADIR/import.log 
}

parse_args
print "--PLEASE WAIT UNTIL FINISHED--"
echo 
print "Opening backup file..."
if open_backup_file
then 
    print 'OK'
else
    print 'SKIP'
    echo
fi
echo
check_versions
print "Backing up actual configuaration to"
echo -e " $DATADIR... \c"
keep_files
cp -p /var/www/html/index.php $DATADIR
echo OK
print "Creating temp DB"
echo -e " $TEMPDB \c"
print "(this may take a long time)..."
restore_asterisktempsql
print "OK"
echo

print "Restoring Asterisk DB..."
if restore_sqlfromtemp
then
    print 'OK'
    echo
else 
    print 'SKIP'
    echo
fi

print "Restoring Asterisk files..."
if restore_asteriskfiles
then
    print 'OK'
    echo
else 
    print 'SKIP'
    echo
fi

print "Restoring Web DBs..."
if restore_sqlite_dbs
then
    print 'OK'
    echo
else
    print 'SKIP'
    echo
fi

#insertar nuevos módulos desde menu.db
update_acl

print "Restoring Asterisk sound files..."
if restore_sounds
then
    print 'OK'
    echo
else
    print 'SKIP'
    echo
fi

print "Restoring AstDB..."
if restore_astdb
then
    print 'OK'
    echo
else
    print 'SKIP'
    echo
fi

print "Restoring music on hold..."
if restore_moh
then
    print 'OK'
    echo
else
    print 'SKIP'
    echo
fi

print "Restoring Endpoint configs..."
if restore_endpoint
then
    print 'OK'
    echo
else
    print 'SKIP'
    echo
fi

print "Restoring Faxes..."
if restore_faxes
then
    print 'OK'
    echo
else
    print 'SKIP'
    echo
fi
print "Restoring Emails..."
if restore_mail
then
    echo OK
else
    print 'SKIP'
    echo
fi
if [ "$RESTORE_DAHDI" == "1" ]
then
    restore_dahdi
fi
print "Restoring Monitor files..."
if restore_monitor
then
    echo OK
else
    print 'SKIP'
    echo
fi
print "Restoring Voicemail files..."
if restore_voicemail
then
    echo OK
else
    print 'SKIP'
    echo
fi
#update tlania.conf
AMIPWD=$(echo "select value from tlaniapbx_settings where keyword = 'AMPMGRPASS' limit 1" | mysql -s -N -uroot asterisk)
# AMIPWD proviene de la base de datos restaurada: nunca dejar que llegue a sed ni a una shell
if [ -n "$AMIPWD" ] && [[ $AMIPWD != *$'\n'* ]]; then
    TLANIA_CONF_TMP=$(mktemp /etc/.tlania.conf.XXXXXX) \
    && AMIPWD=$AMIPWD awk '/^amiadminpwd=/ { print "amiadminpwd=" ENVIRON["AMIPWD"]; next } { print }' \
        /etc/tlania.conf > "$TLANIA_CONF_TMP" \
    && cat "$TLANIA_CONF_TMP" > /etc/tlania.conf
    rm -f -- "$TLANIA_CONF_TMP"
fi
#restore_mysqldb
/usr/sbin/asterisk -rx "core restart now" 2>&1 > /dev/null
#trato de acomodar modulos de tlaniaPBX
/usr/sbin/amportal a ma delete fw_fop &> /dev/null
/usr/sbin/amportal a ma delete sipstation &> /dev/null
/usr/sbin/amportal a ma delete irc &> /dev/null
#/usr/sbin/amportal a ma upgradeall &> /dev/null

for count in {1..5}
do
    for i in $(/usr/sbin/amportal a ma list | grep -E 'Broken|Disabled' | cut -d" " -f1)
    do
        echo "Updating TlaniaPBX module: $i"
        /usr/sbin/amportal a ma download $i &> /dev/null
        /usr/sbin/amportal a ma install $i &> /dev/null
        /usr/sbin/amportal a ma enable $i &> /dev/null
        cp -p $DATADIR/index.php /var/www/html/
        echo Done
    done
done
/usr/sbin/amportal a ma install customcontexts &> /dev/null
/usr/sbin/amportal a ma enable customcontexts &> /dev/null
as_asterisk /var/lib/asterisk/bin/retrieve_conf &> /dev/null
/usr/sbin/asterisk -rx "core reload" > /dev/null 2>&1
cp -p $DATADIR/index.php /var/www/html/
rm -rf -- "$DATADIR/backup"
mysql -uroot -e "DROP DATABASE $TEMPDB"
/usr/sbin/amportal a r
