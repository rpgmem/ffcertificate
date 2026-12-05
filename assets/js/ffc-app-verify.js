/**
 * "Verify a certificate" screen of the installable app (#3156).
 *
 * Reads the QR code through Site PWA's `SitePwa.scan()` (#3163): the app's
 * own camera dialog, with the browser's BarcodeDetector where there is one
 * and the app's bundled decoder elsewhere, so an iPhone reads codes too. A
 * Site PWA that predates `scan()` leaves the screen's own reader, which
 * needs the browser's detector. A code that points at this site's
 * verification page opens on the app's verification address with the same
 * token, so the certificate shows inside the app; any other code is
 * refused. Without a camera, or a reader, the screen says so and leaves the
 * typed-code link.
 *
 * @since 7.2.0
 */
(function (root) {
    'use strict';

    /**
     * How often a frame is read, in milliseconds.
     */
    var EVERY = 250;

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
        this.stream = null;
        this.timer = null;
        this.detector = null;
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
     * Open the camera and start reading, or say why it cannot.
     *
     * @return {Promise<void>}
     */
    Screen.prototype.start = function () {
        var self = this;
        if ('function' === typeof self.deps.scan) {
            return self.startInApp();
        }
        var Detector = self.deps.BarcodeDetector;
        var media = self.deps.mediaDevices;
        self.retryShown(false);
        if ('function' !== typeof Detector || !media || 'function' !== typeof media.getUserMedia) {
            self.say('unsupported');
            return Promise.resolve();
        }
        self.say('starting');
        return Promise.resolve()
            .then(function () {
                return 'function' === typeof Detector.getSupportedFormats ? Detector.getSupportedFormats() : ['qr_code'];
            })
            .then(function (formats) {
                if (formats.indexOf('qr_code') < 0) {
                    throw new Error('unsupported');
                }
                self.detector = new Detector({ formats: ['qr_code'] });
                return media.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
            })
            .then(function (stream) {
                self.stream = stream;
                var video = self.part('video');
                var camera = self.part('camera');
                if (camera) {
                    camera.hidden = false;
                }
                if (video) {
                    video.srcObject = stream;
                    var playing = video.play();
                    if (playing && 'function' === typeof playing.catch) {
                        playing.catch(function () {});
                    }
                }
                self.say('scanning');
                self.schedule();
            })
            .catch(function (error) {
                self.stop();
                self.say(error && 'unsupported' === error.message ? 'unsupported' : 'denied');
                if (!(error && 'unsupported' === error.message)) {
                    self.retryShown(true);
                }
            });
    };

    /**
     * Read one code through the app's camera dialog and act on it.
     *
     * @return {Promise<void>}
     */
    Screen.prototype.startInApp = function () {
        var self = this;
        self.retryShown(false);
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

    Screen.prototype.schedule = function () {
        var self = this;
        self.timer = self.deps.setTimeout(function () {
            self.timer = null;
            self.read();
        }, EVERY);
    };

    /**
     * Read one frame and act on the first QR code in it.
     *
     * @return {Promise<void>}
     */
    Screen.prototype.read = function () {
        var self = this;
        if (!self.stream || !self.detector) {
            return Promise.resolve();
        }
        return Promise.resolve(self.detector.detect(self.part('video')))
            .then(function (codes) {
                if (!self.stream) {
                    return;
                }
                var code = codes && codes[0];
                if (!code) {
                    self.schedule();
                    return;
                }
                self.stop();
                self.follow(code.rawValue);
            })
            .catch(function () {
                // A frame the detector could not take (the video not ready yet).
                if (self.stream) {
                    self.schedule();
                }
            });
    };

    /**
     * Stop reading and release the camera, so its light goes off.
     */
    Screen.prototype.stop = function () {
        if (null !== this.timer) {
            this.deps.clearTimeout(this.timer);
            this.timer = null;
        }
        if (this.stream) {
            this.stream.getTracks().forEach(function (track) {
                track.stop();
            });
            this.stream = null;
        }
        var camera = this.part('camera');
        if (camera) {
            camera.hidden = true;
        }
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
        var nav = root.navigator || {};
        var app = root.SitePwa || {};
        var options = {
            scan: 'scan' in deps ? deps.scan : ('function' === typeof app.scan ? app.scan : null),
            BarcodeDetector: 'BarcodeDetector' in deps ? deps.BarcodeDetector : root.BarcodeDetector,
            mediaDevices: 'mediaDevices' in deps ? deps.mediaDevices : nav.mediaDevices,
            navigate: deps.navigate || function (href) { root.location.assign(href); },
            setTimeout: deps.setTimeout || root.setTimeout.bind(root),
            clearTimeout: deps.clearTimeout || root.clearTimeout.bind(root)
        };
        return Array.prototype.map.call(root.document.querySelectorAll('[data-ffc-app-verify]'), function (node) {
            var screen = new Screen(node, config, options);
            var retry = screen.part('retry');
            if (retry) {
                retry.addEventListener('click', function () { screen.start(); });
            }
            // Leaving the screen, or the app going to the background, frees the camera.
            root.addEventListener('pagehide', function () { screen.stop(); });
            root.document.addEventListener('visibilitychange', function () {
                if ('hidden' === root.document.visibilityState && screen.stream) {
                    screen.stop();
                    screen.retryShown(true);
                }
            });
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
