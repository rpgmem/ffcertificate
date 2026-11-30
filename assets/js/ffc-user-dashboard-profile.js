/**
 * FFC User Dashboard — Profile panel
 *
 * Profile read view, edit form, save, password change, LGPD export/delete,
 * notification preferences. Joinable groups are rendered into the profile
 * panel by `ffc-user-dashboard-audience-join.js`.
 *
 * @since 6.5.2
 */

(function ($) {
    'use strict';

    var helpers = FFC.Dashboard.helpers;
    var esc = helpers.esc;
    // Attribute-safe escape (encodes the double quote esc() leaves through) for
    // values interpolated into value="…"/style="…" attributes — #837 S12.
    var escAttr = helpers.escAttr;
    var setStatus = helpers.setStatus;

    // Profile shows three multi-value fields (names, emails, CPFs) that all
    // share the same single/list/fallback pattern with different list classes.
    function renderListField(label, listClass, items, fallback, revealField) {
        var html = '<div class="ffc-profile-field"><label>' + label + '</label>';
        if (items && items.length > 1) {
            html += '<ul class="' + listClass + '">';
            items.forEach(function (item) { html += '<li>' + esc(item) + '</li>'; });
            html += '</ul>';
        } else if (items && items.length === 1) {
            html += '<div class="ffc-field-value">' + esc(items[0]) + '</div>';
        } else {
            html += '<div class="ffc-field-value">' + esc(fallback || '-') + '</div>';
        }
        html += revealButton(revealField);
        html += '</div>';
        return html;
    }

    /**
     * The email addresses, phone, birth date and CPF/RF arrive masked, and
     * each is revealed on request through /user/profile/reveal: by the owner
     * without an audit row (#1897), in "view as user" audited (#1863, #1888).
     */
    function isMasked(profile, field) {
        if (!profile || !profile.pii_masked || (profile.revealed && profile.revealed[field])) {
            return false;
        }
        // An empty value has nothing to hide: drawing it masked only locked
        // the field against the person who wants to fill it in.
        var shown = { phone: profile.phone, birth_date: profile.birth_date_display };
        return !Object.prototype.hasOwnProperty.call(shown, field) || !!shown[field];
    }

    /**
     * The foot under a masked field of the edit form: a Reveal button and why
     * the field is locked (#2246). The read view had the button and the form
     * only the hint, so the owner could not unlock their own phone or birth
     * date from the screen that asks for it.
     */
    function editRevealFoot(profile, field) {
        var s = ffcDashboard.strings;
        var button = profile.can_reveal ? window.FFC.buttonHtml({
            label: s.reveal || 'Reveal',
            category: 'neutral',
            icon: 'eye',
            className: 'ffc-profile-edit-reveal-btn',
            attrs: { 'data-field': field }
        }) : '';
        return '<div class="ffc-field-foot">' + button +
            '<span class="ffc-field-hint">' + esc(s.revealToEdit || 'Reveal the value to edit it.') + '</span></div>';
    }

    function revealButton(field) {
        var profile = FFC.Dashboard.panels.profile.state;
        if (!field || !isMasked(profile, field) || !profile.can_reveal) {
            return '';
        }
        return ' ' + window.FFC.buttonHtml({
            label: ffcDashboard.strings.reveal || 'Reveal',
            category: 'neutral',
            icon: 'eye',
            className: 'ffc-profile-reveal-btn',
            attrs: { 'data-field': field }
        });
    }

    function revealField(field, $btn, onRevealed) {
        var panel = FFC.Dashboard.panels.profile;
        var url = ffcDashboard.restUrl + 'user/profile/reveal';
        if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;

        $btn.prop('disabled', true);
        return FFC.rest(url, { method: 'POST', data: { field: field }, nonce: ffcDashboard.nonce })
            .then(function (response) {
                var state = panel.state || {};
                state.revealed = state.revealed || {};
                state.revealed[field] = true;
                if (field === 'email') {
                    state.email = response.value;
                    state.emails = response.values || [];
                } else if (field === 'phone') {
                    state.phone = response.value;
                } else if (field === 'birth_date') {
                    state.birth_date = response.value;
                    state.birth_date_display = response.display;
                } else if (field.indexOf('cf_') === 0) {
                    // An audience custom field (#2850): the read view shows
                    // how it reads; the edit form takes its control.
                    var id = parseInt(field.slice(3), 10);
                    (state.audience_fields || []).forEach(function (section) {
                        section.fields.forEach(function (f) {
                            if (f.id === id) {
                                f.display = response.display;
                                f.masked = false;
                            }
                        });
                    });
                } else if (field === 'cpf_rf') {
                    // Formatted in clear (#1888); the masked keys hold the
                    // revealed list, so the render needs no second path.
                    state.cpfs_masked = response.values || [];
                    state.cpf_masked = response.value;
                }
                if (onRevealed) {
                    onRevealed();
                } else {
                    panel.render(state);
                }
            })
            .catch(function () {
                $btn.prop('disabled', false);
                helpers.flash('danger', ffcDashboard.strings.revealError || 'Unable to reveal this value.');
            });
    }

    /**
     * The custom fields of the user's audiences (#2850), one section per
     * audience, in the read view. A sensitive value arrives masked, with the
     * same Reveal as the phone.
     */
    function renderAudienceFields(profile) {
        var sections = profile.audience_fields || [];
        var html = '';
        sections.forEach(function (section) {
            html += '<div class="ffc-profile-section ffc-profile-cf-view">';
            html += '<h3><span class="ffc-color-dot" style="--ffc-color: ' + escAttr(section.color) + ';" aria-hidden="true"></span> ' + esc(section.name) + '</h3>';
            html += '<div class="ffc-profile-info">';
            section.fields.forEach(function (f) {
                html += '<div class="ffc-profile-field"><label>' + esc(f.label) + '</label>';
                html += '<div class="ffc-field-value">' + esc(f.display || '-') + '</div>';
                if (f.masked && profile.can_reveal) {
                    html += ' ' + window.FFC.buttonHtml({
                        label: ffcDashboard.strings.reveal || 'Reveal',
                        category: 'neutral',
                        icon: 'eye',
                        className: 'ffc-profile-reveal-btn',
                        attrs: { 'data-field': 'cf_' + f.id }
                    });
                }
                html += '</div>';
            });
            html += '</div></div>';
        });
        return html;
    }

    /**
     * Wire the masks, dependent selects and CEP lookup of the audience
     * fields, as the reregistration form does for the same markup.
     */
    function initAudienceFields($scope) {
        if (!window.FFC || !window.FFC.Fields || !$scope.length) {
            return;
        }
        var strings = (window.ffcReregistration && window.ffcReregistration.strings) || {};
        window.FFC.Fields.initMasks($scope);
        window.FFC.Fields.initCepLookup($scope);
        window.FFC.Fields.initDependentSelects($scope, strings);
    }

    /**
     * The audience fields' values by field id; a field still masked or
     * read-only is left out, so the server keeps what it has.
     */
    function collectAudienceFields() {
        var values = {};
        $('.ffc-profile-cf-form .ffc-rereg-field[data-field-id]').each(function () {
            var $field = $(this);
            if ($field.hasClass('ffc-profile-cf-masked') || $field.hasClass('ffc-profile-cf-readonly')) {
                return;
            }
            var id = $field.data('field-id');
            var $control = $('#ffc_rereg_field_' + id);
            if (!$control.length) {
                return;
            }
            values[id] = $control.is(':checkbox') ? ($control.is(':checked') ? '1' : '0') : $control.val();
        });
        return values;
    }

    // defaultOn: a key that means RECEIVE when absent (date messages are sent
    // unless the person opted out), unlike the opt-in toggles above it.
    function buildToggle(key, label, prefs, defaultOn) {
        var has = Object.prototype.hasOwnProperty.call(prefs, key);
        var on = defaultOn ? (!has || prefs[key] !== false) : !!prefs[key];
        var checked = on ? ' checked' : '';
        // The plugin's one toggle (#1748): the checkbox stays focusable, and
        // the knob carries the on/off mark like every other toggle (#1873).
        return '<label class="ffc-control-toggle ffc-control-toggle-mark">' +
            '<input type="checkbox" class="ffc-notif-toggle" data-key="' + key + '"' + checked + ' />' +
            '<span class="ffc-control-toggle-track" aria-hidden="true"></span>' +
            '<span class="ffc-control-toggle-label">' + label + '</span></label>';
    }

    function showEditForm() {
        var $container = $('#ffc-tabpanel-profile');
        var profile = FFC.Dashboard.panels.profile.state;
        if (!profile) return;
        var s = ffcDashboard.strings;

        var html = '<div class="ffc-profile-edit-form">';
        html += '<h3>' + (s.editProfile || 'Edit Profile') + '</h3>';

        html += '<div class="ffc-profile-field"><label for="ffc-edit-display-name">' + s.name + '</label>';
        html += '<input type="text" id="ffc-edit-display-name" value="' + escAttr(profile.display_name) + '" maxlength="250" /></div>';

        html += '<div class="ffc-profile-field"><label for="ffc-edit-phone">' + (s.phone || 'Phone:') + '</label>';
        // (DD) 98765-4321: area code plus up to nine digits, masked by the
        // same formatter the reregistration form uses.
        if (isMasked(profile, 'phone')) {
            // Masked until revealed (#1863, #1897): shown, never posted.
            html += '<input type="text" id="ffc-edit-phone" value="' + escAttr(profile.phone) + '" disabled />';
            html += editRevealFoot(profile, 'phone') + '</div>';
        } else {
            html += '<input type="tel" id="ffc-edit-phone" value="' + escAttr(maskedPhone(profile.phone)) + '" maxlength="15" data-mask="phone" inputmode="numeric" /></div>';
        }

        html += '<div class="ffc-profile-field"><label for="ffc-edit-department">' + (s.department || 'Department:') + '</label>';
        html += '<input type="text" id="ffc-edit-department" value="' + escAttr(profile.department) + '" maxlength="250" /></div>';

        html += '<div class="ffc-profile-field"><label for="ffc-edit-organization">' + (s.organization || 'Organization:') + '</label>';
        html += '<input type="text" id="ffc-edit-organization" value="' + escAttr(profile.organization) + '" maxlength="250" /></div>';

        html += '<div class="ffc-profile-field"><label for="ffc-edit-birth-date">' + (s.birthDate || 'Birth date:') + '</label>';
        if (isMasked(profile, 'birth_date')) {
            html += '<input type="text" id="ffc-edit-birth-date" value="' + escAttr(profile.birth_date_display) + '" disabled />';
            html += editRevealFoot(profile, 'birth_date') + '</div>';
        } else {
            html += '<input type="date" id="ffc-edit-birth-date" value="' + escAttr(profile.birth_date) + '" /></div>';
        }

        html += '<div class="ffc-profile-field"><label for="ffc-edit-notes">' + (s.notesLabel || 'Notes:') + '</label>';
        html += '<textarea id="ffc-edit-notes" rows="3" maxlength="1000" placeholder="' + (s.notesPlaceholder || 'Personal notes...') + '">' + esc(profile.notes) + '</textarea></div>';

        if (profile.audience_form) {
            html += '<div class="ffc-profile-cf-form">' + profile.audience_form + '</div>';
        }

        html += '<div class="ffc-profile-edit-actions">';
        html += window.FFC.buttonHtml({ label: s.save || 'Save', category: 'primary', icon: 'save', className: 'ffc-profile-save-btn' }) + ' ';
        html += window.FFC.buttonHtml({ label: s.cancel || 'Cancel', category: 'neutral', icon: 'cross', className: 'ffc-profile-cancel-btn' });
        html += '<span class="ffc-profile-save-status ffc-status" role="status" aria-live="polite" hidden></span>';
        html += '</div></div>';

        $container.html(html);

        if (window.FFC && window.FFC.Fields) {
            window.FFC.Fields.initMasks($container.find('.ffc-profile-edit-form'));
        }
        initAudienceFields($container.find('.ffc-profile-cf-form'));
    }

    /**
     * A stored phone shown in the mask's shape, when it fits the mask. A
     * value with more than eleven digits (an international number saved
     * before the mask existed) is shown as stored rather than truncated.
     */
    function maskedPhone(value) {
        var v = value ? String(value) : '';
        if (!v || !window.FFC || !window.FFC.Fields || v.replace(/\D/g, '').length > 11) {
            return v;
        }
        return window.FFC.Fields.masks.phone(v);
    }

    function saveProfile() {
        var data = {
            display_name: $('#ffc-edit-display-name').val(),
            department: $('#ffc-edit-department').val(),
            organization: $('#ffc-edit-organization').val(),
            notes: $('#ffc-edit-notes').val()
        };
        // A field still masked (#1863, #1897) is left out, so its
        // mask can never overwrite the stored value.
        if (!$('#ffc-edit-phone').prop('disabled')) {
            data.phone = $('#ffc-edit-phone').val();
        }
        if (!$('#ffc-edit-birth-date').prop('disabled')) {
            data.birth_date = $('#ffc-edit-birth-date').val();
        }
        var custom = collectAudienceFields();
        if (Object.keys(custom).length) {
            data.custom_fields = custom;
        }
        FFC.clearFieldMessage($('.ffc-profile-cf-form [id^="ffc_rereg_field_"]'));

        var $saveBtn = $('.ffc-profile-save-btn');
        var $status = $('.ffc-profile-save-status');
        $saveBtn.prop('disabled', true);
        setStatus($status, ffcDashboard.strings.saving || 'Saving...', 'busy').show();

        var url = ffcDashboard.restUrl + 'user/profile';
        if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;

        FFC.rest(url, { method: 'PUT', data: data, nonce: ffcDashboard.nonce })
            .then(function (response) {
                FFC.Dashboard.panels.profile.state = null;
                FFC.Dashboard.panels.profile.render(response);
            })
            .catch(function (err) {
                var msg = (ffcDashboard.strings.saveError || 'Error saving profile');
                var body = err.xhr && err.xhr.responseJSON;
                if (body && body.message) msg = body.message;
                // Each invalid audience field says why under itself (#2850).
                var fields = body && body.data && body.data.fields;
                if (fields) {
                    var $first = null;
                    Object.keys(fields).forEach(function (id) {
                        var $control = $('#ffc_rereg_field_' + id);
                        if ($control.length) {
                            FFC.fieldMessage($control, 'error', fields[id]);
                            $first = $first || $control;
                        }
                    });
                    if ($first) $first.trigger('focus');
                }
                setStatus($status, msg, 'error');
                $saveBtn.prop('disabled', false);
            });
    }

    function changePassword() {
        var s = ffcDashboard.strings;
        var current = $('#ffc-current-password').val();
        var newPwd = $('#ffc-new-password').val();
        var confirmPwd = $('#ffc-confirm-password').val();
        var $status = $('.ffc-password-status');

        // Each rule is said under the field it is about, in the
        // field-message standard (#1844); the status line keeps the
        // server's answer.
        var $current = $('#ffc-current-password');
        var $new = $('#ffc-new-password');
        var $confirm = $('#ffc-confirm-password');
        var checks = [
            [$current, current ? '' : FFC.requiredMessage()],
            [$new, !newPwd ? FFC.requiredMessage() : (newPwd.length < 8 ? (s.passwordTooShort || 'Min 8 characters') : '')],
            [$confirm, !confirmPwd ? FFC.requiredMessage() : (newPwd && newPwd !== confirmPwd ? (s.passwordMismatch || 'Passwords do not match') : '')]
        ];
        var $first = null;
        checks.forEach(function (check) {
            if (check[1]) {
                FFC.fieldMessage(check[0], 'error', check[1]);
                $first = $first || check[0];
            } else {
                FFC.clearFieldMessage(check[0]);
            }
        });
        if ($first) {
            setStatus($status, '', '');
            $first.trigger('focus');
            return;
        }

        var $btn = $('.ffc-password-save-btn');
        $btn.prop('disabled', true);
        setStatus($status, s.saving || 'Saving...', 'busy');

        var url = ffcDashboard.restUrl + 'user/change-password';
        if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;

        FFC.rest(url, {
            method: 'POST',
            data: { current_password: current, new_password: newPwd },
            nonce: ffcDashboard.nonce
        })
            .then(function (response) {
                setStatus($status, response.message || s.passwordChanged || 'Password changed!', 'success');
                FFC.clearFieldMessage($('#ffc-current-password, #ffc-new-password, #ffc-confirm-password').val(''));
                $btn.prop('disabled', false);
            })
            .catch(function (err) {
                var msg = s.passwordError || 'Error';
                if (err.xhr && err.xhr.responseJSON && err.xhr.responseJSON.message) msg = err.xhr.responseJSON.message;
                setStatus($status, msg, 'error');
                $btn.prop('disabled', false);
            });
    }

    function privacyRequest(type) {
        var $status = $('.ffc-lgpd-status');
        setStatus($status, ffcDashboard.strings.loading || 'Loading...', 'busy').show();

        var url = ffcDashboard.restUrl + 'user/privacy-request';
        if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;

        FFC.rest(url, { method: 'POST', data: { type: type }, nonce: ffcDashboard.nonce })
            .then(function (response) {
                setStatus($status, response.message || ffcDashboard.strings.privacyRequestSent || 'Request sent!', 'success');
            })
            .catch(function (err) {
                var msg = ffcDashboard.strings.privacyRequestError || 'Error';
                if (err.xhr && err.xhr.responseJSON && err.xhr.responseJSON.message) msg = err.xhr.responseJSON.message;
                setStatus($status, msg, 'error');
            });
    }

    function saveNotificationPreferences() {
        var prefs = {};
        $('.ffc-notif-toggle').each(function () {
            prefs[$(this).data('key')] = $(this).is(':checked');
        });

        var $status = $('.ffc-notif-status');

        var url = ffcDashboard.restUrl + 'user/profile';
        if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;

        FFC.rest(url, { method: 'PUT', data: { preferences: prefs }, nonce: ffcDashboard.nonce })
            .then(function (response) {
                if (response.preferences && FFC.Dashboard.panels.profile.state) {
                    FFC.Dashboard.panels.profile.state.preferences = response.preferences;
                }
                setStatus($status, ffcDashboard.strings.notifSaved || 'Saved', 'success').show();
                setTimeout(function () { $status.fadeOut(); }, 2000);
            })
            .catch(function () {
                setStatus($status, ffcDashboard.strings.saveError || 'Error', 'error').show();
            });
    }

    FFC.Dashboard.panels.profile = {
        state: null,

        bindEvents: function () {
            $(document).on('click', '.ffc-profile-edit-btn', function (e) { e.preventDefault(); showEditForm(); });
            $(document).on('click', '.ffc-profile-reveal-btn', function (e) {
                e.preventDefault();
                revealField($(this).data('field'), $(this));
            });
            // Revealing from the edit form redraws the form, unlocked, and keeps
            // what was already typed in the other fields.
            $(document).on('click', '.ffc-profile-edit-reveal-btn', function (e) {
                e.preventDefault();
                var ids = ['#ffc-edit-display-name', '#ffc-edit-phone', '#ffc-edit-department', '#ffc-edit-organization', '#ffc-edit-birth-date', '#ffc-edit-notes'];
                var typed = {};
                ids.forEach(function (id) {
                    var $el = $(id);
                    if ($el.length && !$el.prop('disabled')) typed[id] = $el.val();
                });
                revealField($(this).data('field'), $(this), function () {
                    showEditForm();
                    Object.keys(typed).forEach(function (id) { $(id).val(typed[id]); });
                });
            });
            // An audience field revealed in the edit form takes its control
            // in place, keeping everything else typed (#2850).
            $(document).on('click', '.ffc-profile-cf-reveal-btn', function (e) {
                e.preventDefault();
                var $btn = $(this);
                var field = String($btn.data('field'));
                var $block = $btn.closest('.ffc-profile-cf-masked');
                var url = ffcDashboard.restUrl + 'user/profile/reveal';
                if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;
                $btn.prop('disabled', true);
                FFC.rest(url, { method: 'POST', data: { field: field }, nonce: ffcDashboard.nonce })
                    .then(function (response) {
                        var $fresh = $(response.html || '');
                        $block.replaceWith($fresh);
                        initAudienceFields($fresh);
                        $fresh.find('input, textarea, select').first().trigger('focus');
                    })
                    .catch(function () {
                        $btn.prop('disabled', false);
                        helpers.flash('danger', ffcDashboard.strings.revealError || 'Unable to reveal this value.');
                    });
            });
            $(document).on('click', '.ffc-profile-save-btn', function (e) { e.preventDefault(); saveProfile(); });
            $(document).on('click', '.ffc-profile-cancel-btn', function (e) {
                e.preventDefault();
                var profile = FFC.Dashboard.panels.profile.state;
                if (profile) FFC.Dashboard.panels.profile.render(profile);
            });

            $(document).on('click', '.ffc-password-save-btn', function (e) { e.preventDefault(); changePassword(); });
            $(document).on('click', '.ffc-password-toggle-btn', function (e) {
                e.preventDefault();
                $('#ffc-tabpanel-profile .ffc-password-form').slideToggle(200);
            });

            $(document).on('click', '.ffc-lgpd-export-btn', function (e) { e.preventDefault(); privacyRequest('export_personal_data'); });
            $(document).on('click', '.ffc-lgpd-delete-btn', function (e) {
                e.preventDefault();
                // The plugin's dialog, not confirm() (#2535).
                FFC.confirmDialog({
                    message: ffcDashboard.strings.confirmDeletion || 'Are you sure?',
                    category: 'danger',
                    icon: 'delete'
                }).then(function (agreed) {
                    if (agreed) privacyRequest('remove_personal_data');
                });
            });

            $(document).on('change', '.ffc-notif-toggle', function () { saveNotificationPreferences(); });
        },

        load: function () {
            var $container = $('#ffc-tabpanel-profile');
            if ($container.find('.ffc-profile-info').length > 0) return;

            $container.html('<div class="ffc-loading" role="status">' + ffcDashboard.strings.loading + '</div>');

            var url = ffcDashboard.restUrl + 'user/profile';
            if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;

            var self = this;
            FFC.rest(url, { nonce: ffcDashboard.nonce })
                .then(function (response) { self.render(response); })
                .catch(function () {
                    $container.empty().append(FFC.notice('danger', 'error', ffcDashboard.strings.error, '', { role: 'alert' }));
                });
        },

        render: function (profile) {
            var $container = $('#ffc-tabpanel-profile');
            this.state = profile;
            var s = ffcDashboard.strings;

            // Log Out lives in the tab bar, printed by the shortcode, so it
            // shows on every tab (#1840).
            var html = '<div class="ffc-profile-info">';

            html += renderListField(s.name, 'ffc-name-list', profile.names, profile.display_name);
            html += renderListField(s.linkedEmails, 'ffc-email-list', profile.emails, profile.email, 'email');
            // Reveal only when there is an identifier: the fallback is "Not found".
            var hasCpfRf = profile.cpfs_masked && profile.cpfs_masked.length > 0;
            html += renderListField(s.cpfRf, 'ffc-cpf-list', profile.cpfs_masked, profile.cpf_masked, hasCpfRf ? 'cpf_rf' : '');

            html += '<div class="ffc-profile-field"><label>' + (s.phone || 'Phone:') + '</label>';
            html += '<div class="ffc-field-value">' + esc(profile.phone || '-') + '</div>' + (profile.phone ? revealButton('phone') : '') + '</div>';

            html += '<div class="ffc-profile-field"><label>' + (s.department || 'Department:') + '</label>';
            html += '<div class="ffc-field-value">' + esc(profile.department || '-') + '</div></div>';

            html += '<div class="ffc-profile-field"><label>' + (s.organization || 'Organization:') + '</label>';
            html += '<div class="ffc-field-value">' + esc(profile.organization || '-') + '</div></div>';

            html += '<div class="ffc-profile-field"><label>' + (s.birthDate || 'Birth date:') + '</label>';
            html += '<div class="ffc-field-value">' + esc(profile.birth_date_display || '-') + '</div>' + (profile.birth_date_display ? revealButton('birth_date') : '') + '</div>';

            if (profile.notes) {
                html += '<div class="ffc-profile-field"><label>' + (s.notesLabel || 'Notes:') + '</label>';
                html += '<div class="ffc-field-value">' + esc(profile.notes) + '</div></div>';
            }

            if (profile.audience_groups && profile.audience_groups.length > 0) {
                html += '<div class="ffc-profile-field">';
                html += '<label>' + (s.audienceGroups || 'Groups') + '</label>';
                html += '<div class="ffc-field-value ffc-profile-groups">';
                profile.audience_groups.forEach(function (group) {
                    html += helpers.rowColorTag('ffc-profile-group-tag', group);
                });
                html += '</div></div>';
            }

            html += '<div class="ffc-profile-field"><label>' + s.memberSince + '</label>';
            html += '<div class="ffc-field-value">' + esc(profile.member_since || '-') + '</div></div>';

            html += '</div>';

            html += renderAudienceFields(profile);

            html += '<div class="ffc-profile-actions">';
            html += window.FFC.buttonHtml({ label: s.editProfile || 'Edit Profile', category: 'neutral', icon: 'edit', className: 'ffc-profile-edit-btn' });
            // No password change while viewing as another account (#2246).
            var canChangePassword = !ffcDashboard.viewAsUserId;
            if (canChangePassword) {
                html += window.FFC.buttonHtml({ label: s.changePassword || 'Change Password', category: 'neutral', icon: 'key', className: 'ffc-password-toggle-btn' });
            }
            if (profile.audience_groups && profile.audience_groups.length > 0) {
                html += window.FFC.buttonHtml({ label: s.leaveAllGroups || 'Leave all groups', category: 'danger', icon: 'logout', className: 'ffc-leave-all-groups-btn' });
            }
            html += '</div>';

            if (canChangePassword) {
            html += '<div class="ffc-password-form" style="display: none;">';
            var req = ' <span class="ffc-required" aria-hidden="true">*</span>';
            html += '<div class="ffc-profile-field"><label for="ffc-current-password">' + (s.currentPassword || 'Current Password') + req + '</label>';
            html += '<input type="password" id="ffc-current-password" autocomplete="current-password" required />';
            if (ffcDashboard.lostPasswordUrl) {
                html += '<a class="ffc-password-forgot" href="' + esc(ffcDashboard.lostPasswordUrl) + '">' + esc(s.forgotPassword || 'Forgot your password?') + '</a>';
            }
            html += '</div>';
            html += '<div class="ffc-profile-field"><label for="ffc-new-password">' + (s.newPassword || 'New Password') + req + '</label>';
            html += '<input type="password" id="ffc-new-password" autocomplete="new-password" minlength="8" required /></div>';
            html += '<div class="ffc-profile-field"><label for="ffc-confirm-password">' + (s.confirmPassword || 'Confirm New Password') + req + '</label>';
            html += '<input type="password" id="ffc-confirm-password" autocomplete="new-password" required /></div>';
            html += window.FFC.buttonHtml({ label: s.save || 'Save', category: 'primary', icon: 'save', className: 'ffc-password-save-btn' });
            html += '<span class="ffc-password-status ffc-status" role="status" aria-live="polite" hidden></span>';
            html += '</div>';
            }

            // Audience self-join section — populated by ffc-user-dashboard-audience-join.js.
            html += '<div class="ffc-audience-join-section" id="ffc-audience-join-section"></div>';
            if (FFC.Dashboard.audienceJoin && typeof FFC.Dashboard.audienceJoin.load === 'function') {
                setTimeout(function () { FFC.Dashboard.audienceJoin.load(); }, 0);
            }

            // In the app the toggles live in Preferences (site-pwa#66).
            var prefs = profile.preferences || {};
            if (ffcDashboard.notificationPreferences !== false) {
                html += '<div class="ffc-profile-section">';
                html += '<h3>' + (s.notificationSection || 'Notification Preferences') + '</h3>';
                html += '<div class="ffc-notif-list">';
                // Only toggles the server reads (#1545). On until turned off,
                // which is what the send site does with a missing key. The two
                // date-message preferences live in the Messages tab (#2503).
                html += buildToggle('notify_appointment_reminder', s.notifAppointmentReminder || 'Appointment reminder', prefs, true);
                html += '</div>';
                html += '<span class="ffc-notif-status ffc-status" role="status" aria-live="polite" hidden></span>';
                html += '</div>';
            }

            // No privacy request while viewing as another account (#2690).
            if (!ffcDashboard.viewAsUserId) {
                html += '<div class="ffc-profile-section ffc-lgpd-section">';
                html += '<h3>' + (s.privacySection || 'Privacy & Data (LGPD)') + '</h3>';
                html += '<p class="ffc-lgpd-desc">' + (s.exportDataDesc || 'Request a copy of all your personal data stored in the system.') + '</p>';
                html += window.FFC.buttonHtml({ label: s.exportData || 'Export My Data', category: 'neutral', icon: 'download', className: 'ffc-lgpd-export-btn' });
                html += '<p class="ffc-lgpd-desc">' + (s.deletionDataDesc || 'Request deletion of your personal data. An administrator will review your request.') + '</p>';
                html += window.FFC.buttonHtml({ label: s.requestDeletion || 'Request Data Deletion', category: 'danger', icon: 'delete', className: 'ffc-lgpd-delete-btn' });
                html += '<span class="ffc-lgpd-status ffc-status" role="status" aria-live="polite" hidden></span>';
                html += '</div>';
            }

            $container.html(html);
        },

        // Force-reload (bypass the cache guard in load).
        reload: function () {
            this.state = null;
            var $container = $('#ffc-tabpanel-profile');
            $container.html('<div class="ffc-loading" role="status">' + ffcDashboard.strings.loading + '</div>');

            var url = ffcDashboard.restUrl + 'user/profile';
            if (ffcDashboard.viewAsUserId) url += '?viewAsUserId=' + ffcDashboard.viewAsUserId;

            var self = this;
            FFC.rest(url, { nonce: ffcDashboard.nonce })
                .then(function (response) { self.render(response); })
                .catch(function () {
                    $container.empty().append(FFC.notice('danger', 'error', ffcDashboard.strings.error, '', { role: 'alert' }));
                });
        }
    };

})(jQuery);
