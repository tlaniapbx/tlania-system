/*
 * onoff_switch.js - minimal on/off switch for Issabel module checkboxes.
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
