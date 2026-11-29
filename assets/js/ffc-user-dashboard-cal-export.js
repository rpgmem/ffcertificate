/**
 * FFC User Dashboard — Calendar Export
 *
 * ICS / Google Calendar / Outlook export utilities and the export-button
 * UI dropdown. Used by the appointments and audience-bookings panels.
 *
 * Exposes `FFC.Dashboard.calExport.buildButton(event)` which returns the
 * dropdown HTML for a single event, and self-binds the global click
 * handlers (toggle, ICS download, click-outside-to-close) on parse.
 *
 * @since 6.5.2
 */

(function ($) {
    'use strict';

    var pad2 = FFC.Dashboard.helpers.pad2;

    // Icons come from the plugin's registry (`Core\Icons`, #1826) as
    // `.ffc-icon-*` mask classes in `currentColor`, so each takes the colour of
    // the text beside it and follows the dark theme and the Public Design
    // accent. Google Calendar and Outlook have their own registry drawings in
    // the house style, not brand logos.
    function icon(cls) {
        return '<span class="' + cls + '" aria-hidden="true"></span>';
    }

    var calIcons = {
        google: icon('ffc-icon-cal-google'),
        outlook: icon('ffc-icon-cal-outlook'),
        ics: icon('ffc-icon-download'),
        caret: icon('ffc-icon-chevron-down')
    };

    function parseTime(timeStr) {
        if (!timeStr) return { h: 0, m: 0 };
        var parts = timeStr.split(':');
        return { h: parseInt(parts[0], 10) || 0, m: parseInt(parts[1], 10) || 0 };
    }

    function toIcsDateTime(dateRaw, timeStr) {
        var d = dateRaw.replace(/-/g, '');
        var t = parseTime(timeStr);
        return d + 'T' + pad2(t.h) + pad2(t.m) + '00';
    }

    function toGoogleDateTime(dateRaw, timeStr) { return toIcsDateTime(dateRaw, timeStr); }

    // The site's zone (#2689): a named zone with its VTIMEZONE block, or an
    // offset in seconds for a zone WordPress holds as "+03:00".
    function icsZone() {
        var zone = (window.ffcDashboard && ffcDashboard.icsZone) || {};
        return { tzid: zone.tzid || '', vtimezone: zone.vtimezone || '', offset: parseInt(zone.offset, 10) || 0 };
    }

    // A wall-clock local time in the site's zone, written as UTC.
    function localToUtc(local, offset) {
        var ms = Date.UTC(+local.slice(0, 4), +local.slice(4, 6) - 1, +local.slice(6, 8), +local.slice(9, 11), +local.slice(11, 13), +local.slice(13, 15)) - offset * 1000;
        return new Date(ms).toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
    }

    // A date-time property from its parameter on: `;TZID=Zone:…` or `:…Z`.
    function icsProperty(dateRaw, timeStr) {
        var zone = icsZone();
        var local = toIcsDateTime(dateRaw, timeStr);
        return zone.tzid ? ';TZID=' + zone.tzid + ':' + local : ':' + localToUtc(local, zone.offset);
    }

    // The offset of a named zone at a moment, from the browser's own zone data.
    function zoneOffsetAt(tzid, ms) {
        var parts = {};
        new Intl.DateTimeFormat('en-US', { timeZone: tzid, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
            .formatToParts(new Date(ms))
            .forEach(function (p) { parts[p.type] = p.value; });
        return (Date.UTC(+parts.year, +parts.month - 1, +parts.day, +parts.hour % 24, +parts.minute, +parts.second) - ms) / 1000;
    }

    // UNTIL in UTC, as RFC 5545 asks when DTSTART carries a zone.
    function icsRrule(rrule) {
        var zone = icsZone();
        return rrule.replace(/UNTIL=(\d{8}T\d{6})(?!Z)/, function (m, local) {
            var offset = zone.offset;
            if (zone.tzid) {
                try {
                    var guess = Date.UTC(+local.slice(0, 4), +local.slice(4, 6) - 1, +local.slice(6, 8), +local.slice(9, 11), +local.slice(11, 13), +local.slice(13, 15));
                    offset = zoneOffsetAt(zone.tzid, guess - zoneOffsetAt(zone.tzid, guess) * 1000);
                } catch (e) {
                    offset = 0;
                }
            }
            return 'UNTIL=' + localToUtc(local, offset);
        });
    }

    function toOutlookDateTime(dateRaw, timeStr) {
        var t = parseTime(timeStr);
        return dateRaw + 'T' + pad2(t.h) + ':' + pad2(t.m) + ':00';
    }

    function escapeIcsText(text) {
        if (!text) return '';
        return text.replace(/\\/g, '\\\\').replace(/\r/g, '').replace(/\n/g, '\\n').replace(/,/g, '\\,').replace(/;/g, '\\;');
    }

    function generateICS(event) {
        var domain = window.location.hostname;
        var uid = (event.uid || 'ffc-' + Date.now()) + '@' + domain;
        var dtstamp = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');

        var ics = 'BEGIN:VCALENDAR\r\n';
        ics += 'VERSION:2.0\r\n';
        ics += 'PRODID:-//' + (ffcDashboard.siteName || domain) + '//FFC//PT\r\n';
        ics += 'CALSCALE:GREGORIAN\r\n';
        ics += 'METHOD:PUBLISH\r\n';
        ics += icsZone().vtimezone;
        ics += 'BEGIN:VEVENT\r\n';
        ics += 'UID:' + uid + '\r\n';
        ics += 'DTSTAMP:' + dtstamp + '\r\n';
        ics += 'DTSTART' + icsProperty(event.date, event.startTime) + '\r\n';
        ics += 'DTEND' + icsProperty(event.endDate || event.date, event.endTime) + '\r\n';
        // A daily range repeats until its last day, leaving out the days it skipped.
        if (event.rrule) { ics += 'RRULE:' + icsRrule(event.rrule) + '\r\n'; }
        (event.exdates || []).forEach(function (day) {
            ics += 'EXDATE' + icsProperty(day, event.startTime) + '\r\n';
        });
        ics += 'SUMMARY:' + escapeIcsText(event.summary) + '\r\n';
        if (event.description) { ics += 'DESCRIPTION:' + escapeIcsText(event.description) + '\r\n'; }
        if (event.location) { ics += 'LOCATION:' + escapeIcsText(event.location) + '\r\n'; }
        ics += 'STATUS:CONFIRMED\r\n';
        ics += 'END:VEVENT\r\n';
        ics += 'END:VCALENDAR\r\n';
        return ics;
    }

    function buildGoogleCalendarUrl(event) {
        var dates = toGoogleDateTime(event.date, event.startTime) + '/' + toGoogleDateTime(event.endDate || event.date, event.endTime);
        var params = { action: 'TEMPLATE', text: event.summary, dates: dates, details: event.description || '' };
        if (event.rrule) { params.recur = 'RRULE:' + event.rrule; }
        if (event.location) { params.location = event.location; }
        if (ffcDashboard.wpTimezone) { params.ctz = ffcDashboard.wpTimezone; }
        var queryParts = [];
        for (var key in params) {
            if (params.hasOwnProperty(key)) { queryParts.push(encodeURIComponent(key) + '=' + encodeURIComponent(params[key])); }
        }
        return 'https://calendar.google.com/calendar/render?' + queryParts.join('&');
    }

    function buildOutlookUrl(event) {
        var params = { rru: 'addevent', subject: event.summary, startdt: toOutlookDateTime(event.date, event.startTime), enddt: toOutlookDateTime(event.endDate || event.date, event.endTime), body: event.description || '', path: '/calendar/action/compose' };
        if (event.location) { params.location = event.location; }
        var queryParts = [];
        for (var key in params) {
            if (params.hasOwnProperty(key)) { queryParts.push(encodeURIComponent(key) + '=' + encodeURIComponent(params[key])); }
        }
        return 'https://outlook.live.com/calendar/0/deeplink/compose?' + queryParts.join('&');
    }

    function downloadIcsFile(event) {
        var icsContent = generateICS(event);
        var blob = new Blob([icsContent], { type: 'text/calendar;charset=utf-8' });
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = (event.summary || 'event').replace(/[^a-zA-Z0-9À-ɏ]/g, '_').substring(0, 50) + '.ics';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    }

    function buildButton(event) {
        var googleUrl = buildGoogleCalendarUrl(event);
        var outlookUrl = buildOutlookUrl(event);
        var eventJson = JSON.stringify(event).replace(/'/g, '&#39;').replace(/"/g, '&quot;');

        var html = '<div class="ffc-cal-export-wrap">';
        // A family button written by hand (#1874): the caret after the label
        // is a child, which FFC.button() cannot hold; the icon is its class.
        html += '<button type="button" class="ffc-btn ffc-btn-neutral ffc-icon-calendar ffc-cal-export-btn">';
        html += (ffcDashboard.strings.exportToCalendar || 'Export to Calendar');
        html += calIcons.caret + '</button>';
        html += '<div class="ffc-cal-export-dropdown">';
        html += '<a href="' + googleUrl + '" target="_blank" rel="noopener noreferrer">' + calIcons.google + 'Google Calendar</a>';
        html += '<a href="' + outlookUrl + '" target="_blank" rel="noopener noreferrer">' + calIcons.outlook + 'Outlook</a>';
        html += '<a href="#" class="ffc-cal-export-ics" data-event="' + eventJson + '">' + calIcons.ics + (ffcDashboard.strings.otherIcs || 'Other (.ics)') + '</a>';
        html += '</div></div>';
        return html;
    }

    FFC.Dashboard.calExport = { buildButton: buildButton };

    // Self-bind at parse time. $(document).on(...) registers delegated handlers
    // that don't require the DOM to exist yet, so this is safe regardless of
    // when (relative to DOMContentLoaded) this file parses.
    $(document).on('click', '.ffc-cal-export-btn', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $dropdown = $(this).siblings('.ffc-cal-export-dropdown');
        $('.ffc-cal-export-dropdown.is-open').not($dropdown).removeClass('is-open');
        $dropdown.toggleClass('is-open');
        if ($dropdown.hasClass('is-open')) {
            place($dropdown, this);
        }
    });

    /**
     * Put an open menu under its button, right edges aligned, or above it
     * when the screen has no room below. The menu is fixed so no table
     * clips it, which makes its position a run-time value.
     *
     * @param {jQuery} $dropdown The open menu.
     * @param {Element} button   The button that opened it.
     */
    function place($dropdown, button) {
        var rect = button.getBoundingClientRect();
        var gap = 4;
        var height = $dropdown.outerHeight();
        var top = rect.bottom + height + gap > window.innerHeight && rect.top - height - gap >= 0
            ? rect.top - height - gap
            : rect.bottom + gap;
        var left = Math.max(gap, rect.right - $dropdown.outerWidth());
        $dropdown.css({ top: top + 'px', left: left + 'px' });
    }

    // A fixed menu does not follow its button, so scrolling or resizing closes it.
    window.addEventListener('scroll', function () { $('.ffc-cal-export-dropdown.is-open').removeClass('is-open'); }, true);
    $(window).on('resize', function () { $('.ffc-cal-export-dropdown.is-open').removeClass('is-open'); });
    $(document).on('click', '.ffc-cal-export-ics', function (e) {
        e.preventDefault();
        var eventData = $(this).data('event');
        if (eventData) downloadIcsFile(eventData);
        $(this).closest('.ffc-cal-export-dropdown').removeClass('is-open');
    });
    $(document).on('click', function () { $('.ffc-cal-export-dropdown.is-open').removeClass('is-open'); });
    $(document).on('click', '.ffc-cal-export-dropdown', function (e) { e.stopPropagation(); });

})(jQuery);
