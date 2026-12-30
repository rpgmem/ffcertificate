/**
 * FFC Audience Calendar — day modal, day bookings list, cancel.
 *
 * Reads shared state/helpers from window.FFC.Audience (ffc-audience.js) and
 * registers the day-bookings methods back on the namespace.
 *
 * @since 4.5.0 (split out of ffc-audience.js)
 * @package FreeFormCertificate\Audience
 */

(function($) {
    'use strict';

    var api   = window.FFC.Audience;
    var state = api.state;
    var parseDate                   = api.parseDate;
    var trapFocus                   = api.trapFocus;
    var getEnvironmentColor         = api.getEnvironmentColor;
    var formatTime                  = api.formatTime;
    var timesOn                     = api.timesOn;
    var escapeHtml                  = api.escapeHtml;
    var getEnvironmentLabelForBooking = api.getEnvironmentLabelForBooking;
    var collapseParentAudiences     = api.collapseParentAudiences;
    var buildParentNameMap          = api.buildParentNameMap;
    var formatAudienceName          = api.formatAudienceName;

    /**
     * Open day detail modal
     */
    function openDayModal(date) {
        var $modal = $('#ffc-day-modal');
        var dateObj = parseDate(date);
        var dateDisplay = dateObj.toLocaleDateString(ffcAudience.locale, {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });

        state._triggerElement = document.activeElement;
        $modal.find('.ffc-day-modal-title').text(dateDisplay);
        $modal.data('date', date);
        // A result said for another day does not stay (#2534).
        $('#ffc-day-status').empty();
        $modal.show();
        $modal.find('.ffc-modal-close').focus();
        trapFocus($modal);

        // Load bookings
        loadDayBookings(date);
    }

    /**
     * Load bookings for a specific day
     */
    function loadDayBookings(date) {
        var $container = $('#ffc-day-bookings');
        var allBookings = state.bookings[date] || [];
        var showCancelled = $('#ffc-show-cancelled').is(':checked');

        // Filter bookings based on show cancelled option
        var bookings = allBookings.filter(function(b) {
            if (showCancelled) {
                return true;
            }
            return b.status === 'active';
        });

        if (bookings.length === 0) {
            var message = ffcAudience.strings.noBookings;
            if (!showCancelled && allBookings.length > 0) {
                message = ffcAudience.strings.noActiveBookings || 'No active bookings for this day.';
            }
            $container.html('<p class="ffc-no-bookings">' + message + '</p>');
            return;
        }

        var html = '';
        bookings.sort(function(a, b) {
            return timesOn(a, date).start_time.localeCompare(timesOn(b, date).start_time);
        });

        bookings.forEach(function(booking) {
            var classes = ['ffc-booking-item'];
            if (booking.status === 'cancelled') {
                classes.push('ffc-booking-cancelled');
            }

            var envColor = getEnvironmentColor(booking.environment_id);
            html += '<div class="' + classes.join(' ') + '" style="border-left: 4px solid ' + escapeHtml(envColor) + ';">';
            if (parseInt(booking.is_all_day)) {
                html += '<div class="ffc-booking-time ffc-all-day">' + ((ffcAudience.strings || {}).allDay || 'All Day') + '</div>';
            } else {
                var times = timesOn(booking, date);
                html += '<div class="ffc-booking-time">' + formatTime(times.start_time) + ' - ' + formatTime(times.end_time) + '</div>';
            }
            html += '<div class="ffc-booking-description">' + escapeHtml(booking.description) + '</div>';

            html += '<div class="ffc-booking-meta">';
            html += '<span><strong>' + escapeHtml(getEnvironmentLabelForBooking(booking) + ':') + '</strong> ' + escapeHtml(booking.environment_name) + '</span>';
            if (booking.status === 'cancelled') {
                html += ' <span class="ffc-status-cancelled">(' + (ffcAudience.strings.cancelled || 'Cancelled') + ')</span>';
            }
            html += '</div>';

            // An event in several spaces says where else it takes place (#3348).
            var group = booking.group_spaces || [];
            if (group.length > 1) {
                var others = group.filter(function(member) {
                    return parseInt(member.id, 10) !== parseInt(booking.id, 10);
                }).map(function(member) { return member.environment_name; });
                html += '<div class="ffc-booking-group ffc-icon-calendar">'
                    + escapeHtml(String(ffcAudience.strings.eventInSpaces || 'Event in %d spaces').replace('%d', group.length))
                    + ' · ' + escapeHtml(String(ffcAudience.strings.alsoIn || 'also in %s').replace('%s', others.join(', ')))
                    + '</div>';
            }

            if (booking.audiences && booking.audiences.length > 0) {
                var displayAudiences = collapseParentAudiences(booking.audiences);
                var pMap = buildParentNameMap();
                html += '<div class="ffc-booking-audiences">';
                displayAudiences.forEach(function(audience) {
                    html += '<span class="ffc-audience-tag" style="background-color: ' + escapeHtml(audience.color) + '">' + escapeHtml(formatAudienceName(audience, pMap)) + '</span>';
                });
                html += '</div>';
            }

            // Both actions follow the rule the cancel route applies (#2691).
            if (booking.status === 'active' && state.config.canBook && booking.can_cancel) {
                html += '<div class="ffc-booking-actions">';
                // Who may cancel may edit or move (#2243).
                html += FFC.buttonHtml({
                    label: ffcAudience.strings.edit || 'Edit',
                    category: 'neutral',
                    icon: 'edit',
                    className: 'ffc-edit-booking',
                    attrs: { 'data-id': booking.id }
                });
                html += FFC.buttonHtml({
                    label: ffcAudience.strings.cancel,
                    category: 'danger',
                    icon: 'cross',
                    className: 'ffc-cancel-booking',
                    attrs: {
                        'data-id': booking.id,
                        'data-days': (booking.days || []).length,
                        'data-series': parseInt(booking.series_id, 10) > 0 ? '1' : '',
                        'data-spaces': group.length > 1 ? group.length : '',
                        'data-date-label': booking.date_label || booking.booking_date
                    }
                });
                html += '</div>';
            }

            html += '</div>';
        });

        $container.html(html);

        // Bind cancel handlers
        $container.find('.ffc-cancel-booking').on('click', function() {
            cancelBooking($(this), date);
        });

        // Edit opens the booking dialog on the booking (#2243).
        $container.find('.ffc-edit-booking').on('click', function() {
            var id = parseInt($(this).attr('data-id'), 10);
            var booking = bookings.filter(function(b) { return parseInt(b.id, 10) === id; })[0];
            if (booking) {
                $('#ffc-day-modal').hide();
                api.openEditModal(booking);
            }
        });
    }

    /**
     * Cancel booking. The person confirms what is cancelled first: a range is
     * cancelled whole, so the dialog names every day of it.
     */
    function cancelBooking($button, date) {
        var bookingId = $button.data('id');

        FFC.confirmRangeCancel({
            count: $button.attr('data-days'),
            label: $button.attr('data-date-label'),
            series: $button.attr('data-series') === '1',
            spaces: $button.attr('data-spaces'),
            strings: ffcAudience.strings.cancelConfirm,
            // The reason is asked in the same dialog (#2534).
            // The server refuses a shorter reason (#2691).
            reasonField: { label: ffcAudience.strings.cancelReasonLabel || 'Cancel Reason', min: parseInt(ffcAudience.cancelReasonMin, 10) || 5 }
        }).then(function(agreed) {
            if (!agreed) {
                return;
            }
            // A date of a weekly series may take the later dates with it (#2243).
            var scope = agreed.choice === 'following' ? 'following' : 'this';
            // And an event in several spaces may take every space (#3348).
            var spaces = agreed.choices && agreed.choices.spaces === 'all' ? 'all' : 'this';

            FFC.rest(ffcAudience.restUrl + 'bookings/' + bookingId, {
                method: 'DELETE',
                data: { reason: agreed.reason, scope: scope, spaces: spaces },
                nonce: ffcAudience.nonce
            })
                .then(function(response) {
                    if (response && response.success) {
                        api.renderCalendar();
                        loadDayBookings(date);
                        api.announce('#ffc-day-status', 'success', response.cancelled ? response.message : ffcAudience.strings.bookingCancelled);
                    } else {
                        api.announce('#ffc-day-status', 'danger', (response && response.message) || ffcAudience.strings.error);
                    }
                })
                .catch(function(err) {
                    var body = err && err.xhr && err.xhr.responseJSON;
                    api.announce('#ffc-day-status', 'danger', (body && body.message) || ffcAudience.strings.error);
                });
        });
    }

    api.openDayModal   = openDayModal;
    api.loadDayBookings = loadDayBookings;

})(jQuery);
