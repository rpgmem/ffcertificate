/**
 * The screen that asks for the details missing from a profile (#2962).
 *
 * Wires the shared input masks (ffc-field-behaviours.js) onto the fields the
 * screen draws, so a CPF, an RF or a number is typed in the same shape and
 * length as on every other screen (#3384).
 *
 * @package FreeFormCertificate
 */
(function ($) {
    'use strict';

    function init() {
        var $form = $('.ffc-profile-completion-form');
        if (!$form.length || !window.FFC || !window.FFC.Fields) {
            return;
        }
        window.FFC.Fields.initMasks($form);
    }

    $(init);

    window.FFC = window.FFC || {};
    window.FFC.ProfileCompletion = { init: init };
})(jQuery);
