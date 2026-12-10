/**
 * Calendar screen of the installable app (#2781).
 *
 * Reads the dashboard's `user/appointments` and `user/audience-bookings`
 * routes and draws them with Site PWA's screen components (#3221): the next
 * booking as the highlight, the rest by month, soonest first, and what
 * already took place folded away by year, newest first. Each keeps its next
 * step inline (the presence code for an event, the post-event form, the
 * appointment receipt). The Book view lists the calendars by kind.
 *
 * @since 7.0.0
 */
(function (root) {
    'use strict';

    function format(text) {
        var args = Array.prototype.slice.call(arguments, 1);
        var next = 0;
        return String(text).replace(/%[sd]/g, function () {
            var value = args[next++];
            return undefined === value ? '' : String(value);
        });
    }

    /**
     * An element with a class and text.
     *
     * @param {string} tag       Tag.
     * @param {string} className Class.
     * @param {string} [text]    Text.
     * @return {HTMLElement}
     */
    function withClass(tag, className, text) {
        var node = root.document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (undefined !== text) {
            node.textContent = text;
        }
        return node;
    }

    /**
     * The local calendar date of a 'Y-m-d' string, never shifted by a
     * timezone: these are wall-clock dates.
     *
     * @param {string} ymd Date.
     * @return {Date|null}
     */
    function wallDate(ymd) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(ymd || ''));
        return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : null;
    }

    /**
     * One shape for both kinds of booking.
     *
     * @param {Object} row  Route row.
     * @param {string} kind `appointment` or `audience`.
     * @return {Object|null}
     */
    function normalise(row, kind) {
        if ('cancelled' === row.status) {
            return null;
        }
        if ('certificate' === kind) {
            // A certificate form a terminal reads (#2893): one day, issued on
            // the spot from the presence QR.
            return {
                kind: kind,
                date: String(row.date || ''),
                last: String(row.date || ''),
                title: row.title || '',
                when: row.when || '',
                // Issued, recorded but waiting on profile data, or still open.
                status: row.issued ? 'issued' : (row.awaiting ? 'awaiting' : 'open'),
                past: false,
                receipt: '',
                attendance: null,
                form: null,
                ticket: !!row.ticket,
                consent: row.consent || '',
                terms: row.terms || ''
            };
        }
        if ('appointment' === kind) {
            return {
                kind: kind,
                date: String(row.appointment_date_raw || ''),
                last: String(row.appointment_date_raw || ''),
                title: [row.calendar_title, row.session_name].filter(Boolean).join(' — '),
                when: [row.start_time && row.end_time ? row.start_time + ' – ' + row.end_time : row.start_time].filter(Boolean).join(''),
                status: row.status,
                past: !!row.is_past,
                receipt: row.receipt_url || '',
                calendar: row.calendar_url || '',
                attendance: null,
                form: null
            };
        }
        return {
            kind: kind,
            date: String(row.booking_date_raw || ''),
            last: String(row.last_date_raw || row.booking_date_raw || ''),
            title: row.description || row.schedule_name || row.environment_name || '',
            when: [row.time_label, row.environment_name].filter(Boolean).join(' · '),
            status: row.status,
            past: !!row.is_past,
            receipt: '',
            calendar: row.calendar_url || '',
            attendance: row.attendance || null,
            form: row.post_event && row.post_event.url ? row.post_event : null
        };
    }

    /**
     * Consecutive runs of items that share a key, in the items' order.
     *
     * @param {Object[]} items Items, already sorted.
     * @param {Function} keyOf The key of an item.
     * @return {{key: string, items: Object[]}[]}
     */
    function groups(items, keyOf) {
        var out = [];
        items.forEach(function (item) {
            var key = keyOf(item);
            var last = out[out.length - 1];
            if (last && last.key === key) {
                last.items.push(item);
            } else {
                out.push({ key: key, items: [item] });
            }
        });
        return out;
    }

    function byDate(a, b) {
        var left = a.date + ' ' + (a.when || '');
        var right = b.date + ' ' + (b.when || '');
        return left < right ? -1 : (left > right ? 1 : 0);
    }

    function Screen(node, config, deps) {
        this.node = node;
        this.config = config;
        this.fetch = deps.fetch;
        this.presenceUrl = deps.presenceUrl;
        this.certificatesUrl = deps.certificatesUrl;
        this.items = [];
    }

    Screen.prototype.part = function (name) {
        return this.node.querySelector('[data-ffc-app-part="' + name + '"]');
    };

    Screen.prototype.say = function (text) {
        var status = this.part('status');
        if (status) {
            status.textContent = text || '';
        }
    };

    Screen.prototype.view = function (name) {
        Array.prototype.forEach.call(this.node.querySelectorAll('[data-ffc-app-view]'), function (tab) {
            tab.setAttribute('aria-selected', tab.getAttribute('data-ffc-app-view') === name ? 'true' : 'false');
        });
        Array.prototype.forEach.call(this.node.querySelectorAll('[data-ffc-app-panel]'), function (panel) {
            panel.hidden = panel.getAttribute('data-ffc-app-panel') !== name;
        });
    };

    Screen.prototype.get = function (url) {
        var self = this;
        return Promise.resolve().then(function () {
            return self.fetch(url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': self.config.nonce } });
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('request failed');
            }
            return response.json();
        });
    };

    Screen.prototype.start = function () {
        var self = this;
        var strings = self.config.strings;
        Array.prototype.forEach.call(self.node.querySelectorAll('[data-ffc-app-view]'), function (tab) {
            tab.addEventListener('click', function () {
                self.view(tab.getAttribute('data-ffc-app-view'));
            });
        });
        // The empty state's Book a time opens the Book tab.
        Array.prototype.forEach.call(self.node.querySelectorAll('[data-ffc-app-open]'), function (button) {
            button.addEventListener('click', function () {
                self.view(button.getAttribute('data-ffc-app-open'));
            });
        });
        self.drawBook();
        self.say(strings.loading);
        var routes = self.config.routes || {};
        var loads = [];
        if (routes.appointments) {
            loads.push(self.get(routes.appointments).then(function (data) {
                return (data && data.appointments || []).map(function (row) { return normalise(row, 'appointment'); });
            }));
        }
        if (routes.audience) {
            loads.push(self.get(routes.audience).then(function (data) {
                return (data && data.bookings || []).map(function (row) { return normalise(row, 'audience'); });
            }));
        }
        loads.push(Promise.resolve((self.config.forms || []).map(function (row) { return normalise(row, 'certificate'); })));
        return Promise.all(loads).then(function (lists) {
            self.items = [].concat.apply([], lists).filter(Boolean);
            self.say('');
            self.draw();
        }).catch(function () {
            self.say(strings.failed);
        });
    };

    /**
     * The day after today, as 'Y-m-d'.
     *
     * @return {string}
     */
    Screen.prototype.tomorrow = function () {
        var date = wallDate(this.config.today);
        if (!date) {
            return '';
        }
        date.setDate(date.getDate() + 1);
        return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
    };

    Screen.prototype.isToday = function (item) {
        return item.date <= this.config.today && this.config.today <= item.last;
    };

    Screen.prototype.draw = function () {
        var list = this.part('list');
        var pastList = this.part('past-list');
        var past = this.part('past');
        if (!list || !pastList || !past) {
            return;
        }
        var self = this;
        var dates = this.config.dates || {};
        var months = dates.months || [];
        var year = (wallDate(this.config.today) || new Date()).getFullYear();
        list.textContent = '';
        pastList.textContent = '';

        var upcoming = this.items.filter(function (item) { return !item.past; }).sort(byDate);
        var held = this.items.filter(function (item) { return item.past; }).sort(function (a, b) { return byDate(b, a); });

        // The soonest booking is the highlight; the rest go by month, a
        // later year's month naming its year.
        var hero = this.part('next');
        if (hero) {
            hero.textContent = '';
            hero.hidden = !upcoming.length;
            if (upcoming.length) {
                this.hero(hero, upcoming[0]);
            }
        }
        groups(upcoming.slice(1), function (item) { return item.date.slice(0, 7); }).forEach(function (group) {
            var date = wallDate(group.key + '-01');
            var label = date ? (months[date.getMonth()] || '') + (date.getFullYear() === year ? '' : ' ' + date.getFullYear()) : '';
            list.appendChild(self.group(label, group.items, false, 'h2'));
        });

        var empty = this.part('empty');
        if (empty) {
            empty.hidden = !!upcoming.length;
        }
        var emptyBook = this.part('empty-book');
        if (emptyBook) {
            emptyBook.hidden = !(this.config.book || []).length;
        }

        // What took place goes by year, newest first.
        groups(held, function (item) { return item.date.slice(0, 4); }).forEach(function (group) {
            pastList.appendChild(self.group(group.key, group.items, true, 'h3'));
        });
        past.hidden = !held.length;
        var count = this.part('past-count');
        if (count) {
            count.textContent = String(held.length);
        }
    };

    Screen.prototype.group = function (label, items, done, tag) {
        var self = this;
        var section = withClass('section', 'ffc-app-agenda-group');
        section.appendChild(withClass(tag, 'site-pwa-label', label));
        var rows = withClass('ul', 'site-pwa-rows');
        items.forEach(function (item) { rows.appendChild(self.row(item, done)); });
        section.appendChild(rows);
        return section;
    };

    Screen.prototype.datebox = function (item, muted) {
        var months = (this.config.dates && this.config.dates.monthsShort) || [];
        var date = wallDate(item.date);
        var box = withClass('span', muted ? 'site-pwa-datebox site-pwa-datebox-muted' : 'site-pwa-datebox');
        box.appendChild(withClass('span', 'site-pwa-datebox-day', date ? String(date.getDate()) : ''));
        box.appendChild(withClass('span', 'site-pwa-datebox-month', date ? String(months[date.getMonth()] || '') : ''));
        return box;
    };

    /**
     * A booking's state in words, with the tone that repeats it; null for
     * one already held, whose attendance the Certificates screen shows.
     *
     * @param {Object} item Booking.
     * @return {{text: string, tone: string}|null}
     */
    Screen.prototype.state = function (item) {
        var strings = this.config.strings;
        if ('certificate' === item.kind) {
            if ('issued' === item.status) {
                return { text: strings.issued, tone: 'positive' };
            }
            return 'awaiting' === item.status
                ? { text: strings.toComplete, tone: 'warning' }
                : { text: strings.onTheSpot, tone: 'accent' };
        }
        if (item.past) {
            return null;
        }
        if ('pending' === item.status) {
            return { text: strings.pending, tone: 'warning' };
        }
        if (this.isToday(item)) {
            return { text: strings.today, tone: 'accent' };
        }
        return { text: 'audience' === item.kind ? strings.enrolled : strings.confirmed, tone: 'positive' };
    };

    Screen.prototype.status = function (state) {
        return withClass('span', 'site-pwa-status site-pwa-status-' + state.tone, state.text);
    };

    Screen.prototype.details = function (body, item) {
        body.appendChild(withClass('span', 'site-pwa-row-title', item.title));
        if (item.when) {
            body.appendChild(withClass('span', 'site-pwa-row-line', item.when));
        }
    };

    /**
     * What a certificate form's booking says before its button: how to get
     * the certificate, the ticket and the consent (#2893, #2901).
     *
     * @param {Object} item Booking.
     * @return {HTMLElement[]}
     */
    Screen.prototype.notes = function (item) {
        var strings = this.config.strings;
        var out = [];
        if ('certificate' !== item.kind) {
            return out;
        }
        if ('awaiting' === item.status) {
            out.push(withClass('p', 'ffc-app-agenda-note ffc-icon-edit', strings.recorded));
        }
        if ('open' === item.status) {
            out.push(withClass('p', 'ffc-app-agenda-note ffc-icon-info', strings.howTo));
            if (item.ticket) {
                out.push(withClass('p', 'ffc-app-agenda-note ffc-icon-ticket', strings.ticket));
            }
            if (item.consent) {
                var consent = withClass('p', 'ffc-app-agenda-note ffc-icon-shield', format(strings.consent, item.consent));
                if (item.terms) {
                    consent.appendChild(root.document.createTextNode(' '));
                    var terms = withClass('a', 'ffc-app-agenda-terms', strings.terms);
                    terms.href = item.terms;
                    consent.appendChild(terms);
                }
                out.push(consent);
            }
        }
        return out;
    };

    /**
     * The next steps of a booking, most pressing first.
     *
     * @param {Object} item Booking.
     * @return {{text: string, href: string, icon: string}[]}
     */
    Screen.prototype.actions = function (item) {
        var strings = this.config.strings;
        var out = [];
        if ('certificate' === item.kind && 'open' === item.status && this.config.presence && this.presenceUrl) {
            out.push({ text: strings.showQr, href: this.presenceUrl, icon: 'qr' });
        }
        // A reading already taken leads to Certificates: what is missing is
        // filled there, and the issued certificate is downloaded there.
        if ('certificate' === item.kind && 'open' !== item.status && this.certificatesUrl) {
            out.push('awaiting' === item.status
                ? { text: strings.completeIn, href: this.certificatesUrl, icon: 'edit' }
                : { text: strings.viewIn, href: this.certificatesUrl, icon: 'file' });
        }
        if ('audience' === item.kind && !item.past && this.config.presence && this.presenceUrl) {
            out.push({ text: strings.presence, href: this.presenceUrl, icon: 'qr' });
        }
        if (item.form) {
            out.push({ text: format(strings.form, item.form.closes_label || ''), href: item.form.url, icon: 'edit' });
        }
        // The server sends the link only for what is still ahead (#3160).
        if (item.calendar && !item.past) {
            out.push({ text: strings.toCalendar, href: item.calendar, icon: 'calendar' });
        }
        if (item.receipt && !item.past) {
            out.push({ text: strings.receipt, href: item.receipt, icon: 'file' });
        }
        return out;
    };

    Screen.prototype.hero = function (hero, item) {
        var strings = this.config.strings;
        var head = withClass('div', 'site-pwa-hero-head');
        head.appendChild(withClass('span', '', strings.next));
        var when = this.isToday(item) ? strings.today : (item.date === this.tomorrow() ? strings.tomorrow : '');
        var state = when ? { text: when, tone: 'accent' } : this.state(item);
        if (state) {
            head.appendChild(this.status(state));
        }
        hero.appendChild(head);

        var main = withClass('div', 'ffc-app-agenda-hero-main');
        main.appendChild(this.datebox(item, false));
        var body = withClass('div', 'site-pwa-row-body');
        this.details(body, item);
        main.appendChild(body);
        hero.appendChild(main);
        this.notes(item).forEach(function (note) { hero.appendChild(note); });

        var actions = this.actions(item);
        if (actions.length) {
            var bar = withClass('div', 'site-pwa-actions');
            actions.forEach(function (action, index) {
                var link = withClass('a', 'site-pwa-button' + (index ? ' site-pwa-button-neutral' : '') + ' ffc-icon-' + action.icon, action.text);
                link.href = action.href;
                bar.appendChild(link);
            });
            hero.appendChild(bar);
        }
    };

    Screen.prototype.row = function (item, done) {
        var li = root.document.createElement('li');
        var row = withClass('div', done ? 'site-pwa-row site-pwa-row-done' : 'site-pwa-row');
        row.appendChild(this.datebox(item, done));
        var body = withClass('div', 'site-pwa-row-body');
        this.details(body, item);
        this.notes(item).forEach(function (note) { body.appendChild(note); });
        var actions = this.actions(item);
        if (actions.length) {
            var bar = withClass('p', 'ffc-app-agenda-actions');
            actions.forEach(function (action) {
                var link = withClass('a', 'ffc-app-agenda-action ffc-icon-' + action.icon, action.text);
                link.href = action.href;
                bar.appendChild(link);
            });
            body.appendChild(bar);
        }
        row.appendChild(body);
        var state = this.state(item);
        if (state) {
            row.appendChild(this.status(state));
        }
        li.appendChild(row);
        return li;
    };

    /**
     * When a personal calendar is next free: the time today, else the short
     * weekday and date with the time.
     *
     * @param {{date: string, time: string}} next Next free slot.
     * @return {string}
     */
    Screen.prototype.nextFree = function (next) {
        var strings = this.config.strings;
        var dates = this.config.dates || {};
        if (next.date === this.config.today) {
            return format(strings.todayAt, next.time);
        }
        var date = wallDate(next.date);
        if (!date) {
            return next.time;
        }
        return [(dates.weekdaysShort || [])[date.getDay()] || '', String(date.getDate()), (dates.monthsShort || [])[date.getMonth()] || ''].filter(Boolean).join(' ') + ', ' + next.time;
    };

    Screen.prototype.drawBook = function () {
        var list = this.part('book');
        if (!list) {
            return;
        }
        var self = this;
        var strings = this.config.strings;
        var book = this.config.book || [];
        list.textContent = '';
        var count = this.part('book-count');
        if (count) {
            count.textContent = String(book.length);
            count.hidden = !book.length;
        }
        if (!book.length) {
            list.appendChild(withClass('p', 'ffc-app-agenda-intro', strings.noBook));
            return;
        }
        [
            { kind: 'appointment', label: strings.personal, icon: 'clock' },
            { kind: 'audience', label: strings.rooms, icon: 'users' }
        ].forEach(function (section) {
            var calendars = book.filter(function (calendar) { return (calendar.kind || 'appointment') === section.kind; });
            if (!calendars.length) {
                return;
            }
            var group = withClass('section', 'ffc-app-agenda-group');
            group.appendChild(withClass('h2', 'site-pwa-label', section.label));
            var rows = withClass('ul', 'site-pwa-rows');
            calendars.forEach(function (calendar) {
                var li = root.document.createElement('li');
                var link = withClass('a', 'site-pwa-row');
                link.href = calendar.url;
                var tile = withClass('span', 'site-pwa-row-tile ffc-icon-' + section.icon);
                tile.setAttribute('aria-hidden', 'true');
                link.appendChild(tile);
                var body = withClass('span', 'site-pwa-row-body');
                body.appendChild(withClass('span', 'site-pwa-row-title', calendar.title));
                var line = 'audience' === section.kind
                    ? strings.groups
                    : (calendar.next ? format(strings.nextFree, self.nextFree(calendar.next)) : format(strings.noneFree, self.config.nextDays || ''));
                body.appendChild(withClass('span', 'site-pwa-row-line', line));
                link.appendChild(body);
                var arrow = withClass('span', 'ffc-app-agenda-chevron ffc-icon-chevron-right');
                arrow.setAttribute('aria-hidden', 'true');
                link.appendChild(arrow);
                li.appendChild(link);
                rows.appendChild(li);
            });
            group.appendChild(rows);
            list.appendChild(group);
        });
    };

    /**
     * Start every Calendar screen on the page.
     *
     * @param {Object} [deps] Test seams: fetch, presenceUrl, certificatesUrl.
     * @return {Screen[]}
     */
    function boot(deps) {
        var config = root.ffcAppAgenda;
        if (!config) {
            return [];
        }
        deps = deps || {};
        var options = {
            fetch: deps.fetch || root.fetch.bind(root),
            // The app opens a screen at …/s/<id>/, so the Presence screen
            // sits beside this one; nothing here needs the app's prefix.
            presenceUrl: undefined !== deps.presenceUrl ? deps.presenceUrl : new root.URL('../presence/', root.location.href).href,
            certificatesUrl: undefined !== deps.certificatesUrl ? deps.certificatesUrl : new root.URL('../certificates/', root.location.href).href
        };
        return Array.prototype.map.call(root.document.querySelectorAll('[data-ffc-app-agenda]'), function (node) {
            var screen = new Screen(node, config, options);
            screen.start();
            return screen;
        });
    }

    root.FFC = root.FFC || {};
    root.FFC.AppAgenda = { boot: boot, wallDate: wallDate };

    if ('loading' === root.document.readyState) {
        root.document.addEventListener('DOMContentLoaded', function () { boot(); });
    } else {
        boot();
    }
}(window));
