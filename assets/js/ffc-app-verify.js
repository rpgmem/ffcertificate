/**
 * "Verify a certificate" screen of the installable app (#3156).
 *
 * Reads the QR code through Site PWA's `SitePwa.scan()` (#3163): the app's
 * own camera dialog, with the browser's BarcodeDetector where there is one
 * and the app's bundled decoder elsewhere, so an iPhone reads codes too. A
 * code that points at this site's verification page opens on the app's
 * verification address with the same token, so the certificate shows inside
 * the app; any other code is refused. Without a camera, or on a Site PWA
 * that predates `scan()`, the screen says so and leaves the typed-code link.
 *
 * @since 7.2.0
 */
(function (root) {
    'use strict';

    /**
     * A path without its trailing slashes, so `/valid` and `/valid/` match.
     *
     * @param {string} path Path.
     * @return {string}
     */
    function bare(path) {
        return String(path).replace(/\/+$/, '');
    }

    /**
     * Where a scanned code opens, or null when it is not a certificate of
     * this site. The host and the path must be the verification page's; the
     * scheme is not compared, because a certificate printed before the site
     * moved to HTTPS still points at it. The code's query and fragment move
     * onto the app's address, which may carry a query of its own.
     *
     * @param {{page: string, app: string}} verify The page and its app address.
     * @param {string} text The code's text.
     * @return {string|null}
     */
    function target(verify, text) {
        if (!verify || !verify.page || 'string' !== typeof text) {
            return null;
        }
        var scanned;
        var page;
        try {
            scanned = new URL(text.trim());
            page = new URL(verify.page);
        } catch (e) {
            return null;
        }
        if (('http:' !== scanned.protocol && 'https:' !== scanned.protocol)
            || scanned.host !== page.host
            || bare(scanned.pathname) !== bare(page.pathname)) {
            return null;
        }
        var out = new URL(verify.app || verify.page);
        scanned.searchParams.forEach(function (value, key) {
            out.searchParams.set(key, value);
        });
        out.hash = scanned.hash;
        return out.toString();
    }

    /**
     * One screen.
     *
     * @param {HTMLElement} node   The screen's root.
     * @param {Object}      config `ffcAppVerify`.
     * @param {Object}      deps   Browser seams.
     */
    function Screen(node, config, deps) {
        this.node = node;
        this.config = config;
        this.deps = deps;
    }

    Screen.prototype.part = function (name) {
        return this.node.querySelector('[data-ffc-app-part="' + name + '"]');
    };

    Screen.prototype.say = function (key) {
        var status = this.part('status');
        if (status) {
            status.textContent = (this.config.strings || {})[key] || '';
        }
    };

    Screen.prototype.retryShown = function (shown) {
        var retry = this.part('retry');
        if (retry) {
            retry.hidden = !shown;
        }
    };

    /**
     * Read one code through the app's camera dialog and act on it, or say
     * why the phone cannot.
     *
     * @return {Promise<void>}
     */
    Screen.prototype.start = function () {
        var self = this;
        self.retryShown(false);
        if ('function' !== typeof self.deps.scan) {
            self.say('unsupported');
            return Promise.resolve();
        }
        self.say('scanning');
        return Promise.resolve(self.deps.scan({ hint: (self.config.strings || {}).scanning || '' }))
            .then(function (result) {
                if (result && result.ok) {
                    self.follow(result.value && result.value.text);
                    return;
                }
                var error = result && result.error;
                if ('unsupported' === error) {
                    self.say('unsupported');
                    return;
                }
                // Closing the dialog is the person's choice: no message, only Scan again.
                self.say('cancelled' === error ? '' : 'denied');
                self.retryShown(true);
            }, function () {
                self.say('denied');
                self.retryShown(true);
            });
    };

    /**
     * Open a scanned code inside the app, or refuse it.
     *
     * @param {string} text The code's text.
     */
    Screen.prototype.follow = function (text) {
        var href = target(this.config.verify, text);
        if (null === href) {
            this.say('foreign');
            this.retryShown(true);
            return;
        }
        this.say('opening');
        this.deps.navigate(href);
    };

    /**
     * Start every screen on the page.
     *
     * @param {Object} [deps] Seams for the tests.
     * @return {Screen[]}
     */
    function boot(deps) {
        var config = root.ffcAppVerify;
        if (!config) {
            return [];
        }
        deps = deps || {};
        var app = root.SitePwa || {};
        var options = {
            scan: 'scan' in deps ? deps.scan : ('function' === typeof app.scan ? app.scan : null),
            navigate: deps.navigate || function (href) { root.location.assign(href); }
        };
        return Array.prototype.map.call(root.document.querySelectorAll('[data-ffc-app-verify]'), function (node) {
            var screen = new Screen(node, config, options);
            var retry = screen.part('retry');
            if (retry) {
                retry.addEventListener('click', function () { screen.start(); });
            }
            screen.start();
            return screen;
        });
    }

    root.FFC = root.FFC || {};
    root.FFC.AppVerify = { boot: boot, target: target };

    if ('loading' === root.document.readyState) {
        root.document.addEventListener('DOMContentLoaded', function () { boot(); });
    } else {
        boot();
    }
}(window));
