/**
 * Certificates screen of the installable app (#2781).
 *
 * Reads `user/certificates`, the route the dashboard reads, and draws two
 * numbers, the newest certificate as a card and the rest as rows grouped by
 * year (#3222), with Site PWA's screen components. The search filters by
 * course or code as the person types, without a request.
 *
 * @since 7.0.0
 */
(function (root) {
    'use strict';

    /**
     * Fill %s placeholders in order.
     *
     * @param {string} text Template.
     * @return {string}
     */
    function format(text) {
        var args = Array.prototype.slice.call(arguments, 1);
        var next = 0;
        return String(text).replace(/%s/g, function () {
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
     * A certificate's address: inside the app when the verification page
     * opens there (#2950), so it shows without the site's theme. The token
     * travels in the fragment, which the app's address keeps.
     *
     * @param {Object} config Screen config.
     * @param {string} url    The certificate's link on the site.
     * @return {{href: string, inApp: boolean}}
     */
    function certificateLink(config, url) {
        var verify = config.verify || {};
        if (verify.page && verify.app && verify.app !== verify.page && url.indexOf(verify.page) === 0) {
            return { href: verify.app + url.slice(verify.page.length), inApp: true };
        }
        return { href: url, inApp: false };
    }

    function openLink(node, config, url) {
        var link = certificateLink(config, url);
        node.href = link.href;
        if (!link.inApp) {
            node.target = '_blank';
            node.rel = 'noopener';
        }
    }

    function Screen(node, config, deps) {
        this.node = node;
        this.config = config;
        this.fetch = deps.fetch;
        this.now = deps.now;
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

    Screen.prototype.show = function (name, visible) {
        var node = this.part(name);
        if (node) {
            node.hidden = !visible;
        }
    };

    Screen.prototype.start = function () {
        var self = this;
        var strings = self.config.strings;
        var search = self.part('search');
        if (search) {
            search.addEventListener('input', function () {
                self.draw();
            });
        }
        self.say(strings.loading);
        return Promise.resolve().then(function () {
            return self.fetch(self.config.rest, {
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': self.config.nonce }
            });
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('request failed');
            }
            return response.json();
        }).then(function (data) {
            self.items = (data && Array.isArray(data.certificates) ? data.certificates : []).slice().sort(function (x, y) {
                return (Number(y.submission_date_raw) || 0) - (Number(x.submission_date_raw) || 0);
            });
            self.say('');
            self.totals();
            self.draw();
        }).catch(function () {
            self.say(strings.failed);
        });
    };

    /**
     * The year a certificate was issued, in the site's timezone.
     *
     * @param {Object} item Certificate.
     * @return {string}
     */
    function yearOf(item) {
        var day = String(item.submission_day || '');
        return /^\d{4}-/.test(day) ? day.slice(0, 4) : '';
    }

    /**
     * The two numbers: certificates issued, and issued this year. The
     * workload is free text per form, so it is not summed (#3222).
     */
    Screen.prototype.totals = function () {
        var year = String(new Date(this.now()).getFullYear());
        var total = this.part('total');
        var thisYear = this.part('year');
        if (total) {
            total.textContent = String(this.items.length);
        }
        if (thisYear) {
            thisYear.textContent = String(this.items.filter(function (item) {
                return yearOf(item) === year;
            }).length);
        }
        var any = this.items.length > 0;
        this.show('stats', any);
        this.show('search-box', any);
        this.show('empty', !any);
    };

    Screen.prototype.matching = function () {
        var search = this.part('search');
        var query = search ? search.value.trim().toLowerCase() : '';
        if (!query) {
            return this.items;
        }
        var compact = query.replace(/[^a-z0-9]/g, '');
        return this.items.filter(function (item) {
            var title = String(item.form_title || '').toLowerCase();
            var code = String(item.auth_code || '').toLowerCase().replace(/[^a-z0-9]/g, '');
            return title.indexOf(query) !== -1 || ('' !== compact && code.indexOf(compact) !== -1);
        });
    };

    /**
     * The newest matching certificate as a card, the rest as rows, grouped
     * by year, newest first; a year with nothing left is not drawn.
     */
    Screen.prototype.draw = function () {
        var strings = this.config.strings;
        var list = this.part('list');
        if (!list) {
            return;
        }
        list.textContent = '';
        if (!this.items.length) {
            return;
        }
        var items = this.matching();
        this.say(items.length ? '' : strings.noMatch);
        var group = null;
        var rows = null;
        var current = null;
        for (var i = 0; i < items.length; i++) {
            var year = yearOf(items[i]);
            if (null === group || year !== current) {
                current = year;
                group = withClass('section', 'ffc-app-certificates-year');
                if (year) {
                    group.appendChild(withClass('h2', 'site-pwa-label', year));
                }
                rows = withClass('ul', 'site-pwa-rows');
                group.appendChild(rows);
                list.appendChild(group);
            }
            var li = withClass('li', '');
            li.appendChild(0 === i ? this.card(items[i]) : this.row(items[i]));
            rows.appendChild(li);
        }
    };

    Screen.prototype.isNew = function (item) {
        var issued = Number(item.submission_date_raw) || 0;
        return issued > 0 && (this.now() / 1000) - issued < this.config.newDays * 86400;
    };

    /**
     * Workload, issue date and code, on one line.
     *
     * @param {Object} item Certificate.
     * @return {string}
     */
    Screen.prototype.line = function (item) {
        var strings = this.config.strings;
        return [
            item.workload || '',
            item.submission_date ? format(strings.issued, item.submission_date) : '',
            item.auth_code ? format(strings.code, item.auth_code) : ''
        ].filter(Boolean).join(' · ');
    };

    /**
     * A row's tile, title, line and, when recent, the New label.
     *
     * @param {HTMLElement} into  Where they go.
     * @param {Object}      item  Certificate.
     * @param {boolean}     muted Older ones take a muted tile.
     */
    Screen.prototype.fill = function (into, item, muted) {
        var tile = withClass('span', 'site-pwa-row-tile' + (muted ? ' site-pwa-row-tile-muted' : ''));
        tile.setAttribute('aria-hidden', 'true');
        tile.appendChild(withClass('span', 'ffc-icon-award'));
        into.appendChild(tile);
        var body = withClass('span', 'site-pwa-row-body');
        body.appendChild(withClass('span', 'site-pwa-row-title', item.form_title || ''));
        body.appendChild(withClass('span', 'site-pwa-row-line', this.line(item)));
        into.appendChild(body);
        if (this.isNew(item)) {
            into.appendChild(withClass('span', 'site-pwa-status site-pwa-status-accent', this.config.strings.new));
        }
    };

    Screen.prototype.card = function (item) {
        var strings = this.config.strings;
        var card = withClass('article', 'ffc-app-certificate-card');
        var head = withClass('div', 'ffc-app-certificate-head');
        this.fill(head, item, false);
        card.appendChild(head);
        var actions = withClass('div', 'site-pwa-actions');
        if (item.pdf_url) {
            var open = withClass('a', 'site-pwa-button ffc-icon-download', strings.open);
            openLink(open, this.config, item.pdf_url);
            // No Share: the certificate travels as the downloaded file,
            // never as its address (#2946).
            actions.appendChild(open);
        } else {
            actions.appendChild(withClass('p', 'ffc-app-certificate-note', strings.noAccess));
        }
        card.appendChild(actions);
        return card;
    };

    Screen.prototype.row = function (item) {
        var row = withClass(item.pdf_url ? 'a' : 'div', 'site-pwa-row');
        if (item.pdf_url) {
            openLink(row, this.config, item.pdf_url);
        }
        this.fill(row, item, !this.isNew(item));
        if (item.pdf_url && !this.isNew(item)) {
            var chevron = withClass('span', 'ffc-app-certificate-chevron');
            chevron.classList.add('ffc-icon-chevron-right');
            row.appendChild(chevron);
        }
        return row;
    };

    /**
     * Start every Certificates screen on the page.
     *
     * @param {Object} [deps] Test seams: fetch, now.
     * @return {Screen[]}
     */
    function boot(deps) {
        var config = root.ffcAppCertificates;
        if (!config) {
            return [];
        }
        deps = deps || {};
        var options = {
            fetch: deps.fetch || root.fetch.bind(root),
            now: deps.now || Date.now
        };
        return Array.prototype.map.call(root.document.querySelectorAll('[data-ffc-app-certificates]'), function (node) {
            var screen = new Screen(node, config, options);
            screen.start();
            return screen;
        });
    }

    root.FFC = root.FFC || {};
    root.FFC.AppCertificates = { boot: boot };

    if ('loading' === root.document.readyState) {
        root.document.addEventListener('DOMContentLoaded', function () { boot(); });
    } else {
        boot();
    }
}(window));
