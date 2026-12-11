#!/bin/bash
# SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Detector de Hardware: el tema de Tlania es oscuro y su texto es claro, por lo que las plantillas del
# módulo no deben pintar paneles con un fondo claro fijo (blanco, #EFEFEF): el texto
# se vuelve ilegible (la leyenda y el panel del tramo se veían vacíos). Deben usar un fondo
# translúcido que funcione en el tema claro y en el oscuro, y un tamaño de letra con unidad.
#   bash tests/hardware_detector_theme_test.sh
cd "$(dirname "$0")/.." || exit 2
dir=modules/hardware_detector/themes/default
pass=0; fail=0
ok()  { pass=$((pass+1)); echo "ok   - $1"; }
bad() { fail=$((fail+1)); echo "FAIL - $1"; }
n=$(grep -ciE 'background-color:[[:space:]]*(white|#efefef|#fff|#ffffff)' "$dir"/*.tpl | awk -F: '{s+=$NF} END{print s+0}')
[ "$n" = 0 ] && ok "no template sets a hard-coded light background" || bad "$n hard-coded light backgrounds in the templates"
n=$(grep -cE 'font-size:[[:space:]]*[0-9]+[[:space:]]*;' "$dir"/*.tpl | awk -F: '{s+=$NF} END{print s+0}')
[ "$n" = 0 ] && ok "no template uses a font size without a unit" || bad "$n font sizes without a unit"
grep -q 'rgba(127' "$dir/listPorts.tpl" && ok "the panels use a translucent background" || bad "the panels do not use a translucent background"
# SIS-002: la leyenda de estado de puertos no tiene alto ni ancho fijos (salía cortada)
n=$(grep -cE '<td class="filterForm"[^>]*width="[0-9]+px"' "$dir/listPorts.tpl")
[ "$n" = 0 ] && ok "SIS-002: the port legend cells have no fixed pixel width" || bad "SIS-002: $n port legend cells with a fixed pixel width"
css=$(awk '/^\.fielform[[:space:]]*\{/,/\}/' "$dir/css/style.css")
echo "$css" | grep -qE '^[[:space:]]*height:[[:space:]]*[0-9]+px' && bad "SIS-002: the port legend has a fixed height" || ok "SIS-002: the port legend has no fixed height"
echo "$css" | grep -qE '^[[:space:]]*width:[[:space:]]*[0-9]+px' && bad "SIS-002: the port legend has a fixed width" || ok "SIS-002: the port legend has no fixed width"
# SIS-002: el tema hace la leyenda de bloque (ancho 100 % más relleno y borde) y la celda la alinea a la
# derecha, así que el título se salía por la derecha y quedaba cortado
leg=$(awk '/^\.fielform legend[[:space:]]*\{/,/\}/' "$dir/css/style.css")
echo "$leg" | grep -qE '^[[:space:]]*width:[[:space:]]*auto' && echo "$leg" | grep -qE '^[[:space:]]*max-width:[[:space:]]*100%' \
    && echo "$leg" | grep -qE '^[[:space:]]*box-sizing:[[:space:]]*border-box' \
    && ok "SIS-002: the port legend title is no wider than its box" || bad "SIS-002: the port legend title can be wider than its box"
echo "$css" | grep -qE '^[[:space:]]*text-align:[[:space:]]*left' && echo "$css" | grep -qE '^[[:space:]]*max-width:[[:space:]]*100%' \
    && ok "SIS-002: the port legend starts on the left and stays inside its cell" || bad "SIS-002: the port legend is right-aligned or can leave its cell"
echo "hardware_detector_theme_test: $pass passed, $fail failed"
[ "$fail" = 0 ]
