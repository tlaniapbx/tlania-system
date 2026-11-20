#!/bin/bash
# hardware_detector se ejecuta como root y escribe archivos en /etc/asterisk, un directorio
# propiedad del usuario asterisk: asterisk podría reemplazar chan_dahdi.conf (u otro
# archivo) por un enlace simbólico a cualquier archivo del sistema, y root escribiría, anexaría o
# haría chown de ese archivo. Ahora toda escritura va a un archivo temporal nuevo renombrado sobre
# el destino (un rename reemplaza un enlace simbólico, nunca lo sigue) y las lecturas
# rechazan los enlaces simbólicos.
# Ejecutar: bash tests/hardware_detector_symlink_test.sh
HD=$(cd "$(dirname "$0")/.." && pwd)/setup/usr/share/issabel/privileged/hardware_detector
fails=0
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then echo "PASS: $d"; else echo "FAIL: $d"; fails=$((fails + 1)); fi; }

T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
fn() { sed -n "/^$1() {\$/,/^}\$/p" "$HD"; }
check "helpers hd_read / hd_write exist" sh -c "[ -n \"\$(sed -n '/^hd_read() {\$/p;/^hd_write() {\$/p' '$HD')\" ]"
eval "$(fn hd_read)"; eval "$(fn hd_write)"
HD_OWNER=$(id -un):$(id -gn)

mkdir "$T/etc"; echo "secret" > "$T/victim"; chmod 600 "$T/victim"
ln -s "$T/victim" "$T/etc/chan_dahdi.conf"
check "read refuses a symlink" sh -c "! ( $(declare -f hd_read); hd_read '$T/etc/chan_dahdi.conf' )"
printf 'new content\n' | hd_write "$T/etc/chan_dahdi.conf"
check "write replaces the symlink itself" test ! -L "$T/etc/chan_dahdi.conf"
check "write never touches the symlink target" grep -qx secret "$T/victim"
check "written file has the new content" grep -qx 'new content' "$T/etc/chan_dahdi.conf"
check "written file mode 0664" test "$(stat -c %a "$T/etc/chan_dahdi.conf")" = 664
ln -s "$T/missing" "$T/etc/chan_dahdi_additional.conf"
hd_write "$T/etc/chan_dahdi_additional.conf" < /dev/null
check "dangling symlink: no file created at its target" test ! -e "$T/missing"
check "dangling symlink replaced by an empty file" sh -c "[ -f '$T/etc/chan_dahdi_additional.conf' ] && [ ! -L '$T/etc/chan_dahdi_additional.conf' ] && [ ! -s '$T/etc/chan_dahdi_additional.conf' ]"
check "no temporary file left" sh -c "! ls -A '$T/etc' | grep -q '^\.hwdetect'"

# no queda ninguna escritura, anexado, touch ni chown directo de un archivo en /etc/asterisk
check "no direct redirection into /etc/asterisk" sh -c "! grep -nE '>>? */etc/asterisk' '$HD'"
check "no touch/chown/cp of /etc/asterisk files" sh -c "! grep -nE '^[^#]*(touch|chown|cp)[^#]* /etc/asterisk/' '$HD'"
check "generated files removed again right before dahdi_genconf writes them" \
    sh -c "grep -B3 '^run dahdi_genconf\$' '$HD' | grep -q 'rm -f /etc/asterisk/dahdi-channels.conf'"
check "bash -n" bash -n "$HD"

echo
[ $fails -eq 0 ] && echo "all checks passed" || { echo "$fails check(s) failed"; exit 1; }
