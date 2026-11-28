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
 * onoff_switch.js - minimal on/off switch for Tlania module checkboxes.
 *
 * Replaces jquery.ibutton 2.0 (+ jquery.metadata), which relied on browser
 * sniffing and other APIs removed in jQuery 3. The real checkbox stays in the page
 * (transparent, on top of the drawn switch), so clicks, keyboard, form
 * submission and $(input).prop('checked', ...) keep working; the look comes
 * from onoff_switch.css through the :checked / :disabled selectors.
 *
 * Usage (same options the modules passed to iButton):
 *   $(input).onOffSwitch({labelOn: 'On', labelOff: 'Off',
 *                         change: function ($input) { ... }});
 * change($input) runs on every 'change' event of the checkbox, including
 * the one modules fire with .trigger('change') right after setup.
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
