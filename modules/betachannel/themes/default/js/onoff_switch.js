/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
/*
 * onoff_switch.js - interruptor de encendido/apagado mínimo para las casillas de los módulos de Tlania.
 *
 * Reemplaza a jquery.ibutton 2.0 (+ jquery.metadata), que dependía de la detección del
 * navegador y de otras API eliminadas en jQuery 3. La casilla real permanece en la página
 * (transparente, encima del interruptor dibujado), por lo que los clics, el teclado, el envío
 * de formularios y $(input).prop('checked', ...) siguen funcionando; el aspecto proviene
 * de onoff_switch.css mediante los selectores :checked / :disabled.
 *
 * Uso (las mismas opciones que los módulos pasaban a iButton):
 *   $(input).onOffSwitch({labelOn: 'On', labelOff: 'Off',
 *                         change: function ($input) { ... }});
 * change($input) se ejecuta en cada evento 'change' de la casilla, incluido
 * el que los módulos disparan con .trigger('change') justo después de la configuración.
 */
(function ($) {
    'use strict';

    $.fn.onOffSwitch = function (options) {
        var opts = $.extend({ labelOn: 'ON', labelOff: 'OFF', change: null }, options);

        return this.each(function () {
            var $input = $(this);
            if ($input.data('onOffSwitch')) return;
            $input.data('onOffSwitch', true);

            var $track = $('<span class="onoff-switch-track" aria-hidden="true"></span>')
                .append($('<span class="onoff-switch-on"></span>').text(opts.labelOn))
                .append($('<span class="onoff-switch-off"></span>').text(opts.labelOff))
                .append('<span class="onoff-switch-knob"></span>');
            $input.addClass('onoff-switch-input')
                .wrap('<span class="onoff-switch"></span>')
                .after($track);

            if (typeof opts.change === 'function') {
                $input.on('change.onOffSwitch', function () {
                    opts.change.call(this, $input, opts);
                });
            }
        });
    };
})(jQuery);
