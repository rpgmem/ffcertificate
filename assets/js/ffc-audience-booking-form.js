/**
 * FFC Audience Calendar — booking modal, user search, conflicts, create.
 *
 * Reads shared state/helpers from window.FFC.Audience (ffc-audience.js) and
 * registers the booking-form methods back on the namespace.
 *
 * @since 4.5.0 (split out of ffc-audience.js)
 * @package FreeFormCertificate\Audience
 */

(function($) {
    'use strict';

    var api   = window.FFC.Audience;
    var state = api.state;
    var parseDate  = api.parseDate;
    var escapeHtml = api.escapeHtml;
    var trapFocus  = api.trapFocus;
    var formatTime = api.formatTime;

    /**
     * A conflicting booking's hours in the plugin's time format (#2676).
     *
     * @param {Object} b Booking row with start_time and end_time.
     * @return {string}
     */
    function bookingHours(b) {
        return formatTime(b.start_time) + '–' + formatTime(b.end_time);
    }

    /**
     * Open booking modal
     */
    function openBookingModal(date, environmentId) {
        var $modal = $('#ffc-booking-modal');
        var dateObj = parseDate(date);
        var dateDisplay = dateObj.toLocaleDateString(ffcAudience.locale, {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });

        // A new booking: leave any edit mode an earlier opening set (#2243).
        setEditMode(null);

        // Reset form
        $('#ffc-booking-form')[0].reset();
        FFC.clearFieldMessage($('#ffc-booking-form').find('input, select, textarea'));
        $('#booking-date').val(date);
        $('#booking-end-date').val('').attr('min', date);
        $('#booking-repeat-until').val('').attr({ min: addDays(date, 7), max: addDays(date, 7 * (seriesMaxWeeks() - 1)) });
        state.seriesSkip = [];
        $('input[name="booking_span"][value="single"]').prop('checked', true);
        $('input[name="time_mode"][value="daily"]').prop('checked', true);
        $('#booking-skip-blocked').prop('checked', false);
        setAllDay(false);
        setRangeOptions(false);
        state.selectedUsers = {};
        updateSelectedUsers();
        $('#booking-audience-search').val('');
        $('#booking-space-search').val('');
        filterAudiences('');
        updateAudienceSummary();
        closeAudiencePicker(false);
        resetConflicts();
        setSubmitStep('check');
        $('#desc-char-count').text('0');

        // Set values
        $('.ffc-booking-date-display').text(dateDisplay);

        // Populate environment select (#1859): the spaces of the calendar in
        // view that open on this date. A bypass holder sees every space, the
        // restricted ones named with their reasons and marked.
        var $envSelect = $('#booking-environment-id');
        $envSelect.empty();

        var schedules = state.config.schedules || [];
        var scope = api.scopeEnvironments(state.selectedSchedule, 0);
        var hasMultipleSchedules = state.selectedSchedule > 0 ? false : schedules.length > 1;
        var listed = 0;

        scope.forEach(function(env) {
            var reasons = api.environmentReasons(env, date);
            if (reasons.length && !api.canBypass(env)) {
                return;
            }
            var label = hasMultipleSchedules ? env.schedule.name + ' - ' + env.name : env.name;
            var $option = $('<option></option>').val(env.id).text(label);
            if (reasons.length) {
                $option
                    .addClass('ffc-env-option-restricted')
                    .attr('data-reasons', reasons.join(' '))
                    .text(label + ' — ' + reasons.map(reasonLabel).join(', '));
            }
            $envSelect.append($option);
            listed++;
        });

        if (listed === 0) {
            FFC.fieldMessage($envSelect, 'error', ffcAudience.strings.noOpenEnvironments || 'No space is open on this date.');
        }

        // Update environment label in the booking form
        var currentSchedule = null;
        if (state.selectedSchedule > 0) {
            for (var s = 0; s < schedules.length; s++) {
                if (parseInt(schedules[s].id) === parseInt(state.selectedSchedule)) {
                    currentSchedule = schedules[s];
                    break;
                }
            }
        } else if (schedules.length === 1) {
            currentSchedule = schedules[0];
        }
        if (currentSchedule && currentSchedule.environmentLabel) {
            $('#booking-spaces-legend').html(escapeHtml(currentSchedule.environmentLabel) + ' <span class="ffc-required" aria-hidden="true">*</span>');
        }

        // Set selected environment, when it is listed.
        var selectedEnv = environmentId || state.selectedEnvironment || '';
        if (selectedEnv && $envSelect.find('option[value="' + parseInt(selectedEnv) + '"]').length) {
            $envSelect.val(selectedEnv);
        }
        updateEnvironmentStatus();
        updateOtherSpaces();
        state.certificateSchedule = null;
        updateCertificate();
        applyBookingShape();

        // Show audience select by default
        setBookingType('audience');

        state._triggerElement = document.activeElement;
        $modal.show();
        $modal.find('.ffc-modal-close').focus();
        trapFocus($modal);
    }

    /**
     * Switch the dialog between a new booking and editing one (#2243).
     *
     * Editing keeps who the booking is for, so the "For whom" section and
     * the weekly option leave; the date becomes a field of its own, since a
     * move may change it; the one button saves. A booking that has started
     * keeps its date, hours and space: those fields are locked and only the
     * description changes.
     *
     * @param {Object|null} editing `{id, started}`, or null for a new booking.
     */
    function setEditMode(editing) {
        var S = ffcAudience.strings || {};
        var started = !!(editing && editing.started);
        state.editing = editing;

        var $title = $('#ffc-booking-modal-title');
        $title.text(editing ? $title.attr('data-ffc-edit-title') : $title.attr('data-ffc-new-title'));
        $('#ffc-booking-who').prop('hidden', !!editing);
        $('input[name="booking_span"][value="weekly"]').closest('label').prop('hidden', !!editing);
        $('#booking-move-date-group').prop('hidden', !editing);
        $('#booking-edit-note')
            .text(editing ? (started ? (S.editStartedNote || '') : (S.editMoveNote || '')) : '')
            .prop('hidden', !editing);
        $('#booking-move-date, input[name="booking_span"], #booking-end-date, #booking-all-day, #booking-start-time, #booking-end-time, input[name="time_mode"], #booking-skip-blocked, #booking-environment-id')
            .prop('disabled', started);
        // A booking keeps one space when edited (#3348).
        updateOtherSpaces();
        // Editing leaves the certificate to the attendance screen (#3357).
        updateCertificate();
    }

    /* ----- The certificate line (#3357) ----- */

    /**
     * The certificate settings of the selected space's calendar, null when
     * it issues no certificate.
     *
     * @return {Object|null}
     */
    function certificateConfig() {
        var env = selectedEnvironment();
        return env && env.schedule && env.schedule.certificate ? env.schedule.certificate : null;
    }

    /**
     * Show the certificate line for a new booking on a calendar that issues
     * certificates, starting from the calendar's settings whenever the
     * calendar changes.
     */
    function updateCertificate() {
        var $section = $('#ffc-booking-certificate');
        if (!$section.length) {
            return;
        }
        var cert = state.editing ? null : certificateConfig();
        closeCertificatePanel(false);
        $section.prop('hidden', !cert);
        if (!cert) {
            state.certificateSchedule = null;
            updateEvaluationDays();
            return;
        }
        var scheduleId = parseInt(selectedEnvironment().schedule.id, 10);
        if (state.certificateSchedule !== scheduleId) {
            state.certificateSchedule = scheduleId;
            $section.find('select[data-position]').each(function() {
                var id = String(parseInt((cert.signers || {})[$(this).attr('data-position')], 10) || 0);
                $(this).val($(this).find('option[value="' + id + '"]').length ? id : '0');
            });
            var template = String(parseInt(cert.template, 10) || 0);
            var $template = $('#booking-certificate-template');
            $template.val($template.find('option[value="' + template + '"]').length ? template : '0');
            $('#booking-require-evaluation').prop('checked', !!cert.requireEvaluation);
            $('#booking-evaluation-days').val(cert.windowDays);
        }
        updateEvaluationDays();
        updateCertificateSummary();
    }

    /**
     * The days field shows, and is required, only while an evaluation is.
     */
    function updateEvaluationDays() {
        var on = !$('#ffc-booking-certificate').prop('hidden') && $('#booking-require-evaluation').is(':checked');
        var $group = $('#booking-evaluation-days-group').prop('hidden', !on);
        FFC.setRequiredWithin($group, on);
    }

    /**
     * The one line that says who signs and how the certificate is issued.
     */
    function updateCertificateSummary() {
        var S = ffcAudience.strings || {};
        var names = [];
        $('#ffc-booking-certificate select[data-position]').each(function() {
            if (parseInt($(this).val(), 10) > 0) {
                names.push($(this).find('option:selected').text().split(' — ')[0]);
            }
        });
        var parts = [];
        var $template = $('#booking-certificate-template');
        if (parseInt($template.val(), 10) > 0) {
            parts.push(String(S.certificateTemplate || 'Template %s').replace('%s', $template.find('option:selected').text()));
        }
        parts.push(
            names.length ? String(S.certificateSignedBy || 'Signed by %s').replace('%s', names.join(', ')) : (S.certificateNoSigner || 'The calendar\'s signers'),
            $('#booking-require-evaluation').is(':checked')
                ? String(S.certificateEvaluation || 'Evaluation required, %d days to answer').replace('%d', parseInt($('#booking-evaluation-days').val(), 10) || 0)
                : (S.certificateFromProfile || 'Issued from the profile of those who attended')
        );
        $('#booking-certificate-summary').text(parts.join(' · '));
    }

    /**
     * Open the certificate screen.
     */
    function openCertificatePanel() {
        $('#ffc-booking-modal .ffc-booking-dialog').addClass('is-editing-certificate');
        $('#booking-certificate-panel').prop('hidden', false);
        $('#booking-certificate-change').attr('aria-expanded', 'true');
        $('#ffc-booking-certificate select[data-position]').first().trigger('focus');
    }

    /**
     * Close the certificate screen. A required field left empty keeps it
     * open, with the browser's message.
     *
     * @param {boolean} refocus Whether to return the focus to Change.
     * @return {boolean} Whether it closed.
     */
    function closeCertificatePanel(refocus) {
        var days = $('#booking-evaluation-days')[0];
        if (refocus && days && days.required && !days.checkValidity()) {
            days.reportValidity();
            return false;
        }
        $('#ffc-booking-modal .ffc-booking-dialog').removeClass('is-editing-certificate');
        $('#booking-certificate-panel').prop('hidden', true);
        $('#booking-certificate-change').attr('aria-expanded', 'false');
        updateCertificateSummary();
        if (refocus) {
            $('#booking-certificate-change').trigger('focus');
        }
        return true;
    }

    /**
     * What a new booking sends about its certificate: nothing on a calendar
     * that issues none, or when editing.
     *
     * @return {Object}
     */
    function certificateData() {
        if (state.editing || !certificateConfig()) {
            return {};
        }
        var signers = {};
        $('#ffc-booking-certificate select[data-position]').each(function() {
            signers[$(this).attr('data-position')] = parseInt($(this).val(), 10) || 0;
        });
        var data = {
            certificate_signers: signers,
            certificate_template: parseInt($('#booking-certificate-template').val(), 10) || 0,
            require_evaluation: $('#booking-require-evaluation').is(':checked') ? 1 : 0
        };
        if (data.require_evaluation) {
            data.evaluation_days = parseInt($('#booking-evaluation-days').val(), 10) || 0;
        }
        return data;
    }

    /**
     * The number of spaces above which the "Where" list offers a search.
     */
    var SPACE_SEARCH_FROM = 6;

    /**
     * Draw the "Where" list (#3376) from the spaces the select holds, one
     * tick each, drawn like the audience list. The select carries the
     * event's first space for the rest of the dialog; a new booking may
     * tick more spaces of that calendar to book the same event in each
     * (#3348), while an edit keeps one, so its ticks are radios. Ticks made
     * before stay while their space is listed.
     */
    function updateOtherSpaces() {
        var $list = $('#booking-spaces-list');
        if (!$list.length) {
            return;
        }
        var $select = $('#booking-environment-id');
        var single = !!state.editing;
        var ticked = otherSpaceIds();
        var first = selectedEnvironment();
        var firstId = first ? parseInt(first.id, 10) : 0;
        $list.empty();

        $select.find('option').each(function() {
            var id = parseInt(this.value, 10);
            if (!id) {
                return;
            }
            // Only spaces of the first one's calendar are ever ticked together
            // (pickSpace), and opening the dialog resets the form, so an edit
            // starts from its one space.
            var checked = id === firstId || ticked.indexOf(id) !== -1;
            var $input = $('<input>')
                .attr('type', single ? 'radio' : 'checkbox')
                .val(id)
                .prop('checked', checked)
                .prop('disabled', $select.prop('disabled'));
            if (single) {
                $input.attr('name', 'booking_space');
            }
            var $option = $('<label class="ffc-audience-picker-option"></label>')
                .append($input, $('<span class="ffc-audience-picker-name"></span>').text($(this).text()));
            if ($(this).hasClass('ffc-env-option-restricted')) {
                $option.addClass('ffc-env-option-restricted');
            }
            $list.append($option);
        });

        var count = $list.children().length;
        $('#booking-space-search-group').prop('hidden', count <= SPACE_SEARCH_FROM);
        $('#booking-spaces-hint').prop('hidden', single || count < 2);
        filterSpaces($('#booking-space-search').val());
        updateSpacesNotice();
    }

    /**
     * The calendar a space belongs to, 0 when there is none.
     *
     * @param {Object|undefined|null} env A scope entry.
     * @return {number}
     */
    function calendarOf(env) {
        return env && env.schedule ? parseInt(env.schedule.id, 10) || 0 : 0;
    }

    /**
     * A space ticked or unticked in the "Where" list (#3376). The first
     * ticked, in list order, becomes the event's first space. An edit keeps
     * one space, a space of another calendar starts a new selection, since
     * one event stays in one calendar, and the last space cannot be
     * unticked, since a booking has one.
     *
     * @param {HTMLInputElement} input
     */
    function pickSpace(input) {
        var $inputs = $('#booking-spaces-list input');
        var env = api.scopeEnvironments(0, parseInt(input.value, 10))[0];
        // An edit's radios keep one space on their own.
        if (input.checked && calendarOf(env) !== calendarOf(selectedEnvironment())) {
            $inputs.not(input).prop('checked', false);
        }
        var $checked = $inputs.filter(':checked');
        if (!$checked.length) {
            input.checked = true;
            $checked = $(input);
        }
        var $select = $('#booking-environment-id');
        var first = $checked.first().val();
        if (String($select.val()) !== String(first)) {
            // The select's own listeners follow the new first space, and redraw the list.
            $select.val(first).trigger('change');
        } else {
            updateSpacesNotice();
        }
        invalidateCheck();
    }

    /**
     * Show only the spaces whose name holds the search (#3376).
     *
     * @param {string} query
     */
    function filterSpaces(query) {
        var needle = fold(query);
        $('#booking-spaces-list .ffc-audience-picker-option').each(function() {
            var name = fold($(this).find('.ffc-audience-picker-name').text());
            $(this).prop('hidden', needle !== '' && name.indexOf(needle) === -1);
        });
    }

    /**
     * The spaces ticked for this event besides its first one (#3348).
     *
     * @return {number[]}
     */
    function otherSpaceIds() {
        // An edit's list is radios, so only its one space is ever ticked.
        var first = parseInt($('#booking-environment-id').val(), 10);
        return $('#booking-spaces-list input:checked').map(function() {
            return parseInt(this.value, 10);
        }).get().filter(function(id) {
            return id !== first;
        });
    }

    /**
     * The caution shown while the event takes more than one space (#3348).
     */
    function updateSpacesNotice() {
        var $notice = $('#booking-spaces-notice');
        var others = otherSpaceIds().length;
        $notice.empty();
        // How the event counts attendance is asked only of an event in
        // several spaces (#3348).
        $('#booking-attendance-scope-group').prop('hidden', !others);
        if (!others) {
            $notice.prop('hidden', true);
            return;
        }
        var S = ffcAudience.strings || {};
        $notice
            .append(FFC.notice('warning', 'warning', [
                String(S.spacesNoticeCount || '%d spaces').replace('%d', others + 1),
                S.spacesNoticeUse || '',
                (attendanceScope() === 'event' ? S.spacesNoticeEvent : S.spacesNoticeAttendance) || ''
            ].filter(Boolean), S.spacesNoticeTitle || '', { role: 'status', hook: 'spaces-notice' }))
            .prop('hidden', false);
    }

    /**
     * How an event in several spaces counts attendance (#3348).
     *
     * @return {string} 'event' for one list for the event, 'space' otherwise.
     */
    function attendanceScope() {
        return $('input[name="attendance_scope"]:checked').val() === 'event' ? 'event' : 'space';
    }

    /**
     * Open the dialog on a booking, to edit or move it (#2243).
     *
     * The dialog opens the way a new booking's does, on the booking's date
     * and space, and is then filled with what the booking holds.
     *
     * @param {Object} booking A booking of the month read.
     */
    function openEditModal(booking) {
        openBookingModal(booking.booking_date, booking.environment_id);

        var today = (state.config && state.config.today) || '';
        setEditMode({ id: parseInt(booking.id, 10), started: today !== '' && booking.booking_date <= today });

        var range = booking.end_date && booking.end_date !== booking.booking_date;
        $('#booking-move-date').val(booking.booking_date);
        $('input[name="booking_span"][value="' + (range ? 'range' : 'single') + '"]').prop('checked', true);
        setRangeOptions(range);
        if (range) {
            $('#booking-end-date').val(booking.end_date);
            $('input[name="time_mode"][value="' + (booking.time_mode === 'span' ? 'span' : 'daily') + '"]').prop('checked', true);
        }
        setAllDay(!!parseInt(booking.is_all_day, 10));
        $('#booking-start-time').val(String(booking.start_time || '').slice(0, 5));
        $('#booking-end-time').val(String(booking.end_time || '').slice(0, 5));
        $('#booking-description').val(booking.description || '');
        $('#desc-char-count').text(String((booking.description || '').length));
        applyBookingShape();
        updateTimeModeHints();
        setSubmitStep('create');
        // Re-apply the lock: the span and all-day setters above enable fields.
        setEditMode(state.editing);
    }

    /**
     * A move to another date (#2243): the date the dialog books is the
     * date field's.
     */
    function moveToDate() {
        var date = $('#booking-move-date').val();
        if (!date) {
            return;
        }
        $('#booking-date').val(date);
        $('#booking-end-date').attr('min', date);
        $('.ffc-booking-date-display').text(formatBookingDate(date));
        updateTimeModeHints();
        updateEnvironmentStatus();
    }

    /**
     * The short label of a reason code (#1859).
     */
    /**
     * Render one date the way the modal's heading does (weekday, month name).
     *
     * @param {string} date Y-m-d.
     * @return {string}
     */
    function formatBookingDate(date) {
        return parseDate(date).toLocaleDateString(ffcAudience.locale, {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });
    }

    /**
     * Whether the dialog books several days (#2008): the "Several days"
     * segment is chosen.
     *
     * @return {boolean}
     */
    function isRange() {
        return $('input[name="booking_span"]:checked').val() === 'range';
    }

    /**
     * Whether the person chose a weekly series (#2243): the same day of the
     * week and hours, up to a year.
     *
     * @return {boolean}
     */
    function isWeekly() {
        return $('input[name="booking_span"]:checked').val() === 'weekly';
    }

    /**
     * The most weeks a series may repeat, as the server declares it.
     *
     * @return {number}
     */
    function seriesMaxWeeks() {
        return parseInt(ffcAudience.seriesMaxWeeks, 10) || 52;
    }

    /**
     * A date some days after another, both Y-m-d.
     *
     * @param {string} date Y-m-d.
     * @param {number} days Days to add.
     * @return {string}
     */
    function addDays(date, days) {
        var d = parseDate(date);
        d.setDate(d.getDate() + days);
        var month = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + month + '-' + day;
    }

    /**
     * The chosen way of reading the hours of a range: `daily` or `span`.
     *
     * @return {string}
     */
    function timeMode() {
        return $('input[name="time_mode"]:checked').val() || 'daily';
    }

    /**
     * Show the range fields only for several days (#1946, #2008): the last
     * day, the hours on each day and the blocked-day switch. A range may be
     * whole days too (#2404). The heading names the first and the last day.
     *
     * @param {boolean|string} range True (or a last day, Y-m-d) for several days.
     */
    function setRangeOptions(range) {
        var on = !!range;
        var date = $('#booking-date').val();
        var endDate = on ? ($('#booking-end-date').val() || '') : '';

        var weekly = isWeekly();
        $('#booking-end-date-group, #booking-range-options').prop('hidden', !on);
        $('#booking-end-date').prop('required', on);
        $('#booking-repeat-group').prop('hidden', !weekly);
        $('#booking-repeat-until').prop('required', weekly);
        updateWholeDayNote();

        if (date) {
            var until = weekly ? ($('#booking-repeat-until').val() || '') : '';
            var heading = formatBookingDate(date);
            if (endDate && endDate !== date) {
                heading += ' – ' + formatBookingDate(endDate);
            } else if (until) {
                heading = ((ffcAudience.strings || {}).weeklyUntil || '%1$s, every week until %2$s').replace('%1$s', heading).replace('%2$s', formatBookingDate(until));
            }
            $('.ffc-booking-date-display').text(heading);
        }
        updateTimeModeHints();
    }

    /**
     * Turn the all-day switch on or off and follow it with the time fields:
     * a day taken whole needs no hours.
     *
     * @param {boolean} on
     */
    function setAllDay(on) {
        $('#booking-all-day').prop('checked', !!on);
        $('#booking-time-row').prop('hidden', !!on);
        $('#booking-start-time').prop('required', !on).val(on ? '00:00' : '');
        $('#booking-end-time').prop('required', !on).val(on ? '23:59' : '');
        // Whole days have no hours to read on each day (#2404).
        $('#booking-range-options .ffc-booking-choices').prop('hidden', !!on);
    }

    /**
     * The booking shape of the calendar the chosen space belongs to (#2404):
     * whether a booking may cover several days, and whether it may choose
     * its hours. Both default to allowed; the server enforces them anyway.
     *
     * @return {{multi: boolean, time: boolean}}
     */
    function bookingShape() {
        var id = parseInt($('#booking-environment-id').val(), 10);
        var schedules = (state.config && state.config.schedules) || [];
        for (var s = 0; s < schedules.length; s++) {
            var envs = schedules[s].environments || [];
            for (var e = 0; e < envs.length; e++) {
                if (parseInt(envs[e].id, 10) === id) {
                    return {
                        multi: schedules[s].allowMultiDay !== false,
                        time: schedules[s].allowTimeSelection !== false
                    };
                }
            }
        }
        return { multi: true, time: true };
    }

    /**
     * Fit the form to the calendar's booking shape (#2404). Without several
     * days, "Several days" leaves the duration and a new booking falls back
     * to one day; weekly stays, each of its dates being one day. Without a
     * choice of time, the hours and the all-day switch leave and the booking
     * is whole-day, said in a note. A booking being edited keeps the span it
     * has: the server decides whether the change is allowed.
     */
    function applyBookingShape() {
        var shape = bookingShape();
        var wasForced = !!(state.bookingShape && !state.bookingShape.time);
        state.bookingShape = shape;

        $('input[name="booking_span"][value="range"]').closest('label').prop('hidden', !shape.multi);
        if (!shape.multi && isRange() && !state.editing) {
            $('input[name="booking_span"][value="single"]').prop('checked', true);
            setRangeOptions(false);
        }

        $('#booking-all-day-group').prop('hidden', !shape.time);
        if (!shape.time) {
            setAllDay(true);
        } else if (wasForced && !state.editing) {
            // A space whose calendar lets the hours be chosen gives them back.
            setAllDay(false);
        }
        updateWholeDayNote();
    }

    /**
     * Say why there are no hours when the calendar books whole days (#2404).
     */
    function updateWholeDayNote() {
        var S = ffcAudience.strings || {};
        var whole = !!(state.bookingShape && !state.bookingShape.time);
        $('#booking-whole-day-note')
            .text(whole ? (isRange() ? (S.wholeDaysNote || '') : (S.wholeDayNote || '')) : '')
            .prop('hidden', !whole);
    }

    /**
     * Say under each time mode what it will book, with the times and days
     * the form holds (#2008); empty until the form holds them.
     */
    function updateTimeModeHints() {
        var S = ffcAudience.strings || {};
        var start = $('#booking-start-time').val() || '';
        var end = $('#booking-end-time').val() || '';
        var date = $('#booking-date').val() || '';
        var endDate = $('#booking-end-date').val() || '';
        var daily = '';
        var span = '';

        if (start && end) {
            daily = (S.hintDaily || '%1$s–%2$s on each day').replace('%1$s', start).replace('%2$s', end);
            if (date && endDate) {
                span = (S.hintSpan || 'From %1$s on %2$s to %3$s on %4$s')
                    .replace('%1$s', start)
                    .replace('%2$s', shortDate(date))
                    .replace('%3$s', end)
                    .replace('%4$s', shortDate(endDate));
            }
        }
        $('[data-ffc-time-mode-hint="daily"]').text(daily);
        $('[data-ffc-time-mode-hint="span"]').text(span);
    }

    /**
     * A day and month, the way the locale writes them (22/10).
     *
     * @param {string} date Y-m-d.
     * @return {string}
     */
    function shortDate(date) {
        return parseDate(date).toLocaleDateString(ffcAudience.locale, { day: '2-digit', month: '2-digit' });
    }

    /**
     * The chosen booking type: `audience` or `individual`.
     *
     * @return {string}
     */
    function bookingType() {
        return $('input[name="booking_type"]:checked').val() || 'audience';
    }

    /**
     * Choose a booking type and show the picker that goes with it.
     *
     * @param {string} [type] `audience` or `individual`; the chosen one when left out.
     */
    function setBookingType(type) {
        if (type) {
            $('input[name="booking_type"][value="' + type + '"]').prop('checked', true);
        }
        var isAudience = bookingType() === 'audience';
        $('#audience-select-group').prop('hidden', !isAudience);
        $('#user-select-group').prop('hidden', isAudience);
    }

    /* ----- Audience picker (#2008) ----- */

    /**
     * The audience checkboxes the calendar module rendered.
     *
     * @return {jQuery}
     */
    function audienceInputs() {
        return $('#booking-audiences input[type="checkbox"]');
    }

    /**
     * The ids of the checked audiences.
     *
     * @return {number[]}
     */
    function selectedAudienceIds() {
        return audienceInputs().filter(':checked').map(function() {
            return parseInt(this.value, 10);
        }).get();
    }

    /**
     * Every audience under one, at any depth.
     *
     * @param {string|number} id
     * @return {jQuery}
     */
    function audienceDescendants(id) {
        var $out = $();
        audienceInputs().filter('[data-parent="' + parseInt(id, 10) + '"]').each(function() {
            $out = $out.add(this).add(audienceDescendants(this.value));
        });
        return $out;
    }

    /**
     * Follow one checkbox: a parent takes its sub-audiences with it, on and
     * off, as the select it replaced did.
     *
     * @param {HTMLInputElement} input
     */
    function toggleAudience(input) {
        audienceDescendants(input.value).prop('checked', input.checked);
        updateAudienceSummary();
    }

    /**
     * Draw what is chosen: a chip per audience under the list, and the
     * summary the phone screen shows in place of the list.
     */
    function updateAudienceSummary() {
        var S = ffcAudience.strings || {};
        var $checked = audienceInputs().filter(':checked');
        var $chips = $('#booking-audience-chips').empty();
        var $value = $('#booking-audience-summary-value').empty();

        if (!$checked.length) {
            $value.text(S.noneSelected || 'None selected');
            $chips.prop('hidden', true);
            return;
        }

        $checked.each(function(i) {
            var $row = $(this).closest('.ffc-audience-picker-option');
            var name = $row.find('.ffc-audience-picker-name').text();
            var $dot = $row.find('.ffc-color-dot').first().clone();
            var remove = FFC.button({
                label: (S.removeAudience || 'Remove %s').replace('%s', name),
                category: 'neutral',
                icon: 'cross',
                iconOnly: true,
                className: 'ffc-audience-picker-chip-remove',
                attrs: { 'data-id': this.value }
            });
            $chips.append($('<span class="ffc-audience-picker-chip"></span>').append($dot, $('<span></span>').text(name), remove));

            if (i < 2) {
                $value.append($('<span class="ffc-audience-picker-summary-item"></span>').append($dot.clone(), document.createTextNode(name)));
            }
        });
        if ($checked.length > 2) {
            $value.append($('<span class="ffc-audience-picker-summary-more"></span>').text(
                (S.moreAudiences || '+%d more').replace('%d', String($checked.length - 2))
            ));
        }
        $chips.prop('hidden', false);
    }

    /**
     * Keep the audiences whose name holds the query; accents and case do
     * not count.
     *
     * @param {string} query
     */
    function filterAudiences(query) {
        var needle = fold(query);
        $('#booking-audiences .ffc-audience-picker-option').each(function() {
            var name = fold($(this).find('.ffc-audience-picker-name').text());
            $(this).prop('hidden', needle !== '' && name.indexOf(needle) === -1);
        });
    }

    /**
     * Lower case, without accents.
     *
     * @param {string} text
     * @return {string}
     */
    function fold(text) {
        var out = String(text || '').toLowerCase().trim();
        return typeof out.normalize === 'function' ? out.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : out;
    }

    /**
     * Open the picker as its own screen (a phone, where the list does not
     * fit beside the form); on a wider screen it is already in the form.
     */
    function openAudiencePicker() {
        $('#ffc-booking-modal .ffc-booking-dialog').addClass('is-picking-audiences');
        $('#booking-audience-summary').attr('aria-expanded', 'true');
        $('#booking-audience-search').trigger('focus');
    }

    /**
     * Close the picker screen.
     *
     * @param {boolean} [refocus] Give the focus back to the summary.
     */
    function closeAudiencePicker(refocus) {
        $('#ffc-booking-modal .ffc-booking-dialog').removeClass('is-picking-audiences');
        $('#booking-audience-summary').attr('aria-expanded', 'false');
        if (refocus) {
            $('#booking-audience-summary').trigger('focus');
        }
    }

    /* ----- The one submit button (#2008) ----- */

    /**
     * Set the dialog's one button to a step: `check` asks for the conflicts,
     * `create` makes the booking. The label and the category follow.
     *
     * @param {string} step `check` or `create`.
     */
    function setSubmitStep(step) {
        var S = ffcAudience.strings || {};
        var create = step === 'create';
        // An edit saves in one step: the server runs the checks (#2243).
        var saving = create && !!state.editing;
        $('#ffc-booking-submit')
            .attr('data-step', create ? 'create' : 'check')
            .toggleClass('ffc-btn-primary', !create || saving)
            .toggleClass('ffc-icon-search', !create)
            .toggleClass('ffc-btn-create ffc-icon-plus', create && !saving)
            .toggleClass('ffc-icon-checkmark', saving)
            .removeClass('ffc-btn-loading')
            .prop('disabled', false)
            .text(saving ? (S.saveChanges || 'Save changes') : (create ? (S.createBooking || 'Create Booking') : (S.checkConflicts || 'Check Conflicts')));
    }

    /**
     * Mark the button busy while a request runs: the label stays.
     *
     * @param {boolean} busy
     */
    function setSubmitBusy(busy) {
        $('#ffc-booking-submit').toggleClass('ffc-btn-loading', busy).prop('disabled', busy);
    }

    /**
     * The button's action: check first, create once the check has passed.
     */
    function submitBooking() {
        var create = $('#ffc-booking-submit').attr('data-step') === 'create';
        if (state.editing) {
            createBooking();
        } else if (isWeekly()) {
            if (create) {
                createSeries();
            } else {
                checkSeries();
            }
        } else if (create) {
            createBooking();
        } else {
            checkConflicts();
        }
    }

    /**
     * The lines of a series check (#2243): each date that cannot be booked,
     * with why. Those dates are left out of the series.
     *
     * @param {Array} occurrences The server's list.
     * @return {string[]}
     */
    function seriesProblemLines(occurrences) {
        return (occurrences || []).filter(function(o) {
            return o.problems && o.problems.length;
        }).map(function(o) {
            return o.label + ': ' + o.problems.map(function(p) { return p.message; }).join(' ');
        });
    }

    /**
     * Show what a series check found, and keep the dates it leaves out.
     *
     * @param {Object} body The server's answer: `occurrences`, `bookable`.
     * @return {boolean} Whether any date can be booked.
     */
    function showSeriesCheck(body) {
        var S = ffcAudience.strings || {};
        var occurrences = body.occurrences || [];
        var lines = seriesProblemLines(occurrences);
        var bookable = parseInt(body.bookable, 10) || 0;

        state.seriesSkip = occurrences.filter(function(o) {
            return o.problems && o.problems.length;
        }).map(function(o) { return o.date; });

        var title = (S.seriesBookable || '%1$d of %2$d dates can be booked.')
            .replace('%1$d', bookable)
            .replace('%2$d', occurrences.length);

        if (bookable === 0) {
            $('#ffc-conflict-error')
                .empty()
                .append(FFC.notice('danger', 'error', lines, title, { role: 'alert', hook: 'conflict-error' }))
                .prop('hidden', false);
            return false;
        }

        if (lines.length) {
            lines.unshift(S.seriesSkipped || 'These dates will be left out:');
        }
        $('#ffc-conflict-error')
            .empty()
            .append(FFC.notice(lines.length ? 'warning' : 'success', lines.length ? 'warning' : 'success', lines, title, { role: 'status', hook: 'conflict-error' }))
            .prop('hidden', false);
        return true;
    }

    /**
     * Check every date of a weekly series against the calendar's rules and
     * the room (#2243). The dates that cannot be booked are listed and left
     * out; the rest are booked by the next step.
     */
    function checkSeries() {
        if (!validateBookingForm()) {
            return;
        }

        var data = getBookingFormData();
        data.preview = 1;

        resetConflicts();
        setSubmitBusy(true);

        FFC.rest(ffcAudience.restUrl + 'bookings', {
            method: 'POST',
            timeout: 30000,
            nonce: ffcAudience.nonce,
            data: data
        })
            .then(function(response) {
                setSubmitStep(response && response.success && showSeriesCheck(response) ? 'create' : 'check');
            })
            .catch(function(err) {
                var body = err && err.xhr && err.xhr.responseJSON;
                setSubmitStep('check');
                $('#ffc-conflict-error')
                    .empty()
                    .append(FFC.notice('danger', 'error', (body && body.message) || ffcAudience.strings.error, '', { role: 'alert', hook: 'conflict-error' }))
                    .prop('hidden', false);
            });
    }

    /**
     * Book the dates a series check passed (#2243). A date that went wrong
     * since the check comes back with the fresh list, to be checked again.
     */
    function createSeries() {
        if (!validateBookingForm()) {
            return;
        }

        var data = getBookingFormData();
        data.skip_dates = state.seriesSkip || [];

        setSubmitBusy(true);

        FFC.rest(ffcAudience.restUrl + 'bookings', {
            method: 'POST',
            nonce: ffcAudience.nonce,
            data: data
        })
            .then(function(response) {
                if (response && response.success) {
                    api.closeModals();
                    api.renderCalendar();
                    api.announce('#ffc-audience-status', 'success', response.message || ffcAudience.strings.bookingCreated);
                } else {
                    setSubmitStep('check');
                    api.announce('#ffc-conflict-error', 'danger', (response && response.message) || ffcAudience.strings.error);
                }
            })
            .catch(function(err) {
                var body = err && err.xhr && err.xhr.responseJSON;
                setSubmitStep('check');
                if (body && body.code === 'series_changed') {
                    showSeriesCheck(body);
                    return;
                }
                api.announce('#ffc-conflict-error', 'danger', (body && body.message) || ffcAudience.strings.error);
            });
    }

    /**
     * A change to what is being booked undoes a check made for something
     * else: the conflicts go and the button asks for a new check.
     */
    function invalidateCheck() {
        if ($('#ffc-booking-submit').attr('data-step') !== 'create') {
            return;
        }
        resetConflicts();
        setSubmitStep('check');
    }

    /**
     * Hide both conflict notices and untick the acknowledgement.
     */
    function resetConflicts() {
        $('#ffc-conflict-warning, #ffc-conflict-error').prop('hidden', true);
        $('#ffc-conflict-acknowledge').prop('checked', false);
    }

    function reasonLabel(code) {
        var S = ffcAudience.strings || {};
        var labels = {
            closed_day: S.reasonClosed || 'Closed',
            holiday: S.reasonHoliday || 'Holiday',
            outside_hours: S.reasonOutsideHours || 'Outside hours',
            past_date: S.reasonPast || 'Past date',
            beyond_window: S.reasonBeyondWindow || 'Beyond the booking window'
        };
        return labels[code] || code;
    }

    /**
     * The environment the form has selected, as a scope entry.
     */
    function selectedEnvironment() {
        var id = parseInt($('#booking-environment-id').val());
        if (!id) {
            return null;
        }
        var matches = api.scopeEnvironments(0, id);
        return matches.length ? matches[0] : null;
    }

    /**
     * Show, under the space, why it cannot be booked at the chosen date and
     * times (#1859). Tags with token colours; hidden when nothing applies.
     */
    function updateEnvironmentStatus() {
        var $select = $('#booking-environment-id');
        var $status = $('#booking-environment-status');
        if (!$status.length) {
            $status = $('<div id="booking-environment-status" class="ffc-env-status" hidden></div>');
            $select.after($status);
        }
        $status.empty();

        var env = selectedEnvironment();
        var date = $('#booking-date').val();
        if (!env || !date) {
            $status.attr('hidden', 'hidden');
            return;
        }

        var allDay = $('#booking-all-day').is(':checked');
        var reasons = api.environmentReasons(
            env,
            date,
            allDay ? '' : $('#booking-start-time').val(),
            allDay ? '' : $('#booking-end-time').val()
        );

        if (!reasons.length) {
            $status.attr('hidden', 'hidden');
            return;
        }

        reasons.forEach(function(code) {
            $status.append($('<span></span>').addClass('ffc-env-reason-tag ffc-env-reason-' + code).text(reasonLabel(code)));
        });
        $status.removeAttr('hidden');
    }

    /**
     * Search users
     */
    function searchUsers(query) {
        FFC.request('ffc_search_users', { query: query }, { nonce: ffcAudience.searchUsersNonce })
            .then(function(data) {
                if (data && data.length > 0) {
                    var html = '';
                    data.forEach(function(user) {
                        if (!state.selectedUsers[user.id]) {
                            html += '<div class="ffc-user-result" data-id="' + user.id + '" data-name="' + escapeHtml(user.name) + '">' + escapeHtml(user.name) + ' (' + escapeHtml(user.email) + ')</div>';
                        }
                    });
                    $('#booking-user-results').html(html).addClass('is-active');
                } else {
                    $('#booking-user-results').removeClass('is-active').empty();
                }
            })
            .catch(function() {
                $('#booking-user-results').removeClass('is-active').empty();
            });
    }

    /**
     * Update selected users display
     */
    function updateSelectedUsers() {
        var html = '';
        var ids = [];
        for (var id in state.selectedUsers) {
            html += '<span class="ffc-selected-user">' + escapeHtml(state.selectedUsers[id]) + '<span class="ffc-selected-user-remove" data-id="' + id + '">&times;</span></span>';
            ids.push(id);
        }
        $('#booking-selected-users').html(html);
        $('#booking-user-ids').val(ids.join(','));
    }

    /**
     * The soft clashes a conflict check reports, one line each: audiences
     * already booked that day, and the people booked elsewhere at the time,
     * by name (#2243). Empty when there are none.
     *
     * @param {Object} conflicts The `conflicts` object of the check.
     * @returns {string[]}
     */
    function softConflictLines(conflicts) {
        if (conflicts.softLines) {
            // Already gathered from every space of the event (#3348).
            return conflicts.softLines;
        }
        var s = ffcAudience.strings;
        var lines = [];

        if (conflicts.audience_same_day && conflicts.audience_same_day.length > 0) {
            var grouped = {};
            conflicts.audience_same_day.forEach(function(b) {
                if (!grouped[b.audience_name]) {
                    grouped[b.audience_name] = [];
                }
                grouped[b.audience_name].push(bookingHours(b));
            });
            lines.push(s.audienceSameDayWarning || 'This audience group already has a booking on this day:');
            for (var name in grouped) {
                lines.push(name + ': ' + grouped[name].join(', '));
            }
        }

        var peopleBookings = conflicts.type === 'user' ? conflicts.bookings : conflicts.user_bookings;
        if (peopleBookings && peopleBookings.length > 0) {
            // The count comes alone to a caller who may not see names (#2691).
            var count = typeof conflicts.affected_count === 'number' ? conflicts.affected_count : (conflicts.affected_users ? conflicts.affected_users.length : 0);
            // One sentence per count, never a number glued to a fragment (#2668).
            var overlap = 1 === count ? (s.memberOverlapping || '%d member has overlapping bookings.') : (s.membersOverlapping || '%d members have overlapping bookings.');
            lines.push(overlap.replace('%d', count));
            var names = conflicts.affected_names || [];
            if (names.length > 0) {
                var list = names.join(', ');
                if (conflicts.affected_more > 0) {
                    list += ' ' + (s.andMore || 'and %d more').replace('%d', conflicts.affected_more);
                }
                lines.push(list);
            }
        }

        return lines;
    }

    /**
     * Check for conflicts
     */
    function checkConflicts() {
        if (!validateBookingForm()) {
            return;
        }

        var data = getBookingFormData();

        resetConflicts();
        setSubmitBusy(true);

        // Every space of the event is checked; one answer tells them all (#3348).
        var spaces = [data.environment_id].concat(data.environment_ids || []);
        function check(environmentId) {
            return FFC.rest(ffcAudience.restUrl + 'conflicts', {
                method: 'POST',
                timeout: 30000, // 30 second timeout
                nonce: ffcAudience.nonce,
                data: {
                    environment_id: environmentId,
                    booking_date: data.booking_date,
                    start_time: data.start_time,
                    end_time: data.end_time,
                    end_date: data.end_date,
                    time_mode: data.time_mode,
                    skip_blocked: data.skip_blocked,
                    audience_ids: data.audience_ids,
                    user_ids: data.user_ids
                }
            });
        }
        var checked = spaces.length === 1
            ? check(spaces[0])
            : Promise.all(spaces.map(check)).then(function(responses) {
                return mergeConflictChecks(spaces, responses);
            });
        checked
            .then(function(response) {
                try {
                    if (response && response.success) {
                        var conflicts = response.conflicts || {};
                        var isHardConflict = (conflicts.type === 'environment');
                        // People and audience clashes come with a room clash
                        // too, so one check tells everything (#2243).
                        var softWarnings = softConflictLines(conflicts);

                        if (isHardConflict && conflicts.can_override) {
                            // HARD CONFLICT the person may override (#1859):
                            // offer the booking; the warning lists it again.
                            var overrideTimes = conflictTimes(conflicts);
                            $('#ffc-conflict-error')
                                .empty()
                                .append(FFC.notice('warning', 'warning', [overrideTimes].concat(softWarnings), ffcAudience.strings.hardConflict || 'This time slot is already booked for this environment.', { role: 'status', hook: 'conflict-error' }))
                                .prop('hidden', false);
                            setSubmitStep('create');
                        } else if (isHardConflict) {
                            // HARD CONFLICT — block booking
                            var errorMsg = ffcAudience.strings.hardConflict || 'This time slot is already booked for this environment.';
                            var times = conflictTimes(conflicts);

                            $('#ffc-conflict-error')
                                .empty()
                                .append(FFC.notice('danger', 'error', [times].concat(softWarnings), errorMsg, { role: 'alert', hook: 'conflict-error' }))
                                .prop('hidden', false);

                            // No booking here: the button stays a check, for
                            // after the time or the space has changed.
                            setSubmitStep('check');
                        } else {
                            setSubmitStep('create');

                            if (softWarnings.length > 0) {
                                // SOFT CONFLICT: show warning + require acknowledgment
                                // The acknowledgement checkbox is markup of the
                                // form, so it moves into the notice instead of
                                // being rebuilt: its change handler stays bound.
                                var $warning = $('#ffc-conflict-warning');
                                var ack = $warning.find('.ffc-conflict-acknowledge').detach()[0];
                                $warning
                                    .empty()
                                    .append(FFC.notice('warning', 'warning', softWarnings, '', { role: 'status', hook: 'conflict-warning', children: [ack] }))
                                    .prop('hidden', false);
                                // The booking waits for the acknowledgement.
                                $('#ffc-booking-submit').prop('disabled', true);
                            }
                        }
                    } else {
                        setSubmitStep('check');
                        api.announce('#ffc-conflict-error', 'danger', (response && response.message) || ffcAudience.strings.error);
                    }
                } catch (e) {
                    console.error('Error processing conflict response:', e);
                    setSubmitStep('check');
                    api.announce('#ffc-conflict-error', 'danger', ffcAudience.strings.error);
                }
            })
            .catch(function(err) {
                var xhr = err && err.xhr;
                console.error('Conflict check error:', err && err.message, xhr && xhr.responseText);
                var message = ffcAudience.strings.error;
                if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
                    // A refusal the server explains (a range over the limit,
                    // #2243) is shown where the conflicts are, like one.
                    setSubmitStep('check');
                    $('#ffc-conflict-error')
                        .empty()
                        .append(FFC.notice('danger', 'error', xhr.responseJSON.message, '', { role: 'alert', hook: 'conflict-error' }))
                        .prop('hidden', false);
                    return;
                } else if (xhr && xhr.statusText === 'timeout') {
                    message = ffcAudience.strings.timeout;
                }
                setSubmitStep('check');
                api.announce('#ffc-conflict-error', 'danger', message);
            });
    }

    /**
     * One answer from the conflict checks of every space of an event
     * (#3348): a room clash in any space is a clash of the event, named with
     * its space, and may be overridden only where every clashing space may.
     *
     * @param {number[]} spaces    The spaces checked, the first one first.
     * @param {Object[]} responses Their answers, in the same order.
     * @return {Object} An answer shaped like one space's.
     */
    function mergeConflictChecks(spaces, responses) {
        var failed = responses.filter(function(response) {
            return !(response && response.success);
        });
        if (failed.length) {
            return failed[0];
        }
        var merged = { type: null, bookings: [], can_override: true };
        var soft = [];
        responses.forEach(function(response, index) {
            var conflicts = response.conflicts || {};
            var env = api.scopeEnvironments(0, spaces[index])[0];
            if (conflicts.type === 'environment') {
                merged.type = 'environment';
                merged.can_override = merged.can_override && !!conflicts.can_override;
                merged.lines = (merged.lines || []).concat([(env ? env.name + ': ' : '') + (conflicts.bookings || []).map(bookingHours).join(', ')]);
            }
            softConflictLines(conflicts).forEach(function(line) {
                if (soft.indexOf(line) === -1) {
                    soft.push(line);
                }
            });
        });
        merged.softLines = soft;
        return { success: true, conflicts: merged };
    }

    /**
     * The hours a room clash takes, each space on its own line when the
     * event takes several (#3348).
     *
     * @param {Object} conflicts A conflict check's `conflicts`.
     * @return {string}
     */
    function conflictTimes(conflicts) {
        return conflicts.lines ? conflicts.lines.join(' · ') : conflicts.bookings.map(bookingHours).join(', ');
    }

    /**
     * Create booking
     *
     * A booking that breaks a rule, or overrides a conflict, comes back as a
     * 409 listing every reason (#1859). The person then reads them in one
     * warning; agreeing sends the same booking again with the confirmation.
     *
     * @param {boolean} [confirmed] Send the override confirmation.
     */
    function createBooking(confirmed, reason) {
        if (!validateBookingForm()) {
            return;
        }

        var editing = state.editing;
        var data = getBookingFormData();
        if (editing) {
            // Who it is for stays as booked; a started booking sends only its text.
            data = editing.started
                ? { booking_date: '', description: data.description }
                : {
                    environment_id: data.environment_id,
                    booking_date: data.booking_date,
                    start_time: data.start_time,
                    end_time: data.end_time,
                    is_all_day: data.is_all_day,
                    end_date: data.end_date,
                    time_mode: data.time_mode,
                    skip_blocked: data.skip_blocked,
                    description: data.description
                };
        }
        if (confirmed === true) {
            data.confirm_override = true;
            if (reason) {
                data.override_reason = reason;
            }
        }

        var $btn = $('#ffc-booking-submit');
        function restore() {
            setSubmitStep('create');
        }

        setSubmitBusy(true);

        FFC.rest(ffcAudience.restUrl + 'bookings' + (editing ? '/' + editing.id : ''), {
            method: editing ? 'PUT' : 'POST',
            data: data,
            nonce: ffcAudience.nonce
        })
            .then(function(response) {
                if (response && response.success) {
                    api.closeModals();
                    api.renderCalendar();
                    api.announce('#ffc-audience-status', 'success', editing ? (response.message || ffcAudience.strings.bookingChanged) : ((response.booking_ids && response.booking_ids.length > 1 && response.message) || ffcAudience.strings.bookingCreated));
                } else {
                    restore();
                    api.announce('#ffc-conflict-error', 'danger', (response && response.message) || ffcAudience.strings.error);
                }
            })
            .catch(function(err) {
                var body = err && err.xhr && err.xhr.responseJSON;
                if (body && body.code === 'override_confirmation_required' && confirmed !== true) {
                    var reasons = (body.reasons || []).slice();
                    if (body.colliding_dates && body.colliding_dates.length) {
                        reasons.push({
                            code: 'colliding_dates',
                            message: ((ffcAudience.strings || {}).collidingDays || 'Already booked on: %s').replace('%s', body.colliding_dates.join(', '))
                        });
                    }
                    var S = ffcAudience.strings || {};
                    var asked = body.reason_required;
                    FFC.overrideConfirm({
                        reasons: reasons,
                        strings: S.override,
                        // Days taken from other bookings need the operator's reason (#2243).
                        reasonField: asked ? {
                            label: S.overrideReason || 'Reason',
                            hint: String(S.overrideReasonHint || '').replace('%1$d', asked.min).replace('%2$d', asked.max),
                            min: asked.min,
                            max: asked.max
                        } : null
                    }).then(function(agreed) {
                        if (agreed) {
                            createBooking(true, typeof agreed === 'string' ? agreed : '');
                        } else {
                            restore();
                            $btn.trigger('focus');
                        }
                    });
                    return;
                }
                restore();
                api.announce('#ffc-conflict-error', 'danger', (body && body.message) || ffcAudience.strings.error);
            });
    }

    /**
     * Validate booking form.
     *
     * Each problem is said under its own field, in the field-message
     * standard (#1844), instead of in an `alert()` that named one problem
     * and hid the field it was about. Every field is checked, so all the
     * problems show at once, and the first one takes the focus.
     */
    function validateBookingForm() {
        var S = ffcAudience.strings;
        var isAllDay = $('#booking-all-day').is(':checked');
        var $start = $('#booking-start-time');
        var $end = $('#booking-end-time');
        var $description = $('#booking-description');
        var type = bookingType();
        var invalid = [];

        function check($field, message) {
            if (message) {
                FFC.fieldMessage($field, 'error', message);
                invalid.push($field[0]);
            } else {
                FFC.clearFieldMessage($field);
            }
        }

        if (isAllDay) {
            FFC.clearFieldMessage($start.add($end));
        } else {
            var fill = S.fillTimeFields || 'Please fill in the time fields.';
            check($start, $start.val() ? '' : fill);
            // A span runs from one day to another, so its start may come after its end.
            var lastDay = isRange() ? ($('#booking-end-date').val() || '') : '';
            var isSpan = lastDay !== '' && lastDay !== $('#booking-date').val() && timeMode() === 'span';
            check($end, !$end.val() ? fill : (!isSpan && $start.val() && $start.val() >= $end.val() ? S.invalidTime : ''));
        }

        // Several days need a last day after the first (#2008).
        var $endDate = $('#booking-end-date');
        if (isRange()) {
            var endDate = $endDate.val() || '';
            check($endDate, !endDate ? (S.endDateRequired || 'Choose the last day.') : (endDate <= $('#booking-date').val() ? (S.endDateInvalid || 'The last day must come after the first.') : ''));
        } else {
            FFC.clearFieldMessage($endDate);
        }

        // A weekly series needs its last week, within the cap (#2243).
        var $repeat = $('#booking-repeat-until');
        if (isWeekly()) {
            var until = $repeat.val() || '';
            var first = $('#booking-date').val();
            var tooLong = until && until > addDays(first, 7 * (seriesMaxWeeks() - 1));
            check($repeat, !until ? (S.repeatUntilRequired || 'Choose until when the booking repeats.')
                : (until < addDays(first, 7) ? (S.repeatUntilInvalid || 'Repeat until must be at least a week after the first date.')
                    : (tooLong ? (S.repeatUntilTooLong || 'A weekly series can repeat for at most %d weeks.').replace('%d', seriesMaxWeeks()) : '')));
        } else {
            FFC.clearFieldMessage($repeat);
        }

        var length = ($description.val() || '').trim().length;
        check($description, length < 15 || length > 300 ? S.descriptionRequired : '');

        var $audiences = $('#booking-audience-search');
        var $users = $('#booking-user-search');
        if (state.editing) {
            // An edit keeps who the booking is for (#2243).
            FFC.clearFieldMessage($audiences.add($users));
        } else if (type === 'audience') {
            // The message goes under the list, where the choice is made; on
            // a phone the summary carries it, and opening the picker shows it.
            if (selectedAudienceIds().length === 0) {
                FFC.fieldMessage($audiences, 'error', S.selectAudience, { after: $('#booking-audiences') });
                invalid.push(window.matchMedia && window.matchMedia('(max-width: 600px)').matches ? $('#booking-audience-summary')[0] : $audiences[0]);
            } else {
                FFC.clearFieldMessage($audiences);
            }
            FFC.clearFieldMessage($users);
        } else {
            var userIds = $('#booking-user-ids').val();
            // The picker's chosen users sit under the search box; the
            // message goes after them, where the choice shows.
            if (!userIds || userIds.trim() === '') {
                FFC.fieldMessage($users, 'error', S.selectUser, { after: $('#booking-selected-users') });
                invalid.push($users[0]);
            } else {
                FFC.clearFieldMessage($users);
            }
            FFC.clearFieldMessage($audiences);
        }

        if (invalid.length) {
            $(invalid[0]).trigger('focus');
            return false;
        }
        return true;
    }

    /**
     * Get booking form data
     */
    function getBookingFormData() {
        var type = bookingType();
        var isAllDay = $('#booking-all-day').is(':checked');
        var data = {
            environment_id: parseInt($('#booking-environment-id').val()),
            booking_date: $('#booking-date').val(),
            start_time: isAllDay ? '00:00' : $('#booking-start-time').val(),
            end_time: isAllDay ? '23:59' : $('#booking-end-time').val(),
            is_all_day: isAllDay ? 1 : 0,
            booking_type: type,
            description: $('#booking-description').val().trim(),
            end_date: isRange() ? ($('#booking-end-date').val() || '') : '',
            time_mode: timeMode(),
            skip_blocked: $('#booking-skip-blocked').is(':checked') ? 1 : 0,
            audience_ids: [],
            user_ids: []
        };

        if (isWeekly()) {
            data.repeat_until = $('#booking-repeat-until').val() || '';
        }

        var others = otherSpaceIds();
        if (others.length) {
            data.environment_ids = others;
            data.attendance_scope = attendanceScope();
        }

        $.extend(data, certificateData());

        if (type === 'audience') {
            data.audience_ids = selectedAudienceIds();
        } else {
            data.user_ids = ($('#booking-user-ids').val() || '').split(',').filter(function(id) {
                return id.trim() !== '';
            }).map(function(id) {
                return parseInt(id);
            });
        }

        return data;
    }

    api.openBookingModal   = openBookingModal;
    api.updateCertificate  = updateCertificate;
    api.updateEvaluationDays = updateEvaluationDays;
    api.updateCertificateSummary = updateCertificateSummary;
    api.openCertificatePanel = openCertificatePanel;
    api.closeCertificatePanel = closeCertificatePanel;
    api.certificateData    = certificateData;
    api.updateOtherSpaces  = updateOtherSpaces;
    api.updateSpacesNotice = updateSpacesNotice;
    api.attendanceScope = attendanceScope;
    api.otherSpaceIds      = otherSpaceIds;
    api.pickSpace          = pickSpace;
    api.filterSpaces       = filterSpaces;
    api.mergeConflictChecks = mergeConflictChecks;
    api.setRangeOptions    = setRangeOptions;
    api.searchUsers        = searchUsers;
    api.updateSelectedUsers = updateSelectedUsers;
    api.checkConflicts     = checkConflicts;
    api.createBooking      = createBooking;
    api.updateEnvironmentStatus = updateEnvironmentStatus;
    api.isRange            = isRange;
    api.isWeekly           = isWeekly;
    api.setAllDay          = setAllDay;
    api.setBookingType     = setBookingType;
    api.updateTimeModeHints = updateTimeModeHints;
    api.toggleAudience     = toggleAudience;
    api.selectedAudienceIds = selectedAudienceIds;
    api.updateAudienceSummary = updateAudienceSummary;
    api.filterAudiences    = filterAudiences;
    api.openAudiencePicker = openAudiencePicker;
    api.closeAudiencePicker = closeAudiencePicker;
    api.setSubmitStep      = setSubmitStep;
    api.submitBooking      = submitBooking;
    api.invalidateCheck    = invalidateCheck;
    api.openEditModal      = openEditModal;
    api.moveToDate         = moveToDate;
    api.applyBookingShape  = applyBookingShape;

})(jQuery);
