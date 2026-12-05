/**
 * Check-in terminal page (#2744, #2745).
 *
 * Unpaired, it rests on "This terminal is not paired" (#2900). An operator
 * taps the lock and holds their operator QR code to the reader, then pairs
 * the terminal there, by event or by place (a GPS location it then follows).
 * The terminal sends an id it generated for itself once, and keeps the token
 * the site returns.
 *
 * Once paired, the reader types each presence code into the reading field
 * and the site answers with the result (#2745), which the page writes into
 * a status region (recorded) or an alert region (refused) and clears a few
 * seconds later. An operator code opens the operator menu instead, which
 * locks again after two minutes unused.
 *
 * Offline, the page checks the code itself with `FFC.PresenceVerifier`, the
 * site's keys from the pairing and the revocation list it refreshes every
 * ten minutes, and keeps the reading in a queue with the moment it read it.
 * The queue is sent every 30 seconds, when the connection returns, and from
 * the operator menu; the site checks every reading again as of its own
 * moment, so the queue decides nothing on its own.
 *
 * Exposes window.FFC.Terminal; the pure helpers are there for the tests.
 */
(function (root) {
    'use strict';

    var DEVICE_KEY = 'ffcTerminalDevice';
    var STATE_KEY = 'ffcTerminal';
    var NEXT_TOKEN_HEADER = 'X-FFC-Terminal-Token-Next';
    var LOCK_KEY = 'ffcTerminalLock';
    var ID_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    var OPERATOR_PREFIX = 'FFO1';
    var RESULT_MS = 5000;
    var UNLOCK_MS = 30000;
    var MENU_MS = 120000;
    // A ticket typed before the QR is kept this long (#2893).
    var TICKET_MS = 60000;
    var EXPIRY_CHECK_MS = 30000;
    var QUEUE_KEY = 'ffcTerminalQueue';
    var REVOKED_KEY = 'ffcTerminalRevoked';
    /** How far the site's clock is from the terminal's, in milliseconds (#2797). */
    var CLOCK_KEY = 'ffcTerminalClock';
    /** A clock gap not worth correcting, in milliseconds. */
    var CLOCK_NOISE = 1000;
    // The header that names the shell the site serves now (#3001).
    var SHELL_HEADER = 'X-FFC-Terminal-Shell';
    // The screens a terminal may reload on: nothing is being read, shown
    // or edited on them.
    var QUIET_SCREENS = ['ready', 'between', 'idle', 'unpaired', 'paused'];
    // How long a terminal must go without a reading or a touch before it
    // reloads for a release: people arrive in waves, and a reload during
    // one would lose the reading of whoever is in front of it.
    var IDLE_RELOAD_MS = 15 * 60 * 1000;
    // How often a terminal waiting to reload checks whether it may.
    var RELOAD_CHECK_MS = 60 * 1000;
    // The daily fallback: once a terminal has run this long, it reloads in
    // the small hours when idle, in case no answer reached it.
    var DAILY_RELOAD_AFTER_MS = 20 * 3600 * 1000;
    var DAILY_RELOAD_HOUR = 3;
    var DAILY_CHECK_MS = 10 * 60 * 1000;
    /** A clock gap the operator menu reports: the code's tolerance, in milliseconds. */
    var CLOCK_WARN = 15000;
    var SYNC_MS = 30000;
    var REVOCATIONS_MS = 600000;
    var SYNC_BATCH = 50;
    var QUEUE_MAX = 2000;
    var CAMERA_SCAN_MS = 250;
    var CAMERA_REPEAT_MS = 5000;
    // A camera left reading for hours heats a tablet and can hang it
    // (#2838): on the reading screen it rests after this long without a
    // code, until someone taps Use the camera. A connected reader keeps
    // working while it rests.
    var CAMERA_IDLE_MS = 60000;
    // How long the captured frame stays on screen, with the flash, before
    // the code is handled (#2786): long enough to be seen as a capture.
    var CAPTURE_MS = 450;
    // The screens whose code the camera reads, each with its own place for
    // the viewfinder (#2786).
    var CAMERA_SCREENS = ['ready', 'unlock'];
    // The sign-up code screen goes back to reading after this long (#2968).
    var JOIN_MS = 60000;

    /**
     * A storage that may refuse: a private window or blocked site data.
     *
     * @param {Storage|null} storage Storage.
     * @return {{get: function(string): string|null, set: function(string, string): boolean, remove: function(string): void}}
     */
    function safeStorage(storage) {
        return {
            get: function (key) {
                try {
                    return storage ? storage.getItem(key) : null;
                } catch (e) {
                    return null;
                }
            },
            set: function (key, value) {
                try {
                    storage.setItem(key, value);
                    return storage.getItem(key) === value;
                } catch (e) {
                    return false;
                }
            },
            remove: function (key) {
                try {
                    storage.removeItem(key);
                } catch (e) {
                    // Nothing to remove from a storage that refuses.
                }
            }
        };
    }

    /**
     * A random device id the site keys its lockout on.
     *
     * @param {Crypto} crypto WebCrypto.
     * @return {string} 32 characters of [A-Za-z0-9_-].
     */
    function newDeviceId(crypto) {
        var bytes = new Uint8Array(32);
        crypto.getRandomValues(bytes);
        var out = '';
        for (var i = 0; i < bytes.length; i++) {
            out += ID_ALPHABET[bytes[i] & 63];
        }
        return out;
    }

    /**
     * The key a queue names a target by (#2890), as the site writes it
     * (`TerminalTargetKey`): an audience booking is its bare id, which is
     * what every queue held before; any other target is `type:id`.
     *
     * @param {string} type Attendance target type.
     * @param {number} id   Id within the type.
     * @return {number|string}
     */
    function targetKey(type, id) {
        return 'audience_booking' === type ? id : type + ':' + id;
    }

    /**
     * A key as the queue spells it: a value made only of digits is a
     * booking id, so a form's checkbox value matches the site's queue.
     *
     * @param {*} value Raw value.
     * @return {number|string}
     */
    function cleanTargetKey(value) {
        var text = String(value);
        return /^\d+$/.test(text) ? Number(text) : text;
    }

    /**
     * A code as the reader typed it, minus the spaces and line end around
     * it. Base45 never ends in a space, so trimming cannot cut a code.
     *
     * @param {string} raw Raw text.
     * @return {string}
     */
    function cleanReading(raw) {
        return String(raw || '').trim().toUpperCase();
    }

    /**
     * Seconds as m:ss.
     *
     * @param {number} seconds Seconds.
     * @return {string}
     */
    function clock(seconds) {
        var s = Math.max(0, Math.ceil(seconds));
        var m = Math.floor(s / 60);
        var r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    /**
     * A wait as h:mm:ss, or m:ss under an hour.
     *
     * @param {number} seconds Seconds.
     * @return {string}
     */
    function duration(seconds) {
        var s = Math.max(0, Math.ceil(seconds));
        if (s < 3600) {
            return clock(s);
        }
        var h = Math.floor(s / 3600);
        var rest = clock(s % 3600);
        return h + ':' + (rest.length < 5 ? '0' : '') + rest;
    }

    /**
     * A moment as the terminal's clock shows it, HH:MM in the device's time.
     *
     * @param {number} ms Milliseconds since the epoch.
     * @return {string}
     */
    function wallClock(ms) {
        var date = new Date(ms);
        var h = date.getHours();
        var m = date.getMinutes();
        return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m;
    }

    /**
     * Fill a translated pattern: %s / %d in order, or %1$s, %2$d by place.
     *
     * @param {string} pattern Pattern.
     * @param {Array} values Values.
     * @return {string}
     */
    function fill(pattern, values) {
        var i = 0;
        return String(pattern || '').replace(/%(\d+\$)?[sd]/g, function (match, place) {
            var index = place ? parseInt(place, 10) - 1 : i++;
            return undefined === values[index] ? '' : String(values[index]);
        });
    }

    /**
     * The stored pairing, if it is still in force.
     *
     * @param {string|null} json Stored JSON.
     * @param {number} now Unix time.
     * @return {object|null}
     */
    function readState(json, now) {
        if (!json) {
            return null;
        }
        try {
            var state = JSON.parse(json);
            if (state && typeof state.token === 'string' && /^[a-f0-9]{64}$/.test(state.token) && Number(state.expires_at) > now) {
                return state;
            }
        } catch (e) {
            return null;
        }
        return null;
    }

    /**
     * What the terminal is checking in at a moment (#2746): the event whose
     * window holds that moment, preferring one an operator opened, and the
     * next one to open.
     *
     * @param {Array<object>} schedule The site's schedule, soonest first.
     * @param {number} at Unix time.
     * @return {{current: object|null, next: object|null}}
     */
    function whatNow(schedule, at) {
        var current = null;
        var next = null;
        (schedule || []).forEach(function (entry) {
            if (entry.opens <= at && at < entry.closes) {
                if (!current || (entry.open && !current.open)) {
                    current = entry;
                }
            } else if (entry.opens > at && !next) {
                next = entry;
            }
        });
        return { current: current, next: next };
    }

    /**
     * How far the site's clock is ahead of the terminal's, in milliseconds,
     * from the `Date` header of a live answer (#2797), or null when the
     * answer carries none. The header is truncated to the second, so the
     * site's moment is taken as the middle of that second, and the
     * terminal's as the middle of the round trip.
     *
     * @param {object} response A fetch response.
     * @param {number} sent Terminal time the request left, in milliseconds.
     * @param {number} received Terminal time the answer arrived, in milliseconds.
     * @return {number|null}
     */
    function clockOffset(response, sent, received) {
        var header = response && response.headers && 'function' === typeof response.headers.get ? response.headers.get('Date') : null;
        var site = header ? Date.parse(header) : NaN;
        if (isNaN(site)) {
            return null;
        }
        return Math.round(site + 500 - (sent + received) / 2);
    }

    /**
     * Start the page.
     *
     * @param {HTMLElement} el The page root.
     * @param {object} config `ffcTerminal`.
     * @param {object} env Clock, network, storage, crypto and timers.
     * @return {object} The page's controls, for the tests.
     */
    function start(el, config, env) {
        var strings = config.strings || {};
        var store = safeStorage(env.storage);
        // The terminal dates and checks every reading by the site's clock,
        // corrected on each answer from the site, so a code 15 seconds old
        // is judged the same here and on the site (#2797).
        var offset = Number(store.get(CLOCK_KEY)) || 0;
        var clockNow = function () { return env.now() + offset; };
        var now = function () { return Math.floor(clockNow() / 1000); };
        // A release reaches an open terminal by itself (#3001): every
        // answer names the shell the site serves now, and a terminal that
        // opened with another one reloads at a quiet moment. Queued readings
        // live in IndexedDB, so a reload loses nothing.
        var shell = String(config.shell || '');
        var shellStale = false;
        var inflight = 0;
        var bootedAt = env.now();
        var lastActivity = bootedAt;
        function reloadIfQuiet() {
            if ('function' !== typeof env.reload || inflight > 0 || QUIET_SCREENS.indexOf(screen) < 0 || env.now() - lastActivity < IDLE_RELOAD_MS) {
                return false;
            }
            env.reload();
            return true;
        }
        function noteShell(response) {
            var served = response && response.headers && 'function' === typeof response.headers.get ? response.headers.get(SHELL_HEADER) : null;
            if (shell && served && served !== shell && !shellStale) {
                shellStale = true;
                env.setInterval(reloadIfQuiet, RELOAD_CHECK_MS);
            }
        }
        // A reading or a touch is someone at the terminal.
        ['keydown', 'pointerdown', 'submit'].forEach(function (type) {
            el.addEventListener(type, function () { lastActivity = env.now(); }, true);
        });
        var fetchClock = function (address, options) {
            var sent = env.now();
            inflight++;
            return env.fetch(address, options).then(function (response) {
                inflight--;
                var measured = clockOffset(response, sent, env.now());
                if (null !== measured) {
                    offset = Math.abs(measured) < CLOCK_NOISE ? 0 : measured;
                    store.set(CLOCK_KEY, String(offset));
                }
                noteShell(response);
                return response;
            }, function (error) {
                inflight--;
                throw error;
            });
        };
        var part = function (name) { return el.querySelector('[data-ffc-terminal-part="' + name + '"]'); };

        function say(text) {
            part('status').textContent = text || '';
        }

        function fail(text) {
            var error = part('error');
            error.textContent = text || '';
            error.hidden = !text;
        }

        var screen = '';

        // One screen at a time (#2780). The tone colours the whole display:
        // green for a reading recorded, red for one refused, the neutral
        // dark ground otherwise. An unpaired terminal always rests on the
        // same informational screen (#2900): pairing starts at the lock.
        function show(view, tone) {
            if ('idle' === view && !current()) {
                view = 'unpaired';
            }
            screen = view;
            var views = el.querySelectorAll('[data-ffc-terminal-view]');
            for (var i = 0; i < views.length; i++) {
                views[i].hidden = views[i].getAttribute('data-ffc-terminal-view') !== view;
            }
            el.setAttribute('data-ffc-terminal-tone', tone || 'neutral');
            el.setAttribute('data-ffc-terminal-screen', view);
            // The footer keeps its place, empty, on the other screens that
            // read (#3017): the reading frame sizes from the space left, so
            // it stays the same size going from presence to the operator area
            // or the sign-up code.
            var footHeld = 'unlock' === view || 'join' === view;
            part('foot').hidden = !(footHeld || 'ready' === view || 'between' === view || 'idle' === view || 'unpaired' === view || 'ticket' === view || 'paused' === view);
            part('foot').classList.toggle('is-held', footHeld);
            if (footHeld) {
                part('foot').setAttribute('aria-hidden', 'true');
            } else {
                part('foot').removeAttribute('aria-hidden');
            }
            part('help').hidden = 'unpaired' === view;
            part('help-operator').hidden = 'unpaired' !== view;
            if ('unpaired' === view || 'setup' === view) {
                head(strings.terminalTitle, '', strings.notPaired);
            }
            if ('idle' === view || 'unpaired' === view) {
                // A wedge reader still types here: an operator code opens
                // the operator area, anything else is refused (#2794).
                focusReading();
            }
            if (cameraReady) {
                restCamera(view);
                placeCamera();
                autoCamera();
            }
            offlineNote();
            tickClock();
        }

        // Offline and unpaired: pairing needs the site, so the screen says so
        // instead of letting a code fail for a reason it does not name (#2783).
        function offlineNote() {
            var note = part('offline');
            if (!note) {
                return;
            }
            var visible = !current() && !online() && 'unpaired' === screen;
            note.textContent = visible ? (strings.offlinePairing || '') : '';
            note.hidden = !visible;
        }

        // The operator menu keeps the reason reading paused (#2893).
        function pausedNote(on) {
            var note = part('paused-note');
            if (note) {
                note.textContent = on ? (strings.pausedMenu || '') : '';
                note.hidden = !on;
            }
        }

        function head(title, sub, note) {
            part('head-title').textContent = title || strings.terminalTitle || '';
            part('head-sub').textContent = sub || '';
            part('head-sub').hidden = !sub;
            part('head-note').textContent = note || '';
            part('head-note').hidden = !note;
        }

        function tickClock() {
            part('clock').textContent = wallClock(clockNow());
        }

        function device() {
            var id = store.get(DEVICE_KEY);
            if (id && /^[A-Za-z0-9_-]{16,64}$/.test(id)) {
                return id;
            }
            id = newDeviceId(env.crypto);
            return store.set(DEVICE_KEY, id) ? id : null;
        }

        var resultTimer = null;
        var menuTimer = null;
        var menuCode = '';

        // What the paired terminal shows between readings (#2746, #2780):
        // the event it checks in now, or the next one with a countdown to its
        // check-in, or that nothing is left.
        function plan(state) {
            return whatNow(state.schedule, now());
        }

        function counter(entry) {
            if (!entry || !entry.present && !entry.enrolled) {
                return '';
            }
            return entry.enrolled > 0
                ? fill(strings.present, [entry.present || 0, entry.enrolled])
                : fill(strings.presentOnly, [entry.present || 0]);
        }

        function showEvent(state) {
            var at = plan(state);
            if (at.current) {
                var takesTicket = !!(at.current.ticket && at.current.open);
                if (!takesTicket || ticket.target !== heldKey(at.current)) {
                    forgetTicket();
                }
                var sub = at.current.open
                    ? fill(strings.checkinUntil, [at.current.closes_label || ''])
                    : strings.notOpen;
                head(at.current.title, [at.current.place, sub].filter(Boolean).join(' · '), counter(at.current));
                // A ticket is checked with the site, so a form that takes one
                // pauses reading while the terminal is offline (#2893).
                if (takesTicket && !online()) {
                    forgetTicket();
                    return 'paused';
                }
                // A form that takes a ticket asks for its code first, so the
                // QR read after it is still fresh (#2893).
                return takesTicket && !ticket.code ? 'ticket' : 'ready';
            }
            if (at.next) {
                head(state.label || strings.terminalTitle, '', '');
                part('next-title').textContent = at.next.title || '';
                part('next-where').textContent = [at.next.place, at.next.hours].filter(Boolean).join(' · ');
                part('next-opens').textContent = fill(strings.opensIn, [at.next.opens_time || at.next.opens_label || '']);
                part('next-countdown').textContent = duration(at.next.opens - now());
                return 'between';
            }
            // Nothing now and nothing next: locked until an operator adds
            // events (#2794).
            head(state.label || strings.terminalTitle, state.schedule ? strings.noEvents : '', '');
            // Before the first schedule answer the queued events are taken
            // on trust, so a terminal that has some stays ready.
            return state.schedule || !(state.bookings || []).length ? 'idle' : 'ready';
        }

        function showReady(state) {
            var view = showEvent(state);
            pausedNote('paused' === view);
            part('label').textContent = state.label || '';
            part('label').hidden = !state.label;
            part('events').textContent = String(strings.events || '%d').replace('%d', String((state.bookings || []).length));
            part('until').textContent = String(strings.until || '%s').replace('%s', state.expires_label || '');
            show(view, 'paused' === view ? 'warning' : '');
            refreshJoin();
            updateQueue();
            if ('ticket' === view) {
                focusTicket();
            } else {
                focusReading();
            }
            showTicketHeld();
            keepAwake();
            if ('ready' === view) {
                autoCamera();
            }
        }

        // A screen showing between readings follows the clock: the countdown
        // to the next check-in, and the switch to reading when it opens.
        function followPlan() {
            var state = current();
            if (!state || ('ready' !== screen && 'between' !== screen && 'idle' !== screen && 'ticket' !== screen && 'paused' !== screen)) {
                return;
            }
            var view = showEvent(state);
            if (view !== screen) {
                showReady(state);
            }
        }

        function focusReading() {
            var input = part('reading');
            input.value = '';
            input.focus();
        }

        // The ticket asked before the QR (#2893) -------------------------------
        //
        // A form that takes a ticket rests on a screen asking for its code.
        // The code is kept for TICKET_MS against the item on screen, then
        // the reading that follows carries it; any result, a timeout or a
        // change of item forgets it, so the next person starts afresh.

        var ticket = { code: '', target: null, until: 0, timer: null, tick: null };

        function heldKey(entry) {
            return undefined !== entry.target ? entry.target : entry.booking_id;
        }

        function forgetTicket() {
            if (ticket.timer) {
                env.clearTimeout(ticket.timer);
            }
            if (ticket.tick) {
                env.clearInterval(ticket.tick);
            }
            ticket = { code: '', target: null, until: 0, timer: null, tick: null };
            part('ticket-held').hidden = true;
        }

        function focusTicket() {
            var input = part('ticket-code');
            input.value = '';
            part('ticket-error').hidden = true;
            input.focus();
        }

        function showTicketHeld() {
            var held = part('ticket-held');
            held.hidden = !ticket.code || 'ready' !== screen;
            if (!held.hidden) {
                var left = Math.max(0, Math.ceil((ticket.until - env.now()) / 1000));
                part('ticket-held-text').textContent = fill(strings.ticketHeld, [ticket.code, left]);
            }
        }

        function holdTicket(raw) {
            var code = String(raw || '').toUpperCase().replace(/[^A-Z0-9-]/g, '').slice(0, 40);
            if (!code) {
                part('ticket-error').textContent = strings.ticketEmpty;
                part('ticket-error').hidden = false;
                part('ticket-code').focus();
                return false;
            }
            var at = whatNow((current() || {}).schedule, now());
            if (!at.current) {
                return false;
            }
            forgetTicket();
            ticket.code = code;
            ticket.target = heldKey(at.current);
            ticket.until = env.now() + TICKET_MS;
            ticket.timer = env.setTimeout(function () {
                forgetTicket();
                if ('ready' === screen) {
                    rest();
                }
            }, TICKET_MS);
            ticket.tick = env.setInterval(showTicketHeld, 1000);
            rest();
            return true;
        }

        part('ticket-form').addEventListener('submit', function (event) {
            event.preventDefault();
            holdTicket(part('ticket-code').value);
        });
        part('ticket-clear').addEventListener('click', focusTicket);
        part('ticket-cancel').addEventListener('click', function () {
            forgetTicket();
            rest();
        });

        var resultTick = null;

        function clearResult() {
            if (resultTimer) {
                env.clearTimeout(resultTimer);
                resultTimer = null;
            }
            if (resultTick) {
                env.clearInterval(resultTick);
                resultTick = null;
            }
            part('result-ok').textContent = '';
            part('result-refused').textContent = '';
        }

        function line(parent, text) {
            if (!text) {
                return null;
            }
            var p = el.ownerDocument.createElement('p');
            p.textContent = text;
            parent.appendChild(p);
            return p;
        }

        function lineClass(p, name) {
            if (p) {
                p.className = name;
            }
            return p;
        }

        function resultTitle(body) {
            var titles = strings.titles || {};
            // A certificate form names its own results (#2893).
            if (body.code && titles[body.code]) {
                return titles[body.code];
            }
            if ('recorded' === body.status) {
                return strings.recordedTitle;
            }
            if ('already' === body.status) {
                return strings.alreadyTitle;
            }
            if ('queued' === body.status) {
                return strings.queuedTitle;
            }
            return strings.refusedTitle;
        }

        // A reading's result fills the screen (#2780): green when recorded,
        // red when refused, with a bar counting down to the next person. The
        // reading field keeps the focus, so the next code read cuts it short.
        function showResult(body) {
            clearResult();
            forgetTicket();
            // Pending is a success that waits on the person, not a refusal:
            // the attendance is in and the terminal is free (#2893).
            var ok = 'recorded' === body.status || 'already' === body.status || 'queued' === body.status || 'pending' === body.status;
            var region = part(ok ? 'result-ok' : 'result-refused');
            var title = line(region, resultTitle(body));
            if (title) {
                title.className = 'ffc-terminal-result-title';
            }
            if (ok) {
                var who = line(region, body.name || '');
                if (who) {
                    who.className = 'ffc-terminal-result-name';
                }
                if (body.open) {
                    var badge = line(region, strings.openBadge);
                    if (badge) {
                        badge.className = 'ffc-terminal-chip ffc-icon-user-plus';
                        badge.setAttribute('data-ffc-terminal-part', 'result-open');
                    }
                }
                var when = body.time || wallClock(clockNow());
                // A result with a title of its own says its own detail: the
                // issued certificate, the check-in and the check-out (#2974).
                var detail = 'recorded' === body.status && !(body.code && (strings.titles || {})[body.code])
                    ? (body.open ? strings.openDetail : strings.recordedDetail)
                    : (body.message || '');
                lineClass(line(region, [when, detail].filter(Boolean).join(' · ')), 'ffc-terminal-result-detail');
            } else {
                lineClass(line(region, body.message || strings.failed), 'ffc-terminal-result-detail');
                lineClass(line(region, strings.help), 'ffc-terminal-result-help');
            }
            var tones = { queued: 'saved', already: 'saved', pending: 'warning' };
            var tone = !ok ? 'refused' : (tones[body.status] || 'ok');
            show('result', tone);
            var started = env.now();
            var bar = part('result-bar');
            var fresh = bar.cloneNode(false);
            bar.parentNode.replaceChild(fresh, bar);
            var wait = function () {
                var left = Math.max(0, RESULT_MS - (env.now() - started));
                part('result-wait').textContent = fill(strings.nextPerson, [Math.ceil(left / 1000)]);
            };
            wait();
            resultTick = env.setInterval(wait, 250);
            resultTimer = env.setTimeout(function () {
                clearResult();
                var state = current();
                if (state && 'result' === screen) {
                    showReady(state);
                }
            }, RESULT_MS);
        }

        // A terminal told to pair again (#3000) keeps the readings it holds:
        // they go out once it is paired again.
        function expire(message, keepQueue) {
            if (camera && camera.stream) {
                stopCamera();
            }
            store.remove(STATE_KEY);
            if (!keepQueue) {
                store.remove(QUEUE_KEY);
            }
            store.remove(REVOKED_KEY);
            closeMenu();
            wakeNote('');
            releaseAwake();
            fail(message || strings.expired);
            show('idle');
        }

        function current() {
            return readState(store.get(STATE_KEY), now());
        }

        // Where the terminal rests: its events when it has some, otherwise
        // locked until an operator releases it (#2794).
        function rest() {
            var state = current();
            if (state) {
                showReady(state);
            } else {
                show('idle');
            }
        }

        // Keep the screen on (#2775) ----------------------------------------
        //
        // While the terminal is paired and has an event now or next, it asks
        // the browser to keep the screen on, so the tablet does not dim at
        // the entrance. The browser drops the lock whenever the page is
        // hidden, so it is asked again when the page shows. Without the API,
        // or when the browser refuses, nothing else changes: the operator
        // menu says the screen may dim.

        var awake = { sentinel: null, pending: false, note: '' };

        function wakeNote(text) {
            awake.note = text || '';
            var note = part('wake-note');
            if (note) {
                note.textContent = awake.note;
                note.hidden = !awake.note;
            }
        }

        function wantsAwake() {
            var state = current();
            if (!state) {
                return false;
            }
            if (!state.schedule) {
                return (state.bookings || []).length > 0;
            }
            var plan = whatNow(state.schedule, now());
            return !!(plan.current || plan.next);
        }

        function releaseAwake() {
            var sentinel = awake.sentinel;
            awake.sentinel = null;
            if (!sentinel) {
                return Promise.resolve(false);
            }
            return Promise.resolve(sentinel.release ? sentinel.release() : null).then(function () { return false; }, function () { return false; });
        }

        function keepAwake() {
            if (!wantsAwake()) {
                wakeNote('');
                return releaseAwake();
            }
            if (env.visible && !env.visible()) {
                return Promise.resolve(false);
            }
            if (!env.wakeLock || !env.wakeLock.request) {
                wakeNote(strings.wakeUnsupported);
                return Promise.resolve(false);
            }
            if ((awake.sentinel && !awake.sentinel.released) || awake.pending) {
                return Promise.resolve(!!awake.sentinel);
            }
            awake.pending = true;
            return Promise.resolve(env.wakeLock.request('screen')).then(function (sentinel) {
                awake.pending = false;
                awake.sentinel = sentinel || null;
                if (sentinel && sentinel.addEventListener) {
                    sentinel.addEventListener('release', function () {
                        if (awake.sentinel === sentinel) {
                            awake.sentinel = null;
                        }
                    });
                }
                wakeNote('');
                return !!sentinel;
            }, function () {
                awake.pending = false;
                wakeNote(strings.wakeRefused);
                return false;
            });
        }

        function url(path) {
            return 0 === path.indexOf('presence/') ? (config.presence || '') + path.slice(9) : config.rest + path;
        }

        // The route a path answers under, which the request is signed for.
        function route(path) {
            var routes = config.routes || {};
            return 0 === path.indexOf('presence/') ? (routes.presence || '') + path.slice(9) : (routes.rest || '') + path;
        }

        // Every request proves it comes from this terminal (#3000): the
        // token names it, and a signature by the key made at pairing, which
        // cannot leave this browser, proves it. Null without a key.
        function proofOf(method, path, text) {
            return loadJoinKey().then(function (made) {
                if (!made || !joinApi || !env.crypto) {
                    return null;
                }
                return joinApi.proof(env.subtle, env.crypto, made.privateKey, method, route(path), text, now());
            });
        }

        function pairAgain() {
            expire(strings.pairAgain || strings.expired, true);
        }

        // Every few hours an answer offers the terminal its next token (#3000).
        // It is kept at once, so the next request uses it; the one before
        // keeps working until then, so an answer that never arrives loses
        // nothing. The stored state is read again first: another request may
        // have taken the token already, or the terminal may have ended.
        function takeNextToken(response, sent) {
            var next = response && response.headers && 'function' === typeof response.headers.get ? response.headers.get(NEXT_TOKEN_HEADER) : null;
            if (!next || !/^[a-f0-9]{64}$/.test(next)) {
                return;
            }
            var state = current();
            if (!state || state.token !== sent || state.token === next) {
                return;
            }
            state.token = next;
            store.set(STATE_KEY, JSON.stringify(state));
        }

        function terminalRequest(method, path, body, retried) {
            var state = current();
            if (!state) {
                expire();
                return Promise.resolve(null);
            }
            var text = undefined !== body ? JSON.stringify(body) : '';
            return proofOf(method, path, text).then(function (proof) {
                if (!proof) {
                    // No key to sign with: only pairing again makes one.
                    pairAgain();
                    return null;
                }
                var options = {
                    method: method,
                    // The queue's size rides on every request, so the site can
                    // say which terminal still has readings to send (#2748).
                    headers: { 'X-FFC-Terminal': state.token, 'X-FFC-Terminal-Queue': String(queue().length) },
                    credentials: 'omit',
                    // Never a stored answer (#2832).
                    cache: 'no-store'
                };
                Object.keys(proof).forEach(function (name) {
                    options.headers[name] = proof[name];
                });
                if (undefined !== body) {
                    options.headers['Content-Type'] = 'application/json';
                    options.body = text;
                }
                var address = url(path);
                if ('GET' === method) {
                    // Sent with no cookie, a GET is what a host cache in front of
                    // the REST API stores first: a unique argument keeps the
                    // revocation list and the schedule live (#2832).
                    address += (address.indexOf('?') >= 0 ? '&' : '?') + '_ffc=' + env.now();
                }
                return fetchClock(address, options).then(function (response) {
                    takeNextToken(response, state.token);
                    return response.json().catch(function () { return {}; }).then(function (data) {
                        var code = data && data.code ? data.code : '';
                        if (401 === response.status && 'ffc_terminal_clock' === code && !retried) {
                            // The answer set the clock straight: sign again.
                            return terminalRequest(method, path, body, true);
                        }
                        if (401 === response.status && 'ffc_terminal_pair_again' === code) {
                            pairAgain();
                            return null;
                        }
                        if (401 === response.status) {
                            // A revoked terminal may still send what it read
                            // before the revocation (#2802): send the queue
                            // first, and the answer ends the terminal.
                            if ('sync' !== path && queue().length) {
                                sync();
                            } else {
                                expire();
                            }
                            return null;
                        }
                        return { status: response.status, body: data || {} };
                    });
                }, function () {
                    return { status: 0, body: { status: 'refused', message: strings.failed } };
                });
            }, function () {
                return { status: 0, body: { status: 'refused', message: strings.failed } };
            });
        }

        function online() {
            return !env.online || env.online();
        }

        function read(code) {
            if (!online()) {
                return readOffline(code);
            }
            var payload = { code: code };
            if (ticket.code) {
                payload.ticket_code = ticket.code;
            }
            return terminalRequest('POST', 'readings', payload).then(function (result) {
                if (!result) {
                    return null;
                }
                if (0 === result.status) {
                    return readOffline(code);
                }
                showResult(200 === result.status ? result.body : { status: 'refused', code: result.body.code || '', message: result.body.message || strings.failed });
                focusReading();
                return result.body;
            });
        }

        function queue() {
            try {
                var list = JSON.parse(store.get(QUEUE_KEY) || '[]');
                return Array.isArray(list) ? list : [];
            } catch (e) {
                return [];
            }
        }

        function saveQueue(list) {
            if (!list.length) {
                store.remove(QUEUE_KEY);
                return true;
            }
            return store.set(QUEUE_KEY, JSON.stringify(list));
        }

        function revoked() {
            try {
                var data = JSON.parse(store.get(REVOKED_KEY) || '{}');
                return Array.isArray(data.revoked) ? data.revoked : [];
            } catch (e) {
                return [];
            }
        }

        function day(seconds) {
            var date = new Date(seconds * 1000);
            return date.getFullYear() + '-' + (date.getMonth() + 1) + '-' + date.getDate();
        }

        function refusal(code) {
            var messages = strings.offline || {};
            return { status: 'refused', code: messages[code] ? code : 'invalid', message: messages[code] || messages.invalid || strings.failed };
        }

        function readOffline(code) {
            var state = current();
            if (!state) {
                expire();
                return Promise.resolve(null);
            }
            var at = now();
            var done = function (body) {
                showResult(body);
                focusReading();
                updateQueue();
                return body;
            };
            // Without WebCrypto (an old browser, or a page not served over
            // HTTPS) nothing can be checked here, so nothing is kept.
            if (!env.verifier || !env.subtle) {
                return Promise.resolve(done({ status: 'refused', message: strings.failed }));
            }
            return env.verifier.verify(code, { now: at, keys: state.keys || {}, revoked: revoked(), subtle: env.subtle }).then(function (reading) {
                if (!reading.ok) {
                    return done(refusal(reading.code));
                }
                var target = targetKey(reading.targetType, reading.targetId);
                if ((state.bookings || []).indexOf(target) < 0) {
                    return done(refusal('ffc_terminal_other_event'));
                }
                var item = whatNow(state.schedule, at).current;
                if (item && heldKey(item) === target && item.ticket) {
                    // Read in the moment the connection dropped: a ticket
                    // needs the site, so nothing is kept (#2893).
                    return done({ status: 'refused', code: 'ffc_terminal_ticket_offline', message: strings.pausedLead });
                }
                var certificate = 'certificate_form' === reading.targetType;
                var list = queue();
                var key = reading.userId + ':' + target + ':' + day(at);
                for (var i = 0; i < list.length; i++) {
                    if (list[i].key === key) {
                        return done({ status: 'already', name: reading.name, message: strings.alreadyQueued });
                    }
                }
                if (list.length >= QUEUE_MAX) {
                    return done(refusal('full'));
                }
                list.push({ id: newDeviceId(env.crypto).slice(0, 24), code: code, at: at, key: key });
                if (!saveQueue(list)) {
                    return done({ status: 'refused', message: strings.storage });
                }
                return done(certificate
                    ? { status: 'queued', code: 'ffc_terminal_certificate_queued', name: reading.name, message: strings.queuedCertificate }
                    : { status: 'queued', name: reading.name, message: strings.queued });
            });
        }

        var syncing = null;

        function sync() {
            if (syncing) {
                return syncing;
            }
            var list = queue();
            if (!list.length || !current()) {
                updateQueue();
                return Promise.resolve(0);
            }
            if (!online()) {
                updateQueue();
                return Promise.resolve(-1);
            }
            var batch = list.slice(0, SYNC_BATCH);
            syncing = terminalRequest('POST', 'sync', {
                readings: batch.map(function (item) { return { id: item.id, code: item.code, at: item.at }; })
            }).then(function (result) {
                syncing = null;
                if (!result || 200 !== result.status) {
                    updateQueue();
                    return -1;
                }
                var answered = result.body.results || {};
                var rest = queue().filter(function (item) { return !Object.prototype.hasOwnProperty.call(answered, item.id); });
                saveQueue(rest);
                updateQueue();
                var sent = list.length - rest.length;
                if (rest.length && sent > 0) {
                    return sync().then(function (more) { return sent + Math.max(0, more); });
                }
                // Revoked (#2802): the queue went as far as it could, and
                // the terminal takes no more readings.
                if (result.body.revoked) {
                    expire(strings.revoked);
                }
                return sent;
            });
            return syncing;
        }

        function updateQueue() {
            var count = queue().length;
            var row = part('queue');
            if (row) {
                row.textContent = String(strings.queue || '%d').replace('%d', String(count));
            }
            // The footer says whether the terminal reaches the site and what
            // it still holds (#2780).
            var conn = part('conn');
            if (conn) {
                var up = online();
                var text = up
                    ? (count ? fill(strings.connQueue, [count]) : strings.connIdle)
                    : fill(strings.connOffline, [count]);
                if (camera && camera.stream) {
                    text += ' · ' + strings.connCamera;
                }
                conn.textContent = text;
                conn.className = 'ffc-terminal-conn ' + (up ? 'is-online' : 'is-offline');
            }
            return count;
        }

        function refreshRevocations() {
            if (!current() || !online()) {
                return Promise.resolve(false);
            }
            return terminalRequest('GET', 'presence/revocations').then(function (result) {
                if (!result || 200 !== result.status) {
                    return false;
                }
                store.set(REVOKED_KEY, JSON.stringify({ revoked: result.body.revoked || [], generated: result.body.generated || now() }));
                var state = current();
                if (state && result.body.keys) {
                    state.keys = result.body.keys;
                    store.set(STATE_KEY, JSON.stringify(state));
                }
                return true;
            });
        }

        function refreshSchedule() {
            if (!current() || !online()) {
                return Promise.resolve(false);
            }
            return terminalRequest('GET', 'self').then(function (result) {
                if (!result || 200 !== result.status || !current()) {
                    return false;
                }
                applySchedule(result.body);
                return true;
            });
        }

        // The terminal's events as the site answered them: from the sync
        // timer, or from the operator menu after a change (#2780).
        function applySchedule(body) {
            var state = current();
            if (!state) {
                return null;
            }
            state.label = body.label || '';
            state.location = body.location || '';
            state.location_name = body.location_name || '';
            state.bookings = body.bookings || [];
            state.schedule = body.schedule || [];
            state.join_key = body.join_key || '';
            if (body.expires_at) {
                state.expires_at = body.expires_at;
                state.expires_label = body.expires_label || '';
            }
            store.set(STATE_KEY, JSON.stringify(state));
            part('label').textContent = state.label;
            part('label').hidden = !state.label;
            part('events').textContent = String(strings.events || '%d').replace('%d', String(state.bookings.length));
            part('until').textContent = String(strings.until || '%s').replace('%s', state.expires_label || '');
            if ('menu' === screen) {
                renderQueue();
            } else {
                followPlan();
            }
            loadJoinKey().then(refreshJoin);
            refreshJoin();
            return state;
        }

        // The on-site sign-up code (#2968) -----------------------------------
        //
        // The terminal signs a code with its own key, which it made once and
        // whose public half the site holds; the screen shows it to a person
        // without the app, whose phone opens the site with it. The key works
        // offline: only the phone needs a connection.

        var joinApi = env.join || null;
        var joinKey = null;
        var joinId = '';
        var joinTimers = { draw: null, close: null };
        var joinUntil = 0;

        // One load at a time: requests made together at boot share it, so a
        // browser with no key yet makes one, not one per request (#3000).
        var joinLoading = null;

        function loadJoinKey() {
            if (joinKey) {
                return Promise.resolve(joinKey);
            }
            if (!joinApi || !env.subtle || !env.indexedDB) {
                return Promise.resolve(null);
            }
            if (!joinLoading) {
                joinLoading = joinApi.key(env.indexedDB, env.subtle).then(function (made) {
                    return joinApi.fingerprint(env.subtle, made.raw).then(function (id) {
                        joinKey = made;
                        joinId = id;
                        return made;
                    });
                }).catch(function () {
                    return null;
                }).then(function (made) {
                    joinLoading = null;
                    return made;
                });
            }
            return joinLoading;
        }

        function joinOffered(entry) {
            var state = current();
            return !!(entry && entry.open && entry.join && joinKey && joinId && state && state.join_key === joinId);
        }

        function refreshJoin() {
            var state = current();
            var entry = state ? plan(state).current : null;
            var button = part('join-open');
            if (button) {
                button.hidden = !('ready' === screen && joinOffered(entry));
            }
        }

        function stopJoin() {
            if (joinTimers.draw) {
                env.clearInterval(joinTimers.draw);
            }
            if (joinTimers.close) {
                env.clearTimeout(joinTimers.close);
            }
            joinTimers = { draw: null, close: null };
            if (part('join-qr')) {
                part('join-qr').innerHTML = '';
            }
        }

        function joinLeft() {
            var left = Math.max(0, Math.ceil((joinUntil - env.now()) / 1000));
            part('join-left').textContent = fill(strings.joinLeft, [duration(left)]);
        }

        function drawJoin() {
            var state = current();
            var entry = state ? plan(state).current : null;
            if ('join' !== screen || !joinOffered(entry)) {
                closeJoin();
                return Promise.resolve(false);
            }
            return joinApi.code(env.subtle, joinKey.privateKey, state.terminal_id, heldKey(entry), now()).then(function (text) {
                if (!text || 'join' !== screen) {
                    return false;
                }
                part('join-qr').innerHTML = joinApi.qrSvg(env.qrcodegen, joinApi.url(config.joinBase || '', text));
                joinLeft();
                return true;
            });
        }

        function openJoin() {
            var state = current();
            if (!state || !joinOffered(plan(state).current)) {
                refreshJoin();
                return Promise.resolve(false);
            }
            stopJoin();
            show('join');
            joinUntil = env.now() + JOIN_MS;
            joinTimers.draw = env.setInterval(drawJoin, joinApi.ROTATION * 1000);
            joinTimers.close = env.setTimeout(closeJoin, JOIN_MS);
            return drawJoin();
        }

        function closeJoin() {
            stopJoin();
            if ('join' === screen) {
                rest();
            }
        }

        if (part('join-open')) {
            part('join-open').addEventListener('click', openJoin);
            part('join-close').addEventListener('click', closeJoin);
        }

        // The queue card in the operator menu (#2780): the terminal's events
        // soonest first, the one checking in now marked, and, for an operator
        // who may pair terminals, Remove on each and Add event below.
        var menuMayEdit = false;
        var queueEdit = strings.queueEdit || {};

        function queueError(text) {
            part('queue-error').textContent = text || '';
            part('queue-error').hidden = !text;
        }

        function queueButton(label, category, icon) {
            var button = el.ownerDocument.createElement('button');
            button.type = 'button';
            button.className = 'ffc-btn ffc-btn-' + category + ' ffc-icon-' + icon;
            button.textContent = label;
            return button;
        }

        function queueItem(title, meta) {
            var item = el.ownerDocument.createElement('li');
            item.className = 'ffc-terminal-queue-item';
            var text = el.ownerDocument.createElement('div');
            text.className = 'ffc-terminal-queue-text';
            var name = el.ownerDocument.createElement('strong');
            name.textContent = title;
            var detail = el.ownerDocument.createElement('span');
            detail.className = 'ffc-terminal-queue-meta';
            detail.textContent = meta;
            text.appendChild(name);
            text.appendChild(detail);
            item.appendChild(text);
            return item;
        }

        function renderQueue() {
            var state = current();
            var list = part('queue-list');
            list.textContent = '';
            if (!state) {
                return;
            }
            var plan = state.schedule || [];
            var bookings = state.bookings || [];
            // A terminal paired to a place follows it (#2900): its queue is
            // the place's, so nobody edits it here.
            var follows = !!state.location;
            var editable = menuMayEdit && !follows;
            plan.forEach(function (entry) {
                var meta = [entry.place, entry.hours || entry.opens_label].filter(Boolean).join(' · ');
                var item = queueItem(entry.title || '', meta);
                // Why the event offers no sign-up for people without the
                // app (#2968): the operator fixes it on the booking.
                if (entry.join_note) {
                    var note = el.ownerDocument.createElement('span');
                    note.className = 'ffc-terminal-queue-note';
                    note.textContent = entry.join_note;
                    item.firstChild.appendChild(note);
                }
                if (entry.open) {
                    var now = el.ownerDocument.createElement('span');
                    now.className = 'ffc-terminal-chip';
                    now.textContent = queueEdit.now || '';
                    item.insertBefore(now, item.firstChild);
                    item.classList.add('is-open');
                }
                if (editable) {
                    var remove = queueButton(queueEdit.remove || '', 'danger', 'cross');
                    var held = undefined !== entry.target ? entry.target : entry.booking_id;
                    remove.setAttribute('data-ffc-terminal-remove', String(held));
                    remove.addEventListener('click', function () {
                        armMenu();
                        if (!remove.classList.contains('is-confirming')) {
                            remove.classList.add('is-confirming');
                            remove.textContent = queueEdit.confirmRemove || '';
                            return;
                        }
                        saveEvents(bookings.filter(function (id) { return id !== held; }));
                    });
                    item.appendChild(remove);
                }
                list.appendChild(item);
            });
            part('queue-summary').textContent = fill(queueEdit.summary || '%1$d / %2$d', [bookings.length, queueEdit.max || 10]);
            part('queue-edit').hidden = !editable;
            part('queue-locked').hidden = menuMayEdit || follows;
            part('queue-follows').textContent = follows ? fill(queueEdit.follows || '%s', [state.location_name || state.location]) : '';
            part('queue-follows').hidden = !follows;
            part('queue-add').hidden = true;
        }

        // Who still owes a check-out at the open events (#2974), asked
        // each time the operator menu opens and dropped when it closes, so
        // no name stays on the terminal. Those who checked out fold into a
        // closed <details> under each event.
        var checkoutStrings = strings.checkouts || {};

        function clearCheckouts() {
            part('checkout-list').textContent = '';
            part('checkouts').hidden = true;
        }

        function checkoutPerson(person, done) {
            var doc = el.ownerDocument;
            var item = doc.createElement('li');
            item.className = 'ffc-terminal-queue-item';
            var text = doc.createElement('span');
            text.className = 'ffc-terminal-queue-text';
            var name = doc.createElement('strong');
            name.textContent = person.name || '';
            var meta = doc.createElement('span');
            meta.className = 'ffc-terminal-queue-meta';
            meta.textContent = done
                ? fill(checkoutStrings.inOut || '%1$s · %2$s', [person.since || '', person.at || ''])
                : fill(checkoutStrings.since || '%s', [person.since || '']);
            text.appendChild(name);
            text.appendChild(meta);
            item.appendChild(text);
            return item;
        }

        function renderCheckouts(events) {
            var doc = el.ownerDocument;
            var box = part('checkout-list');
            box.textContent = '';
            events.forEach(function (event) {
                var pending = event.pending || [];
                var done = event.done || [];
                var group = doc.createElement('div');
                group.className = 'ffc-terminal-checkout-event';
                var title = doc.createElement('h4');
                title.textContent = event.title || '';
                group.appendChild(title);
                var count = doc.createElement('p');
                count.className = 'ffc-terminal-note';
                count.textContent = pending.length ? fill(checkoutStrings.pending || '%d', [pending.length]) : (checkoutStrings.none || '');
                group.appendChild(count);
                if (pending.length) {
                    var list = doc.createElement('ul');
                    list.className = 'ffc-terminal-queue-list';
                    pending.forEach(function (person) { list.appendChild(checkoutPerson(person, false)); });
                    group.appendChild(list);
                }
                if (done.length) {
                    var fold = doc.createElement('details');
                    fold.className = 'ffc-terminal-checkout-done';
                    var summary = doc.createElement('summary');
                    summary.textContent = fill(checkoutStrings.done || '%d', [done.length]);
                    fold.appendChild(summary);
                    var doneList = doc.createElement('ul');
                    doneList.className = 'ffc-terminal-queue-list';
                    done.forEach(function (person) { doneList.appendChild(checkoutPerson(person, true)); });
                    fold.appendChild(doneList);
                    group.appendChild(fold);
                }
                box.appendChild(group);
            });
            part('checkouts').hidden = !events.length;
        }

        function loadCheckouts() {
            clearCheckouts();
            var code = menuCode;
            return terminalRequest('POST', 'self/checkouts', { code: code }).then(function (result) {
                // The menu may have closed, or another operator opened it,
                // while the answer travelled.
                if (!result || 200 !== result.status || code !== menuCode || !menuCode) {
                    return null;
                }
                renderCheckouts(result.body.events || []);
                return result.body;
            });
        }

        function saveEvents(bookings) {
            queueError('');
            return terminalRequest('PUT', 'self', { code: menuCode, bookings: bookings }).then(function (result) {
                if (!result) {
                    return false;
                }
                if (200 !== result.status) {
                    queueError(result.body.message || strings.failed);
                    renderQueue();
                    return false;
                }
                applySchedule(result.body);
                say(queueEdit.saved || '');
                return true;
            });
        }

        function openAdd() {
            armMenu();
            queueError('');
            return terminalRequest('POST', 'self/events', { code: menuCode }).then(function (result) {
                if (!result) {
                    return false;
                }
                if (200 !== result.status) {
                    queueError(result.body.message || strings.failed);
                    return false;
                }
                var state = current() || {};
                var held = state.bookings || [];
                var list = part('queue-offered');
                list.textContent = '';
                var offered = (result.body.bookings || []).filter(function (event) {
                    return held.indexOf(event.id) < 0;
                });
                offered.forEach(function (event) {
                    var item = queueItem(event.description || '', [event.place, event.when].filter(Boolean).join(' · '));
                    var add = queueButton(event.full ? (queueEdit.full || '') : (queueEdit.add || ''), 'create', 'plus');
                    add.disabled = !!event.full || held.length >= (result.body.max || 10);
                    add.setAttribute('data-ffc-terminal-add', String(event.id));
                    add.addEventListener('click', function () {
                        armMenu();
                        saveEvents(held.concat([event.id]));
                    });
                    item.appendChild(add);
                    list.appendChild(item);
                });
                part('queue-none').hidden = offered.length > 0;
                renderAddLocations(result.body.locations || []);
                part('queue-add').hidden = false;
                return true;
            });
        }

        // "By place" in Add event (#2900): the terminal stops holding the
        // events ticked for it and follows a GPS location from then on.
        var addLocations = [];

        function addModes() {
            return Array.prototype.slice.call(part('queue-add-mode').querySelectorAll('input[type="radio"]'));
        }

        function addMode() {
            var chosen = addModes().filter(function (radio) { return radio.checked; })[0];
            return chosen && 'place' === chosen.value ? 'place' : 'event';
        }

        function renderAddLocations(locations) {
            addLocations = locations;
            var select = part('queue-add-location');
            select.textContent = '';
            addLocations.forEach(function (location) {
                var option = el.ownerDocument.createElement('option');
                option.value = String(location.id);
                option.textContent = location.name || String(location.id);
                select.appendChild(option);
            });
            select.disabled = !addLocations.length;
            addModes().forEach(function (radio) {
                radio.checked = 'event' === radio.value;
            });
            renderAddMode();
        }

        function addLocation() {
            var chosen = part('queue-add-location').value;
            return addLocations.filter(function (location) { return location.id === chosen; })[0] || null;
        }

        function renderAddMode() {
            var byPlace = 'place' === addMode();
            part('queue-add-by-event').hidden = byPlace;
            part('queue-add-by-place').hidden = !byPlace;
            var location = byPlace ? addLocation() : null;
            var items = location ? (location.items || []).slice(0, setupMax) : [];
            var earlier = overlaps(items);
            var list = part('queue-place-list');
            list.textContent = '';
            items.forEach(function (item, index) {
                list.appendChild(setupRow(item, earlier[index], false));
            });
            part('queue-add-no-location').hidden = addLocations.length > 0;
            part('queue-place-none').hidden = !location || items.length > 0;
            part('queue-follow').disabled = !location;
        }

        function followPlace() {
            armMenu();
            var location = addLocation();
            if (!location) {
                return Promise.resolve(false);
            }
            queueError('');
            part('queue-follow').disabled = true;
            return terminalRequest('PUT', 'self', { code: menuCode, location: location.id }).then(function (result) {
                part('queue-follow').disabled = false;
                if (!result) {
                    return false;
                }
                if (200 !== result.status) {
                    queueError(result.body.message || strings.failed);
                    return false;
                }
                part('queue-add').hidden = true;
                applySchedule(result.body);
                say(queueEdit.saved || '');
                return true;
            });
        }

        function armMenu() {
            if (menuTimer) {
                env.clearTimeout(menuTimer);
            }
            menuTimer = env.setTimeout(closeMenu, MENU_MS);
        }

        function closeMenu() {
            if (menuTimer) {
                env.clearTimeout(menuTimer);
                menuTimer = null;
            }
            menuCode = '';
            menuMayEdit = false;
            clearCheckouts();
            part('menu-confirm').hidden = true;
            part('menu-ask').hidden = false;
            var state = current();
            if (state && !el.querySelector('[data-ffc-terminal-view="menu"]').hidden) {
                showReady(state);
            }
        }

        // Device check (#2747) ------------------------------------------------
        //
        // What this browser offers the terminal, shown in the operator menu so
        // a new tablet can be tried and reported without developer tools. It
        // reads the capabilities themselves, never infers them from the
        // browser's name; the name is shown only so the report says which
        // browser it was.

        function deviceCheck() {
            var list = part('device-check');
            if (!list) {
                return Promise.resolve(null);
            }
            var check = strings.check || {};
            return cameraSupport().then(function (support) {
                var camera = 'ok' === support
                    ? (config.camera ? check.cameraOn : check.cameraOff)
                    : ('insecure' === support ? check.cameraInsecure : check.cameraUnsupported);
                var wake = !env.wakeLock || !env.wakeLock.request
                    ? check.wakeUnsupported
                    : (awake.sentinel ? check.wakeActive : check.wakeAvailable);
                var rows = [
                    [check.secureLabel, env.secure ? check.yes : check.no],
                    [check.cameraLabel, camera],
                    [check.wakeLabel, wake],
                    [check.browserLabel, env.userAgent || '']
                ];
                // The visible screen in CSS pixels and its density (#2824):
                // what the layout is measured against on a real tablet.
                var view = env.view;
                if (view && view.innerWidth) {
                    var ratio = Math.round((view.devicePixelRatio || 1) * 100) / 100;
                    rows.push([check.screenLabel, view.innerWidth + ' × ' + view.innerHeight + ' px · ' + ratio + '×']);
                }
                list.textContent = '';
                rows.forEach(function (row) {
                    var dt = el.ownerDocument.createElement('dt');
                    var dd = el.ownerDocument.createElement('dd');
                    dt.textContent = row[0] || '';
                    dd.textContent = row[1] || '';
                    list.appendChild(dt);
                    list.appendChild(dd);
                });
                return rows;
            });
        }

        // The operator area (#2780): the lock in the footer asks for the
        // operator QR code, and goes back to reading on its own after 30 s.
        // An operator code read on any screen opens the menu directly.
        var unlockTimer = null;

        function stopUnlockWait() {
            if (unlockTimer) {
                env.clearInterval(unlockTimer);
                unlockTimer = null;
            }
        }

        function askUnlock() {
            stopUnlockWait();
            clearResult();
            // A camera that rested on the reading screen comes back for the
            // operator code, where the browser already allows it (#3015).
            if (camera.asleep) {
                camera.asleep = false;
                camera.resume = true;
            }
            var started = env.now();
            var wait = function () {
                var left = UNLOCK_MS - (env.now() - started);
                if (left <= 0) {
                    leaveUnlock();
                    return;
                }
                part('unlock-wait').textContent = fill(strings.unlockWait, [Math.ceil(left / 1000)]);
            };
            show('unlock');
            wait();
            unlockTimer = env.setInterval(wait, 1000);
            focusReading();
        }

        /**
         * Tell the operator when this terminal's own clock was more than the
         * code's tolerance off the site's: the readings follow the site's
         * clock all the same, but a terminal that stays offline keeps the
         * gap it last measured (#2797).
         */
        function clockCheck() {
            var note = part('clock-note');
            if (!note) {
                return;
            }
            var gap = Math.round(Math.abs(offset) / 1000);
            note.hidden = Math.abs(offset) <= CLOCK_WARN;
            note.textContent = note.hidden ? '' : String(strings.clockOff || '%d').replace('%d', String(gap));
        }

        function leaveUnlock() {
            stopUnlockWait();
            if ('unlock' === screen) {
                rest();
            }
        }

        function unlock(code) {
            if (!current()) {
                stopUnlockWait();
                return startSetup(code);
            }
            return terminalRequest('POST', 'unlock', { code: code }).then(function (result) {
                if (!result) {
                    return null;
                }
                if (200 !== result.status) {
                    stopUnlockWait();
                    showResult({ status: 'refused', code: result.body.code || '', message: result.body.message || strings.failed });
                    focusReading();
                    return null;
                }
                clearResult();
                stopUnlockWait();
                menuCode = code;
                menuMayEdit = true === result.body.may_edit;
                queueError('');
                renderQueue();
                part('operator').textContent = String(strings.operator || '%s').replace('%s', result.body.name || '');
                updateQueue();
                deviceCheck();
                clockCheck();
                show('menu');
                loadCheckouts();
                var empty = !(current().bookings || []).length;
                part(empty && menuMayEdit && !current().location ? 'queue-open-add' : 'menu-close').focus();
                armMenu();
                return result.body;
            });
        }

        function endSelf() {
            fail('');
            var code = menuCode;
            return sync().then(function () {
                return terminalRequest('DELETE', 'self', { code: code });
            }).then(function (result) {
                if (!result) {
                    return false;
                }
                if (200 !== result.status) {
                    fail(result.body.message || strings.failed);
                    armMenu();
                    return false;
                }
                store.remove(STATE_KEY);
                store.remove(QUEUE_KEY);
                store.remove(REVOKED_KEY);
                closeMenu();
                wakeNote('');
                releaseAwake();
                say(strings.ended);
                show('idle');
                return true;
            });
        }

        // What a pairing answer leaves on the terminal: the setup on the
        // terminal itself is the only way in (#2780, #2900).
        function keepPairing(body) {
            var state = {
                token: body.token,
                terminal_id: body.terminal_id,
                label: body.label || '',
                bookings: body.bookings || [],
                expires_at: body.expires_at,
                expires_label: body.expires_label || '',
                keys: body.keys || {},
                join_key: body.join_key || ''
            };
            if (!store.set(STATE_KEY, JSON.stringify(state))) {
                say('');
                fail(strings.storage);
                return null;
            }
            say(strings.paired);
            showReady(state);
            refreshRevocations();
            refreshSchedule();
            // Readings kept by a terminal told to pair again go out now (#3000).
            sync();
            return state;
        }

        // Setting the terminal up on the terminal itself (#2780, #2900): an
        // operator who may pair terminals unlocks it with their operator code,
        // then pairs it by event (the items ticked) or by place (a GPS
        // location, which the terminal then follows). A pairing code is made
        // and spent on the site; none is shown.
        var setupCode = '';
        var setupMax = 10;
        var setupItems = [];
        var setupLocations = [];
        var setupStrings = strings.setup || {};

        function publicRequest(path, body) {
            return fetchClock(config.rest + path, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'omit',
                body: JSON.stringify(body)
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    return { status: response.status, body: data || {} };
                });
            }, function () {
                return { status: 0, body: { message: strings.failed } };
            });
        }

        function setupError(text) {
            part('setup-error').textContent = text || '';
            part('setup-error').hidden = !text;
        }

        function setupModes() {
            return Array.prototype.slice.call(part('setup-mode').querySelectorAll('input[type="radio"]'));
        }

        function setupMode() {
            var chosen = setupModes().filter(function (radio) { return radio.checked; })[0];
            return chosen && 'event' === chosen.value ? 'event' : 'place';
        }

        function setupChecks() {
            return Array.prototype.slice.call(part('setup-list').querySelectorAll('input[type="checkbox"]'));
        }

        function setupCount() {
            if ('event' !== setupMode()) {
                return;
            }
            var checks = setupChecks();
            var chosen = checks.filter(function (box) { return box.checked; }).length;
            checks.forEach(function (box) {
                box.disabled = box.hasAttribute('data-ffc-terminal-full') || (!box.checked && chosen >= setupMax);
            });
            part('setup-count').textContent = fill(setupStrings.count || '%1$d / %2$d', [chosen, setupMax]);
        }

        // The item the terminal shows before this one, when their hours
        // cross: it waits until that one closes (#2900).
        function overlaps(items) {
            var before = null;
            return items.map(function (item) {
                var earlier = before && Number(item.starts) < Number(before.ends) ? before : null;
                if (!before || Number(item.ends) > Number(before.ends)) {
                    before = item;
                }
                return earlier;
            });
        }

        function setupRow(item, earlier, choosable) {
            var doc = el.ownerDocument;
            var row = doc.createElement('li');
            row.className = 'ffc-terminal-queue-item';
            var holder = doc.createElement(choosable ? 'label' : 'div');
            holder.className = 'ffc-terminal-setup-choice';
            if (choosable) {
                var box = doc.createElement('input');
                box.type = 'checkbox';
                box.value = String(item.id);
                if (item.full) {
                    box.setAttribute('data-ffc-terminal-full', '');
                }
                box.addEventListener('change', setupCount);
                holder.appendChild(box);
            }
            var kind = doc.createElement('span');
            kind.className = 'ffc-terminal-kind ffc-terminal-kind-' + ('form' === item.kind ? 'form' : 'event');
            kind.textContent = 'form' === item.kind ? setupStrings.kindForm : setupStrings.kindEvent;
            var text = doc.createElement('span');
            text.className = 'ffc-terminal-queue-text';
            var name = doc.createElement('strong');
            name.textContent = item.description || '';
            var meta = doc.createElement('span');
            meta.className = 'ffc-terminal-queue-meta';
            meta.textContent = [item.when, item.place, item.full ? setupStrings.full : ''].filter(Boolean).join(' · ');
            text.appendChild(name);
            text.appendChild(meta);
            if (earlier) {
                var warn = doc.createElement('span');
                warn.className = 'ffc-terminal-queue-warn';
                warn.textContent = fill(setupStrings.overlap || '%1$s %2$s', [earlier.description || '', earlier.ends_time || '']);
                text.appendChild(warn);
            }
            holder.appendChild(kind);
            holder.appendChild(text);
            row.appendChild(holder);
            return row;
        }

        function setupLocation() {
            var chosen = part('setup-location').value;
            return setupLocations.filter(function (location) { return location.id === chosen; })[0] || null;
        }

        function renderSetupList() {
            var byPlace = 'place' === setupMode();
            var list = part('setup-list');
            var location = byPlace ? setupLocation() : null;
            var items = byPlace ? (location ? (location.items || []).slice(0, setupMax) : []) : setupItems;
            var earlier = overlaps(items);
            list.textContent = '';
            items.forEach(function (item, index) {
                list.appendChild(setupRow(item, earlier[index], !byPlace));
            });
            part('setup-by-place').hidden = !byPlace;
            part('setup-by-event').hidden = byPlace;
            part('setup-no-location').hidden = !byPlace || setupLocations.length > 0;
            part('setup-count').hidden = byPlace;
            part('setup-list-title').textContent = byPlace ? setupStrings.listPlace : setupStrings.listEvent;
            part('setup-none').textContent = byPlace ? setupStrings.nonePlace : setupStrings.noneEvent;
            part('setup-none').hidden = items.length > 0;
            setupCount();
        }

        function renderSetup(body) {
            setupItems = body.bookings || [];
            setupLocations = body.locations || [];
            var select = part('setup-location');
            select.textContent = '';
            setupLocations.forEach(function (location) {
                var option = el.ownerDocument.createElement('option');
                option.value = String(location.id);
                option.textContent = location.name || String(location.id);
                select.appendChild(option);
            });
            select.disabled = !setupLocations.length;
            // By place when there is a place to pair to, by event otherwise.
            var mode = setupLocations.length ? 'place' : 'event';
            setupModes().forEach(function (radio) {
                radio.checked = radio.value === mode;
            });
            renderSetupList();
        }

        function startSetup(code) {
            fail('');
            return publicRequest('setup/events', { code: code }).then(function (result) {
                if (200 !== result.status) {
                    if ('setup' === screen) {
                        setupError(result.body.message || strings.failed);
                    } else {
                        fail(result.body.message || strings.failed);
                    }
                    return false;
                }
                var fresh = 'setup' !== screen;
                setupCode = code;
                setupMax = result.body.max || 10;
                part('setup-operator').textContent = fill(setupStrings.operator || '%s', [result.body.name || '']);
                setupError('');
                if (fresh) {
                    part('setup-label').value = '';
                    renderSetup(result.body);
                    show('setup');
                }
                return true;
            });
        }

        function finishSetup() {
            var id = device();
            if (!id) {
                setupError(strings.storage);
                return Promise.resolve(null);
            }
            var body = { code: setupCode, device: id, label: part('setup-label').value };
            if ('place' === setupMode()) {
                var location = setupLocation();
                if (!location) {
                    setupError(setupStrings.chooseLocation);
                    return Promise.resolve(null);
                }
                body.location = location.id;
            } else {
                body.bookings = setupChecks().filter(function (box) { return box.checked; }).map(function (box) { return cleanTargetKey(box.value); });
            }
            setupError('');
            part('setup-submit').disabled = true;
            // The key the terminal signs its requests and its sign-up codes
            // with (#2968, #3000): without one it cannot prove it is itself,
            // so it is not paired.
            return loadJoinKey().then(function (made) {
                if (!made) {
                    return { status: 0, body: { message: strings.noKey || strings.failed } };
                }
                body.join_key = joinApi.b64url(made.raw);
                return publicRequest('setup', body);
            }).then(function (result) {
                part('setup-submit').disabled = false;
                if (201 === result.status && result.body.token) {
                    setupCode = '';
                    return keepPairing(result.body);
                }
                setupError(result.body.message || strings.failed);
                return null;
            });
        }

        setupModes().forEach(function (radio) {
            radio.addEventListener('change', function () {
                setupError('');
                renderSetupList();
            });
        });
        part('setup-location').addEventListener('change', renderSetupList);
        part('setup-form').addEventListener('submit', function (event) {
            event.preventDefault();
            finishSetup();
        });
        part('setup-cancel').addEventListener('click', function () {
            setupCode = '';
            show('idle');
        });

        function take(raw) {
            var code = cleanReading(raw);
            if (!code) {
                return null;
            }
            if (0 === code.indexOf(OPERATOR_PREFIX)) {
                return unlock(code);
            }
            if ('setup' === screen) {
                // Only a fresh operator code counts while the operator
                // chooses; anything else read there is ignored (#2900).
                return null;
            }
            if (!current()) {
                // Unpaired: only an operator code does anything (#2900).
                showResult({ status: 'refused', code: 'ffc_terminal_unpaired', message: strings.unpairedRefused });
                return null;
            }
            if ('idle' === screen) {
                showResult({ status: 'refused', code: 'ffc_terminal_idle', message: strings.idleRefused });
                return null;
            }
            if ('paused' === screen) {
                showResult({ status: 'refused', code: 'ffc_terminal_ticket_offline', message: strings.pausedLead });
                return null;
            }
            if ('ticket' === screen) {
                // A QR read before the ticket would expire while the person
                // types it; the ticket comes first (#2893).
                showResult({ status: 'refused', code: 'ffc_terminal_ticket_required', message: strings.ticketFirst });
                return null;
            }
            return read(code);
        }

        part('reading-form').addEventListener('submit', function (event) {
            event.preventDefault();
            var raw = part('reading').value;
            part('reading').value = '';
            take(raw);
        });

        // Camera (#2747) ------------------------------------------------------
        //
        // In a secure context with a camera, where the site allows it; the
        // browser's own reader where it has one, jsQR otherwise. The decision
        // is made from what the browser offers, never from its name.

        var camera = { stream: null, detector: null, timer: null, last: '', lastAt: 0, tried: false, flip: null, activeAt: 0, asleep: false, resume: false };
        var cameraStrings = strings.camera || {};

        function cameraNote(text) {
            part('camera-note').textContent = text || '';
            var unlockNote = part('unlock-camera-note');
            if (unlockNote) {
                unlockNote.textContent = text || '';
            }
        }

        // How codes are read: `native` where the browser reads QR codes by
        // itself (BarcodeDetector), `js` with the vendored jsQR where it
        // cannot (an iPad, an older Android), loaded only then (#3169).
        var reader = null;

        function nativeQr() {
            if (!env.BarcodeDetector) {
                return Promise.resolve(false);
            }
            var formats = env.BarcodeDetector.getSupportedFormats ? env.BarcodeDetector.getSupportedFormats() : Promise.resolve(['qr_code']);
            return Promise.resolve(formats).then(function (list) {
                return (list || []).indexOf('qr_code') >= 0;
            }, function () {
                return false;
            });
        }

        function cameraSupport() {
            if (!env.secure) {
                return Promise.resolve('insecure');
            }
            if (!env.mediaDevices || !env.mediaDevices.getUserMedia) {
                return Promise.resolve('unsupported');
            }
            return nativeQr().then(function (native) {
                if (native) {
                    reader = 'native';
                    return 'ok';
                }
                if (config.jsqr && env.loadScript && env.jsQR) {
                    reader = 'js';
                    return 'ok';
                }
                return 'unsupported';
            });
        }

        // A detector with BarcodeDetector's shape over jsQR: it reads the
        // video's current frame, or a canvas already drawn (the flipped one).
        function jsDetector(decode) {
            var canvas = null;
            return {
                detect: function (source) {
                    var image = source;
                    if (!source || !source.getContext) {
                        canvas = canvas || el.ownerDocument.createElement('canvas');
                        image = frame(canvas, false);
                    }
                    var context = image && image.getContext ? image.getContext('2d') : null;
                    if (!context || !image.width || !image.height) {
                        return Promise.resolve([]);
                    }
                    var pixels = context.getImageData(0, 0, image.width, image.height);
                    var code = decode(pixels.data, pixels.width, pixels.height, { inversionAttempts: 'attemptBoth' });
                    return Promise.resolve(code && code.data ? [{ rawValue: code.data }] : []);
                }
            };
        }

        var detectorReady = null;

        // The detector the camera reads with, made once. jsQR is fetched the
        // first time; the worker keeps its file for a terminal offline.
        function makeDetector() {
            if ('native' === reader) {
                return Promise.resolve(new env.BarcodeDetector({ formats: ['qr_code'] }));
            }
            if (!detectorReady) {
                detectorReady = Promise.resolve(env.loadScript(config.jsqr)).then(function () {
                    var decode = env.jsQR();
                    if ('function' !== typeof decode) {
                        throw new Error('jsQR');
                    }
                    return jsDetector(decode);
                });
                detectorReady.catch(function () {
                    detectorReady = null;
                });
            }
            return detectorReady;
        }

        // The viewfinder is one element that moves to the screen in front
        // (#2786), so the stream keeps playing and the pairing, presence and
        // unlock screens all read with it.
        function placeCamera() {
            var slot = el.querySelector('[data-ffc-terminal-camera-slot="' + screen + '"]');
            var viewfinder = part('viewfinder');
            if (slot && viewfinder.parentNode !== slot) {
                slot.appendChild(viewfinder);
                var video = part('camera-video');
                if (camera && camera.stream && video.play) {
                    Promise.resolve(video.play()).catch(function () { return null; });
                }
            }
            var arts = el.querySelectorAll('[data-ffc-terminal-camera-art]');
            var on = !!(camera && camera.stream);
            for (var i = 0; i < arts.length; i++) {
                arts[i].hidden = on;
            }
            // Every screen that reads lays the camera out the same way, beside
            // its text and at one size (#3015).
            var readers = el.querySelectorAll('.ffc-terminal-read-layout');
            for (var j = 0; j < readers.length; j++) {
                readers[j].classList.toggle('has-camera', on);
            }
            // The operator area offers the camera while it is off (#3015).
            var unlockCamera = part('unlock-camera');
            if (unlockCamera) {
                unlockCamera.hidden = on || !config.camera;
                unlockCamera.disabled = part('camera-start').disabled;
                part('unlock-camera-note').hidden = on || !config.camera || '' === part('camera-note').textContent;
            }
        }

        function cameraLayout(on) {
            part('viewfinder').hidden = !on;
            part('art').hidden = on;
            part('camera-tips').hidden = !on;
            placeCamera();
            part('ready-title').textContent = on ? strings.cameraTitle : strings.readyTitle;
            part('ready-lead').textContent = on ? strings.cameraLead : strings.readyLead;
            updateQueue();
        }

        // What the browser says of the camera permission (#2954): granted,
        // prompt or denied, or `unknown` where it cannot be asked (an older
        // Safari, Firefox), which keeps the camera starting by itself.
        function cameraPermission() {
            var permissions = env.permissions;
            if (!permissions || typeof permissions.query !== 'function') {
                return Promise.resolve('unknown');
            }
            try {
                return Promise.resolve(permissions.query({ name: 'camera' })).then(function (status) {
                    return status && status.state ? String(status.state) : 'unknown';
                }, function () {
                    return 'unknown';
                });
            } catch (e) {
                return Promise.resolve('unknown');
            }
        }

        // The platform's part of a how-to key: Ios, Android or Desktop, then
        // App on a phone or tablet running the installed app, which has no
        // address bar to reach the site's settings through.
        function platformKey() {
            var ua = String(env.userAgent || '');
            var os = /iPad|iPhone|iPod/.test(ua) || (/Macintosh/.test(ua) && env.touchPoints > 1)
                ? 'Ios'
                : (/Android/i.test(ua) ? 'Android' : 'Desktop');
            var installed = typeof env.standalone === 'function' && env.standalone();
            return 'Desktop' !== os && installed ? os + 'App' : os;
        }

        // A refused camera, with where to allow it again on this device.
        function cameraDenied() {
            var how = cameraStrings.how || {};
            var key = platformKey();
            var step = how[key] || how[key.replace(/App$/, '')] || '';
            return [cameraStrings.denied || '', step].filter(Boolean).join(' ');
        }

        function stopCamera() {
            if (camera.timer) {
                env.clearTimeout(camera.timer);
                camera.timer = null;
            }
            if (camera.stream) {
                camera.stream.getTracks().forEach(function (track) { track.stop(); });
                camera.stream = null;
            }
            var video = part('camera-video');
            video.srcObject = null;
            cameraLayout(false);
            part('camera-stop').hidden = true;
            part('camera-start').hidden = false;
            cameraNote(cameraStrings.ready);
        }

        // The current frame drawn on a canvas, flipped left to right or
        // not; null where the browser has no 2D canvas.
        function frame(canvas, flipped) {
            var video = part('camera-video');
            var width = video.videoWidth || 0;
            var height = video.videoHeight || 0;
            var context = width && height && canvas.getContext ? canvas.getContext('2d') : null;
            if (!context) {
                return null;
            }
            canvas.width = width;
            canvas.height = height;
            context.setTransform(flipped ? -1 : 1, 0, 0, 1, flipped ? width : 0, 0);
            context.drawImage(video, 0, 0, width, height);
            context.setTransform(1, 0, 0, 1, 0, 0);
            return canvas;
        }

        // Some front cameras hand over frames already mirrored, which no QR
        // reader reads (#2786): a frame that yields nothing is read again
        // flipped back.
        function detectFrame() {
            return Promise.resolve(camera.detector.detect(part('camera-video'))).then(function (codes) {
                if (codes && codes.length) {
                    return codes;
                }
                camera.flip = camera.flip || el.ownerDocument.createElement('canvas');
                var flipped = frame(camera.flip, true);
                return flipped ? camera.detector.detect(flipped) : codes;
            });
        }

        // A code read: the screen flashes and shows the frame it came from,
        // the right way round, then the code is handled (#2786).
        function capture() {
            var still = part('camera-still');
            var shown = frame(still, false);
            still.hidden = !shown;
            var viewfinder = part('viewfinder');
            viewfinder.classList.remove('is-captured');
            // Read the layout so the flash restarts on a second capture.
            void viewfinder.offsetWidth;
            viewfinder.classList.add('is-captured');
            return new Promise(function (resolve) {
                env.setTimeout(function () {
                    viewfinder.classList.remove('is-captured');
                    still.hidden = true;
                    resolve();
                }, CAPTURE_MS);
            });
        }

        // What a code read by the camera does: what a typed one does.
        function handle(raw) {
            return take(raw);
        }

        function scan() {
            camera.timer = null;
            if (!camera.stream || !camera.detector) {
                return Promise.resolve(null);
            }
            return detectFrame().then(function (codes) {
                var raw = codes && codes.length ? String(codes[0].rawValue || '') : '';
                var at = env.now();
                if (raw && (raw !== camera.last || at - camera.lastAt >= CAMERA_REPEAT_MS)) {
                    camera.last = raw;
                    camera.lastAt = at;
                    camera.activeAt = at;
                    return capture().then(function () {
                        return handle(raw);
                    });
                }
                return null;
            }, function () {
                return null;
            }).then(function (taken) {
                if (camera.stream && 'ready' === screen && env.now() - camera.activeAt >= CAMERA_IDLE_MS) {
                    sleepCamera();
                } else if (camera.stream) {
                    camera.timer = env.setTimeout(scan, CAMERA_SCAN_MS);
                }
                return taken;
            });
        }

        // A minute without a code on the reading screen: the camera rests and
        // the button brings it back (#2838).
        function sleepCamera() {
            stopCamera();
            camera.asleep = true;
            cameraNote(cameraStrings.asleep || cameraStrings.ready);
            focusReading();
        }

        // A screen that reads nothing with the camera turns it off; it comes
        // back by itself on the next screen that does (#2838).
        function restCamera(view) {
            if (CAMERA_SCREENS.indexOf(view) >= 0 || 'result' === view) {
                return;
            }
            if (camera.stream) {
                stopCamera();
                camera.resume = true;
            }
            if (camera.asleep) {
                camera.asleep = false;
                camera.resume = true;
            }
        }

        function startCamera() {
            part('camera-start').disabled = true;
            var failed = function () {
                part('camera-start').disabled = false;
                cameraNote(cameraStrings.failed);
                return false;
            };
            return makeDetector().then(function (detector) {
                return env.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false }).then(function (stream) {
                    camera.stream = stream;
                    camera.detector = detector;
                    camera.activeAt = env.now();
                    camera.asleep = false;
                    camera.resume = false;
                    var video = part('camera-video');
                    video.srcObject = stream;
                    cameraLayout(true);
                    part('camera-start').hidden = true;
                    part('camera-start').disabled = false;
                    part('camera-stop').hidden = false;
                    cameraNote(cameraStrings.reading);
                    return Promise.resolve(video.play ? video.play() : null).catch(function () { return null; }).then(function () {
                        camera.timer = env.setTimeout(scan, CAMERA_SCAN_MS);
                        if ('ready' === screen || 'unlock' === screen) {
                            // A tap on the button took the focus: the reader types
                            // into the reading field again.
                            focusReading();
                        }
                        return true;
                    });
                }, function (error) {
                    part('camera-start').disabled = false;
                    cameraNote(error && 'NotAllowedError' === error.name ? cameraDenied() : cameraStrings.failed);
                    return false;
                });
            }, failed);
        }

        // With the camera allowed and supported, the ready screen reads with
        // it from the start (#2780); the button stays for a refused or failed
        // start, which the browser only retries on a gesture. A camera not
        // yet allowed is not started by itself (#2954): the note says why
        // the camera is wanted, and the browser asks on the operator's tap,
        // where its question has a reason in front of it. A refused one says
        // where to allow it again.
        function autoCamera() {
            if (!config.camera || camera.stream || camera.asleep || (camera.tried && !camera.resume)) {
                return Promise.resolve(false);
            }
            return cameraReady.then(function (support) {
                if ('ok' !== support || camera.stream || camera.asleep || (camera.tried && !camera.resume) || CAMERA_SCREENS.indexOf(screen) < 0) {
                    return false;
                }
                return cameraPermission().then(function (state) {
                    if (camera.stream || camera.asleep || (camera.tried && !camera.resume) || CAMERA_SCREENS.indexOf(screen) < 0) {
                        return false;
                    }
                    camera.tried = true;
                    camera.resume = false;
                    if ('prompt' === state) {
                        cameraNote(cameraStrings.ask || cameraStrings.ready);
                        return false;
                    }
                    if ('denied' === state) {
                        cameraNote(cameraDenied());
                        return false;
                    }
                    return startCamera();
                });
            });
        }

        var cameraReady = Promise.resolve(null);
        if (config.camera) {
            part('camera').hidden = false;
            part('camera-start').addEventListener('click', startCamera);
            part('camera-stop').addEventListener('click', stopCamera);
            cameraReady = cameraSupport().then(function (support) {
                part('camera-start').disabled = 'ok' !== support;
                cameraNote('ok' === support ? cameraStrings.ready : cameraStrings[support]);
                return support;
            });
        }

        part('menu-close').addEventListener('click', closeMenu);
        part('queue-open-add').addEventListener('click', openAdd);
        addModes().forEach(function (radio) {
            radio.addEventListener('change', function () {
                armMenu();
                renderAddMode();
            });
        });
        part('queue-add-location').addEventListener('change', function () {
            armMenu();
            renderAddMode();
        });
        part('queue-follow').addEventListener('click', followPlace);
        part('queue-close-add').addEventListener('click', function () {
            armMenu();
            part('queue-add').hidden = true;
        });
        part('lock').addEventListener('click', askUnlock);
        part('unlock-cancel').addEventListener('click', leaveUnlock);
        if (config.camera) {
            // The tap restarts the wait, so the operator has its whole time
            // to show the code once the camera is on (#3015).
            part('unlock-camera').addEventListener('click', function () {
                askUnlock();
                startCamera().then(placeCamera);
            });
        }
        part('menu-end').addEventListener('click', function () {
            part('menu-ask').hidden = true;
            part('menu-confirm').hidden = false;
            part('menu-keep').focus();
            armMenu();
        });
        part('menu-keep').addEventListener('click', function () {
            part('menu-confirm').hidden = true;
            part('menu-ask').hidden = false;
            part('menu-end').focus();
            armMenu();
        });
        part('menu-confirm-end').addEventListener('click', endSelf);
        part('menu-sync').addEventListener('click', function () {
            armMenu();
            sync().then(function (sent) {
                say(sent < 0 ? strings.failed : String(strings.sent || '%d').replace('%d', String(Math.max(0, sent))));
            });
        });

        // The pairing ends on its own two hours after the last event; the
        // page notices without waiting for the next reading.
        env.setInterval(function () {
            if (store.get(STATE_KEY) && !current()) {
                expire();
            }
        }, EXPIRY_CHECK_MS);

        env.setInterval(sync, SYNC_MS);
        // The clock in the header, and the countdown to the next check-in.
        env.setInterval(function () {
            tickClock();
            if ('between' === screen) {
                followPlan();
            }
            if ('join' === screen) {
                joinLeft();
            }
        }, 1000);
        // The schedule follows a change made in the app or the admin, and
        // the event shown follows the clock between two answers.
        env.setInterval(function () {
            refreshSchedule();
            followPlan();
            keepAwake();
        }, SYNC_MS);
        if (env.onVisible) {
            env.onVisible(keepAwake);
        }
        env.setInterval(refreshRevocations, REVOCATIONS_MS);
        if (env.onOnline) {
            env.onOnline(function () {
                offlineNote();
                followPlan();
                sync();
                refreshRevocations();
                refreshSchedule();
            });
        }

        if (env.onOffline) {
            env.onOffline(function () {
                offlineNote();
                followPlan();
            });
        }

        var state = current();
        if (state) {
            showReady(state);
            refreshRevocations();
            refreshSchedule();
            sync();
        } else {
            if (store.get(STATE_KEY)) {
                store.remove(STATE_KEY);
                fail(strings.expired);
            }
            // Left by the pairing codes this terminal no longer takes (#2900).
            store.remove(LOCK_KEY);
            show('idle');
        }

        // The terminal started (#2910): the note the markup shows until then
        // tells a terminal whose script failed that it did not start.
        var boot = el.querySelector('[data-ffc-terminal-part="boot"]');
        if (boot) {
            boot.hidden = true;
        }

        env.setInterval(function () {
            if (env.now() - bootedAt >= DAILY_RELOAD_AFTER_MS && DAILY_RELOAD_HOUR === new Date(env.now()).getHours()) {
                reloadIfQuiet();
            }
        }, DAILY_CHECK_MS);

        return { read: read, unlock: unlock, endSelf: endSelf, closeMenu: closeMenu, openAdd: openAdd, saveEvents: saveEvents, startSetup: startSetup, finishSetup: finishSetup, state: current, sync: sync, queue: queue, refreshRevocations: refreshRevocations, refreshSchedule: refreshSchedule, keepAwake: keepAwake, deviceCheck: deviceCheck, askUnlock: askUnlock, screen: function () { return screen; }, camera: { ready: cameraReady, start: startCamera, stop: stopCamera, scan: scan } };
    }

    /**
     * Register the worker that keeps the page shell (#2783), then hand it the
     * addresses this page loaded, which are the exact versions to keep. No
     * worker where the site offers none (the query form) or the browser has
     * none; a failure leaves the page working online as before.
     *
     * @param {object} config ffcTerminal.
     * @param {object} env    navigator.serviceWorker and the page's asset addresses.
     * @returns {Promise<boolean>} Whether the shell was handed over.
     */
    function registerShell(config, env) {
        var container = env && env.serviceWorker;
        if (!config || !config.worker || !container || !env.secure) {
            return Promise.resolve(false);
        }
        return container.register(config.worker).then(function () {
            return container.ready;
        }).then(function (registration) {
            var worker = registration && registration.active;
            if (!worker) {
                return false;
            }
            worker.postMessage({ type: 'ffc-terminal-keep', urls: env.assets() });
            return true;
        }).catch(function () {
            return false;
        });
    }

    /**
     * Whether the page runs as the installed app (#2954): a standalone or
     * fullscreen window, or iOS's `navigator.standalone`. There is no
     * address bar there, so a refused camera names the app's own path.
     *
     * @param {Window} view The window.
     * @returns {boolean}
     */
    function installedApp(view) {
        try {
            return true === view.navigator.standalone
                || (typeof view.matchMedia === 'function' && (view.matchMedia('(display-mode: standalone)').matches || view.matchMedia('(display-mode: fullscreen)').matches));
        } catch (e) {
            return false;
        }
    }

    /**
     * Keeps the terminal exactly as tall as the window (#3017). Run
     * fullscreen on Android, Chrome does not always recompute `dvh` when
     * the system bars come and go, so the page stayed taller than the
     * screen and the footer sat below it. The measured height is written
     * to `--ffc-terminal-height`, which the stylesheet reads before its
     * `100dvh` fallback, and is measured again on every change of size.
     *
     * @param {Window} view The window.
     * @returns {function(): number} Measures and writes the height again.
     */
    function fitHeight(view) {
        var docEl = view && view.document && view.document.documentElement;
        if (!docEl || !docEl.style) {
            return function () { return 0; };
        }
        var fit = function () {
            var viewport = view.visualViewport;
            var height = Math.round(Number(view.innerHeight) || 0);
            if (viewport && Number(viewport.height) > 0 && Number(viewport.height) < height) {
                height = Math.round(Number(viewport.height));
            }
            if (height > 0) {
                docEl.style.setProperty('--ffc-terminal-height', height + 'px');
            }
            return height;
        };
        // Some of these fire before the new size is known; measuring again
        // a moment later catches the settled one.
        var later = function () {
            fit();
            if ('function' === typeof view.setTimeout) {
                view.setTimeout(fit, 250);
            }
        };
        if ('function' === typeof view.addEventListener) {
            view.addEventListener('resize', later);
            view.addEventListener('orientationchange', later);
        }
        if (view.visualViewport && 'function' === typeof view.visualViewport.addEventListener) {
            view.visualViewport.addEventListener('resize', later);
        }
        if ('function' === typeof view.document.addEventListener) {
            view.document.addEventListener('fullscreenchange', later);
            view.document.addEventListener('visibilitychange', later);
        }
        fit();
        return fit;
    }

    root.FFC = root.FFC || {};
    root.FFC.Terminal = {
        fitHeight: fitHeight,
        registerShell: registerShell,
        cleanReading: cleanReading,
        cleanTargetKey: cleanTargetKey,
        clock: clock,
        duration: duration,
        fill: fill,
        installedApp: installedApp,
        newDeviceId: newDeviceId,
        wallClock: wallClock,
        readState: readState,
        start: start,
        targetKey: targetKey,
        whatNow: whatNow
    };

    if (root.document && root.ffcTerminal) {
        var boot = function () {
            var el = root.document.querySelector('[data-ffc-terminal]');
            if (!el) {
                return;
            }
            fitHeight(root);
            start(el, root.ffcTerminal, {
                now: function () { return Date.now(); },
                fetch: root.fetch.bind(root),
                storage: (function () { try { return root.localStorage; } catch (e) { return null; } })(),
                crypto: root.crypto,
                setInterval: root.setInterval.bind(root),
                clearInterval: root.clearInterval.bind(root),
                setTimeout: root.setTimeout.bind(root),
                clearTimeout: root.clearTimeout.bind(root),
                reload: function () { root.location.reload(); },
                subtle: root.crypto && root.crypto.subtle,
                verifier: root.FFC.PresenceVerifier,
                join: root.FFC.TerminalJoin,
                qrcodegen: root.qrcodegen,
                indexedDB: (function () { try { return root.indexedDB; } catch (e) { return null; } })(),
                online: function () { return false !== root.navigator.onLine; },
                secure: !!root.isSecureContext,
                BarcodeDetector: root.BarcodeDetector,
                jsQR: function () { return root.jsQR; },
                loadScript: function (src) {
                    return new Promise(function (resolve, reject) {
                        var tag = root.document.createElement('script');
                        tag.src = src;
                        tag.async = true;
                        tag.onload = resolve;
                        tag.onerror = reject;
                        root.document.head.appendChild(tag);
                    });
                },
                mediaDevices: root.navigator.mediaDevices,
                permissions: root.navigator.permissions,
                touchPoints: root.navigator.maxTouchPoints || 0,
                standalone: function () { return installedApp(root); },
                onOnline: function (fn) { root.addEventListener('online', fn); },
                onOffline: function (fn) { root.addEventListener('offline', fn); },
                wakeLock: root.navigator.wakeLock,
                userAgent: root.navigator.userAgent,
                view: root,
                visible: function () { return 'visible' === root.document.visibilityState; },
                onVisible: function (fn) {
                    root.document.addEventListener('visibilitychange', function () {
                        if ('visible' === root.document.visibilityState) {
                            fn();
                        }
                    });
                }
            });
            registerShell(root.ffcTerminal, {
                serviceWorker: root.navigator.serviceWorker,
                secure: !!root.isSecureContext,
                assets: function () {
                    var urls = [root.location.href];
                    // The QR reader is loaded only where the browser has none,
                    // so it is kept here for a terminal that goes offline.
                    if (root.ffcTerminal && root.ffcTerminal.jsqr) {
                        urls.push(root.ffcTerminal.jsqr);
                    }
                    var nodes = root.document.querySelectorAll('link[rel="stylesheet"][href], link[rel="manifest"][href], script[src]');
                    for (var i = 0; i < nodes.length; i++) {
                        urls.push(nodes[i].href || nodes[i].src);
                    }
                    return urls;
                }
            });
        };
        if ('loading' === root.document.readyState) {
            root.document.addEventListener('DOMContentLoaded', boot);
        } else {
            boot();
        }
    }
}(typeof window !== 'undefined' ? window : this));
