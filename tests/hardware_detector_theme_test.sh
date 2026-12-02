#!/bin/bash
# SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
#
# Detector de Hardware: the Tlania theme is dark and its text is light, so the templates of the
# module must not paint panels with a hard-coded light background (white, #EFEFEF): the text
# becomes unreadable (the legend and the span panel looked empty). They use a translucent
# background that works on the light and the dark theme, and a font size with a unit.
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
echo "hardware_detector_theme_test: $pass passed, $fail failed"
[ "$fail" = 0 ]
