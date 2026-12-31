/**
 * FFC Core Module
 * v3.1.0 - Added centralized helpers
 *
 * Global namespace initialization and shared constants
 * This file should be loaded FIRST before all other FFC modules
 *
 * Changelog:
 * v3.1.0: Added FFC.ajax() and FFC.toggleFields() centralized helpers
 * v3.0.0: Modular Architecture
 *
 * @since 3.0.0
 */

(function(window) {
    'use strict';

    /**
     * What each message kind puts on the message and on its control (#1844).
     * The classes are written out whole so a scan for who emits them finds
     * them; `Core\FieldMessage` carries the same map for the server side.
     */
    var FIELD_KINDS = {
        error: { message: 'is-error', icon: 'ffc-icon-error', control: 'is-invalid', role: 'alert', invalid: true },
        warning: { message: 'is-warning', icon: 'ffc-icon-warning', control: 'is-warning', role: 'status', invalid: false }
    };

    var fieldMessageCount = 0;

    // The sessionStorage key of the notice reloadWithNotice() leaves for the next page.
    var FLASH_KEY = 'ffc-pending-notice';

    /**
     * The message id for a control: `ffc-msg-` plus its id, else its name,
     * with anything an id cannot hold turned into a hyphen — the rule
     * `Core\FieldMessage::id()` applies, so a server-printed message is found.
     */
    function fieldMessageId(key) {
        return 'ffc-msg-' + String(key).replace(/[^A-Za-z0-9_-]/g, '-');
    }

    function controlMessageId(control) {
        var key = control.id || control.getAttribute('name') || '';
        if (!key) {
            fieldMessageCount += 1;
            key = 'field-' + fieldMessageCount;
        }
        return fieldMessageId(key);
    }

    function placeFieldMessage(message, control, options) {
        var within = options.within && jQuery(options.within)[0];
        if (within) {
            within.appendChild(message);
            return;
        }
        var anchor = options.after && jQuery(options.after)[0];
        if (!anchor) {
            anchor = control;
            if (control.type === 'checkbox' || control.type === 'radio') {
                anchor = control.closest('.ffc-radio-group, .ffc-checkbox-group, [role="group"], [role="radiogroup"]')
                    || control.closest('label')
                    || control;
            }
        }
        if (anchor.parentNode) {
            anchor.parentNode.insertBefore(message, anchor.nextSibling);
        }
    }

    function addIdToken(el, attr, id) {
        var tokens = (el.getAttribute(attr) || '').split(/\s+/).filter(Boolean);
        if (tokens.indexOf(id) === -1) {
            tokens.push(id);
        }
        el.setAttribute(attr, tokens.join(' '));
    }

    function removeIdToken(el, attr, id) {
        var tokens = (el.getAttribute(attr) || '').split(/\s+/).filter(function(token) {
            return token && token !== id;
        });
        if (tokens.length) {
            el.setAttribute(attr, tokens.join(' '));
        } else {
            el.removeAttribute(attr);
        }
    }

    /**
     * What the visitor's browser is, asked in one place (#2030).
     *
     * The success card, the pre-flight banners, the GPS timings and the PDF
     * download each used to carry their own copy of these patterns. Every
     * answer reads the user agent at call time, so a test (or a browser that
     * changes it) is answered as it is now. Each test is one capability or
     * one context, never a brand: Samsung Internet is named only because its
     * PDF download needs the placeholder tab.
     */
    var Platform = {
        /** @returns {string} The user agent, or '' where there is none. */
        ua: function() {
            return (typeof navigator !== 'undefined' && navigator.userAgent) || '';
        },

        /**
         * iPhone, iPod or iPad. iPadOS 13+ reports a Mac but has touch.
         *
         * @returns {boolean}
         */
        ios: function() {
            var ua = this.ua();
            return /iPad|iPhone|iPod/.test(ua)
                || (/Macintosh/.test(ua) && typeof navigator !== 'undefined' && navigator.maxTouchPoints > 1);
        },

        /** @returns {'ios'|'android'|'desktop'} */
        os: function() {
            if (this.ios()) {
                return 'ios';
            }
            return /Android/i.test(this.ua()) ? 'android' : 'desktop';
        },

        /**
         * WebKit's rules apply: iOS, where every browser is WebKit, and
         * desktop Safari. Decides the GPS timings.
         *
         * @returns {boolean}
         */
        webkit: function() {
            return this.ios() || /^((?!chrome|android).)*safari/i.test(this.ua());
        },

        /** @returns {boolean} An Android WebView (`; wv)` or `; wv;`). */
        androidWebView: function() {
            var ua = this.ua();
            return /\bwv\)/.test(ua) || /; wv;/.test(ua);
        },

        /**
         * An app's embedded browser: an Android WebView, or an iOS app that
         * adds its own marker to the user agent. Safari and Chrome on iOS
         * match none of these.
         *
         * @returns {boolean}
         */
        inApp: function() {
            var ua = this.ua();
            return this.androidWebView()
                || /(FBAN|FBAV|FBIOS)/i.test(ua)
                || /Instagram/i.test(ua)
                || /TwitterIOS\/|Twitter for iPhone/i.test(ua)
                || /WhatsApp/i.test(ua)
                || /LinkedInApp/i.test(ua)
                || /BytedanceWebView|musical_ly/i.test(ua)
                || /Line\/\d/i.test(ua);
        },

        /** @returns {boolean} Samsung Internet. */
        samsung: function() {
            return /SamsungBrowser/i.test(this.ua());
        },

        /** @returns {boolean} A phone or tablet, by the user agent alone. */
        mobile: function() {
            return /Mobi|Android|iPhone|iPad|iPod/i.test(this.ua());
        },

        /**
         * Opened from the home screen as an installed app (a standalone or
         * fullscreen window, or iOS's `navigator.standalone`), where there
         * is no address bar to reach the site's settings through.
         *
         * @returns {boolean}
         */
        installed: function() {
            try {
                if (typeof navigator !== 'undefined' && true === navigator.standalone) {
                    return true;
                }
                return typeof window.matchMedia === 'function'
                    && (window.matchMedia('(display-mode: standalone)').matches
                        || window.matchMedia('(display-mode: fullscreen)').matches);
            } catch (e) {
                return false;
            }
        },

        /**
         * The key of a how-to string for this platform (#2954): the prefix,
         * then `Ios`, `Android` or `Desktop`, then `App` for a phone or
         * tablet running the installed app, whose settings are reached
         * another way than a browser tab's.
         *
         * @param {string} prefix e.g. `gpsDeniedHow`.
         * @returns {string}
         */
        howKey: function(prefix) {
            var os = this.os();
            var key = prefix + os.charAt(0).toUpperCase() + os.slice(1);
            return 'desktop' !== os && this.installed() ? key + 'App' : key;
        }
    };

    /**
     * Initialize global FFC namespace
     */
    var core = {

        Platform: Platform,

        /**
         * Plugin version
         */
        version: (window.ffcCoreConfig && window.ffcCoreConfig.version) || '0.0.0',
        
        /**
         * Shared configuration.
         *
         * 6.6.3 — `nonce` and `strings` were captured once at IIFE load
         * time, which broke on full-page-cached sites: `ffc-dynamic-fragments.js`
         * refreshes `window.ffcAjax.nonce` to the per-visitor session
         * value AFTER the cached HTML lands, but `FFC.config.nonce` kept
         * the stale snapshot from the cached HTML. `FFC.request` then
         * sent the stale nonce and the server rejected with "Security
         * check failed. Please refresh the page." even on a fresh
         * reload (the cache served the same stale HTML again).
         *
         * Getters here resolve `window.ffcAjax` on every read, so the
         * dynamic-fragments refresh propagates without callers needing
         * to know about it.
         *
         * `ajaxUrl` is a getter for a second reason (#2600): on the public
         * pages `ffcAjax` is localized onto scripts that load after this
         * one, so a value read here fell back to the root path and every
         * request 404'd on a WordPress installed in a subdirectory. It reads
         * `ffcAjax`, then `ffcCoreConfig` (always localized onto this
         * script), then core's `ajaxurl`; an assigned URL wins over all three.
         */
        config: {
            debug: false,
            _ajaxUrl: '',
            get ajaxUrl() {
                return this._ajaxUrl
                    || (window.ffcAjax && window.ffcAjax.ajax_url)
                    || (window.ffcCoreConfig && window.ffcCoreConfig.ajaxUrl)
                    || window.ajaxurl
                    || '';
            },
            set ajaxUrl(url) { this._ajaxUrl = url || ''; },
            get nonce() { return (window.ffcAjax && window.ffcAjax.nonce) || ''; },
            get strings() { return (window.ffcAjax && window.ffcAjax.strings) || {}; }
        },
        
        
        /**
         * Debug logger (only logs if debug mode is enabled)
         * 
         * @param {string} message - Message to log
         * @param {*} data - Optional data to log
         */
        log: function(message, data) {
            if (this.config.debug) {
                if (typeof data !== 'undefined') {
                    console.log('[FFC Debug]', message, data);
                } else {
                    console.log('[FFC Debug]', message);
                }
            }
        },
        
        /**
         * Error logger (always logs)
         * 
         * @param {string} message - Error message
         * @param {*} error - Optional error object
         */
        error: function(message, error) {
            if (typeof error !== 'undefined') {
                console.error('[FFC Error]', message, error);
            } else {
                console.error('[FFC Error]', message);
            }
        },
        
        /**
         * Warning logger (always logs)
         * 
         * @param {string} message - Warning message
         */
        warn: function(message) {
            console.warn('[FFC Warning]', message);
        },
        
        
        /**
         * Get nonce
         * 
         * @return {string} Nonce
         */
        getNonce: function() {
            return this.config.nonce;
        },
        
        /**
         * Get translated string
         *
         * @param {string} key - String key
         * @param {string} defaultValue - Default value if key not found
         * @return {string} Translated string
         */
        getString: function(key, defaultValue) {
            return this.config.strings[key] || defaultValue || key;
        },

        /**
         * Centralized AJAX helper
         *
         * @param {Object} options - AJAX configuration
         * @param {string} options.action - WordPress AJAX action name
         * @param {Object} options.data - Additional data to send
         * @param {Function} options.success - Success callback
         * @param {Function} options.error - Error callback
         * @param {string} options.method - HTTP method (default: 'POST')
         * @param {boolean} options.includeNonce - Include nonce automatically (default: true)
         * @return {jqXHR} jQuery AJAX object
         */
        ajax: function(options) {
            if (!options.action) {
                this.error('FFC.ajax: action parameter is required');
                return;
            }

            var ajaxData = options.data || {};
            ajaxData.action = options.action;

            // Include nonce by default
            if (options.includeNonce !== false && this.config.nonce) {
                ajaxData.nonce = this.config.nonce;
            }

            var ajaxOptions = {
                url: this.config.ajaxUrl,
                type: options.method || 'POST',
                data: ajaxData,
                success: options.success || function() {},
                error: options.error || function(xhr, status, error) {
                    FFC.error('AJAX request failed', {
                        action: options.action,
                        status: status,
                        error: error
                    });
                }
            };

            this.log('AJAX request', { action: options.action, data: ajaxData });

            return jQuery.ajax(ajaxOptions);
        },

        /**
         * Promise-based AJAX helper (admin-ajax convention).
         *
         * Wraps `jQuery.post` so the entire admin/frontend codebase has a
         * single chokepoint for cross-cutting concerns (nonce injection,
         * response unwrapping, error normalisation). Returns a native
         * Promise resolving with `response.data` on success or rejecting
         * with an `Error` whose message comes from `response.data.message`.
         *
         * Why this lives alongside the legacy `FFC.ajax`:
         *   - `FFC.ajax` is callback-based with options object — fine but
         *     verbose and inconsistent with modern code.
         *   - New code should use `FFC.request` for cleaner `.then/.catch`
         *     ergonomics. Old call-sites keep using `FFC.ajax`; migrations
         *     happen opportunistically when the file is touched.
         *
         * @param {string} action          WordPress AJAX action.
         * @param {Object} [data]          Payload (action + nonce injected).
         * @param {Object} [options]
         * @param {string} [options.nonce] Override the default nonce.
         * @param {string} [options.ajaxUrl] Override admin-ajax.php URL.
         * @returns {Promise<*>} Resolves with `response.data` on success.
         */
        request: function(action, data, options) {
            options = options || {};
            // Nonce resolution order: explicit options.nonce wins (used
            // by the locations CRUD style callers); a nonce baked into
            // `data` wins next (used by callers localized via their own
            // wp_localize_script that don't go through ffcAjax — eg.
            // ffc-form-list-features.js, ffc-admin-autosave.js); the
            // global ffcAjax nonce is the last-resort default.
            //
            // Live-read pattern: `this.config.nonce` is a getter that
            // resolves `window.ffcAjax.nonce` every read (6.6.2 fix),
            // so the inner send() below picks up a mid-flight refresh.
            var self = this;
            // The stale-nonce retry sends the nonce the server handed back,
            // and keeps its own flag, so the caller's options are never
            // written to (#2344).
            var refreshedNonce = '';
            var nonceRetried = false;
            function resolveNonce() {
                return refreshedNonce
                    || options.nonce
                    || (data && typeof data === 'object' && data.nonce)
                    || self.config.nonce
                    || '';
            }
            function buildPayload(nonce) {
                // Callers may pass `data` as either an object (the usual
                // case) or a pre-serialised URL-encoded string — typically
                // the result of `$form.serialize()`. Both forms get action
                // + nonce appended.
                if (typeof data === 'string') {
                    return data
                        + '&action=' + encodeURIComponent(action)
                        + '&nonce=' + encodeURIComponent(nonce);
                }
                return jQuery.extend({}, data, {
                    action: action,
                    nonce: nonce,
                });
            }
            var url = options.ajaxUrl || this.config.ajaxUrl;
            // jQuery.post doesn't accept a timeout. When callers want one,
            // fall through to jQuery.ajax({ url, type:'POST', data, timeout })
            // which returns the same jqXHR-with-.done/.fail interface.
            return new Promise(function(resolve, reject) {
                function send() {
                    var payload = buildPayload(resolveNonce());
                    var jqXHR = options.timeout
                        ? jQuery.ajax({ url: url, type: 'POST', data: payload, timeout: options.timeout })
                        : jQuery.post(url, payload);
                    jqXHR
                        .done(function(res) {
                            if (!res || !res.success) {
                                // Server may send `data` as either an object
                                // ({message: '...'}) or a bare string — both
                                // are valid wp_send_json_error shapes.
                                var serverMsg = (res && typeof res.data === 'string')
                                    ? res.data
                                    : (res && res.data && res.data.message);
                                var msg = serverMsg
                                    || (FFC.config.strings && FFC.config.strings.error)
                                    || 'Request failed';
                                var err = new Error(msg);
                                err.fromServer = !!serverMsg;
                                err.data = res && res.data;

                                // 6.6.3 — stale-nonce auto-recovery.
                                // When wp_verify_nonce() rejects on the
                                // server it now returns refresh_nonce + a
                                // fresh new_nonce bound to the visitor's
                                // current session cookie. Push the new
                                // value into window.ffcAjax.nonce (the
                                // FFC.config.nonce getter reads it live)
                                // and re-issue from inside the same outer
                                // Promise so callers see exactly one
                                // resolution / rejection — no extra
                                // microtask depth.
                                //
                                // Covers iOS Safari ITP/Private Relay
                                // rotating cookies mid-session, cached
                                // HTML carrying another visitor's nonce,
                                // and ffc-dynamic-fragments silently
                                // failing on restrictive networks.
                                if (
                                    !nonceRetried
                                    && err.data
                                    && err.data.refresh_nonce
                                    && err.data.new_nonce
                                ) {
                                    if (typeof window.ffcAjax !== 'undefined' && window.ffcAjax) {
                                        window.ffcAjax.nonce = err.data.new_nonce;
                                    }
                                    if (typeof console !== 'undefined' && console.warn) {
                                        console.warn('[FFC] Stale nonce auto-recovered; retrying ' + action);
                                    }
                                    nonceRetried = true;
                                    refreshedNonce = String(err.data.new_nonce);
                                    send();
                                    return;
                                }
                                // Announce every server-side rejection on a
                                // single wire. A proof-of-work captcha has to
                                // be reset whenever the server refuses a
                                // submission — its solution is spent whether
                                // or not the captcha is what failed — and
                                // wiring that into each rejection site would
                                // mean finding them all, and finding every
                                // future one. Listeners are optional; nothing
                                // here depends on anyone subscribing.
                                if (typeof document !== 'undefined' && typeof window.CustomEvent === 'function') {
                                    document.dispatchEvent(new CustomEvent('ffc:request-rejected', {
                                        detail: { action: action, data: err.data }
                                    }));
                                }

                                reject(err);
                                return;
                            }
                            resolve(res.data);
                        })
                        .fail(function(xhr) {
                            var msg = (FFC.config.strings && FFC.config.strings.connectionError)
                                || 'Connection error';
                            var err = new Error(msg);
                            err.fromServer = false;
                            // Expose the jqXHR so callers can inspect
                            // responseJSON / status / etc. when the failure
                            // is an HTTP error (eg. 429 with a rate_limit
                            // payload in the body).
                            err.xhr = xhr;
                            if (xhr && xhr.responseJSON && xhr.responseJSON.data) {
                                err.data = xhr.responseJSON.data;
                                // An HTTP error that carries the plugin's
                                // own message (a 429 from a rate limit, a
                                // 403 from a refused hash) is the server
                                // speaking, not the network failing (#2341).
                                var bodyMsg = typeof err.data === 'string'
                                    ? err.data
                                    : err.data.message;
                                if (typeof bodyMsg === 'string' && bodyMsg !== '') {
                                    err.message = bodyMsg;
                                    err.fromServer = true;
                                }
                            }
                            reject(err);
                        });
                }
                send();
            });
        },

        /**
         * Promise-based WP REST API helper.
         *
         * Sibling of `FFC.request` for endpoints that live on the WP REST
         * surface instead of `admin-ajax.php`. Centralises the verbose
         * jQuery.ajax pattern that user-dashboard / audience callers
         * spell out by hand:
         *   - `X-WP-Nonce` header injection (REST convention, not body param);
         *   - JSON body encoding for write methods (POST/PUT/PATCH/DELETE);
         *   - error normalisation that surfaces `response.message` from
         *     a WP_REST_Response error body when available.
         *
         * @param {string} url Full URL. Callers pass
         *                     `ffcDashboard.restUrl + 'user/profile'` etc.
         *                     The helper does not build the URL, so FFC.config
         *                     stays decoupled from the dashboard/audience
         *                     localized vars.
         * @param {Object} [options]
         * @param {string} [options.method='GET'] HTTP verb.
         * @param {Object} [options.data] Payload. GET/HEAD → query string;
         *                                anything else → JSON body.
         * @param {string} [options.nonce] X-WP-Nonce override. Defaults to
         *                                 `FFC.config.restNonce` when set.
         * @returns {Promise<*>} Resolves with the parsed response body;
         *                       rejects with an `Error` (its `.xhr` field
         *                       keeps the jqXHR for introspection).
         */
        rest: function(url, options) {
            options = options || {};
            var method = (options.method || 'GET').toUpperCase();
            var nonce = options.nonce || (this.config && this.config.restNonce) || '';

            var ajaxOpts = {
                url: url,
                method: method,
                beforeSend: function(xhr) {
                    if (nonce) {
                        xhr.setRequestHeader('X-WP-Nonce', nonce);
                    }
                }
            };

            if (typeof options.timeout === 'number') {
                ajaxOpts.timeout = options.timeout;
            }

            if (typeof options.data !== 'undefined' && options.data !== null) {
                if (method === 'GET' || method === 'HEAD') {
                    ajaxOpts.data = options.data;
                } else {
                    ajaxOpts.contentType = 'application/json';
                    ajaxOpts.data = JSON.stringify(options.data);
                }
            }

            return new Promise(function(resolve, reject) {
                // Pass success/error inside ajaxOpts (instead of chaining
                // .done/.fail on the return value) so test doubles that
                // intercept $.ajax can drive resolution by invoking
                // opts.success / opts.error directly.
                ajaxOpts.success = function(response) { resolve(response); };
                ajaxOpts.error = function(xhr) {
                    var msg = (xhr && xhr.responseJSON && xhr.responseJSON.message)
                        || (FFC.config.strings && FFC.config.strings.connectionError)
                        || 'Request failed';
                    var err = new Error(msg);
                    err.xhr = xhr;
                    reject(err);
                };
                jQuery.ajax(ajaxOpts);
            });
        },

        /**
         * Carry `required` with a container's visibility.
         *
         * Constraint validation does not care whether a control is on
         * screen: an empty `required` field inside a `display: none`
         * block still blocks the submit, and the browser reports it
         * against an element nobody can see — in Chrome, "An invalid form
         * control with name='…' is not focusable", with no way for the
         * operator to act on it. Only `disabled` bars a control from
         * validation, and disabling would drop the field from the POST,
         * which changes what gets saved.
         *
         * So the attribute is removed while the block is hidden and put
         * back when it returns. The marker attribute is what makes that
         * reversible: without it a second call would promote every field
         * in the container to required, including the ones that never
         * were (#1117).
         *
         * @param {jQuery|string} $container Wrapper whose fields follow its visibility.
         * @param {boolean}       on         True when the block is visible.
         */
        setRequiredWithin: function($container, on) {
            jQuery($container).find('[required], [data-ffc-required-off]').each(function() {
                var $field = jQuery(this);
                if (on) {
                    if (typeof $field.attr('data-ffc-required-off') !== 'undefined') {
                        $field.prop('required', true).removeAttr('data-ffc-required-off');
                    }
                } else if (this.required) {
                    $field.prop('required', false).attr('data-ffc-required-off', '');
                }
            });
        },

        /**
         * Show a message under a field and put the field in its state (#1844).
         *
         * One shape for every field the plugin draws: the label, the control,
         * this message, then the hint and the counter. An error marks the
         * control `is-invalid` with `aria-invalid` and is announced with
         * `role="alert"`; a warning marks it `is-warning`, is announced
         * politely with `role="status"` and does not block anything; `valid`
         * removes any message and marks the control `is-valid`.
         *
         * The message's id is APPENDED to `aria-describedby`, so a hint the
         * control already names keeps being read; clearing removes that id
         * and nothing else. The text goes in as `textContent`, never as HTML.
         *
         * The message goes after the control, or after the group that holds
         * a checkbox or radio, so it never lands between a box and its label.
         * `options.after` names another element to follow, and
         * `options.within` a container to append it to, for a field whose
         * layout the default cannot read (a table row, a cascade of selects);
         * `options.id` keys a message several controls share, as the server
         * keys it.
         * A message the server already printed — same id, see
         * `Core\FieldMessage` — is reused where it stands.
         *
         * @param {Element|jQuery|string} input   The control, or every control of one group.
         * @param {string}                kind    'error', 'warning' or 'valid'.
         * @param {string}                [text]  The message, plain text.
         * @param {Object}                [options] `after` or `within` (an Element or jQuery), `id`.
         * @return {Element|null} The message element; null for 'valid' or no control.
         */
        fieldMessage: function(input, kind, text, options) {
            var $controls = jQuery(input);
            if (!$controls.length) {
                return null;
            }
            var spec = FIELD_KINDS[kind];
            if (!spec) {
                this.clearFieldMessage($controls);
                if (kind === 'valid') {
                    $controls.addClass('is-valid');
                }
                return null;
            }

            options = options || {};
            var first = $controls[0];
            var id = options.id
                ? fieldMessageId(options.id)
                : (first.getAttribute('data-ffc-message-id') || controlMessageId(first));
            var message = document.getElementById(id);
            if (!message || !message.classList.contains('ffc-field-message')) {
                message = document.createElement('span');
                message.id = id;
                placeFieldMessage(message, first, options);
            }

            message.className = 'ffc-field-message ' + spec.message + ' ' + spec.icon;
            message.setAttribute('role', spec.role);
            message.removeAttribute('hidden');
            message.textContent = text === null || typeof text === 'undefined' ? '' : String(text);

            $controls.each(function() {
                this.classList.remove('is-invalid', 'is-warning', 'is-valid');
                this.classList.add(spec.control);
                if (spec.invalid) {
                    this.setAttribute('aria-invalid', 'true');
                } else {
                    this.removeAttribute('aria-invalid');
                }
                this.setAttribute('data-ffc-message-id', id);
                addIdToken(this, 'aria-describedby', id);
            });

            return message;
        },

        /**
         * Remove a field's message and state, as `fieldMessage()` set them.
         *
         * Only the message's own id leaves `aria-describedby`; a hint id the
         * control carried before stays. A message shared by several controls
         * is removed with the last of them.
         *
         * @param {Element|jQuery|string} input The control, or every control of one group.
         */
        clearFieldMessage: function(input) {
            jQuery(input).each(function() {
                var id = this.getAttribute('data-ffc-message-id');
                if (id) {
                    removeIdToken(this, 'aria-describedby', id);
                    this.removeAttribute('data-ffc-message-id');
                    // A message several controls share stays while any of
                    // them still points at it.
                    var message = document.getElementById(id);
                    if (message && message.classList.contains('ffc-field-message') && message.parentNode
                        && !document.querySelector('[data-ffc-message-id="' + id + '"]')) {
                        message.parentNode.removeChild(message);
                    }
                }
                this.classList.remove('is-invalid', 'is-warning', 'is-valid');
                this.removeAttribute('aria-invalid');
            });
        },

        /**
         * The localized "This field is required." every field message uses
         * for an empty required control.
         *
         * @return {string}
         */
        requiredMessage: function() {
            var strings = (window.ffcCoreConfig && window.ffcCoreConfig.strings) || {};
            return strings.fieldRequired || 'This field is required.';
        },

        /**
         * The button categories (#1874), the same list as `Core\Button::CATEGORIES`.
         */
        buttonCategories: ['primary', 'neutral', 'create', 'caution', 'danger'],

        /**
         * Build a button of the `.ffc-btn` family (#1874): the JS twin of
         * `Core\Button::html()`, printing the same markup, so a button a
         * script builds looks like one the server printed.
         *
         * The label lands through `textContent`; the icon is a `.ffc-icon-*`
         * class on the button, so rewriting the label later keeps it.
         *
         * @param {Object} opts
         * @param {string} opts.label  Visible text; required.
         * @param {string} [opts.category]  primary | neutral | create | caution | danger; anything else is neutral.
         * @param {string} [opts.icon]  A `.ffc-icon-*` class name without the prefix (`plus`).
         * @param {string} [opts.href]  Makes the button a link.
         * @param {string} [opts.type]  button (default) | submit | reset.
         * @param {string} [opts.id]  Element id.
         * @param {string} [opts.className]  Extra classes: the hooks scripts read.
         * @param {boolean} [opts.disabled]  Disabled (`aria-disabled` + `.disabled` on a link).
         * @param {Object} [opts.attrs]  Further attributes; `true` prints a bare one, `false`/`null` drops it.
         * @param {boolean} [opts.iconOnly]  No visible text (#1879): the label becomes
         *        `aria-label` and `title`, and an icon is required.
         * @return {HTMLElement|null}  Null without a label, or icon-only without an icon.
         */
        button: function(opts) {
            var o = opts || {};
            if (o.label === null || typeof o.label === 'undefined' || o.label === '') {
                return null;
            }
            var hasIcon = typeof o.icon === 'string' && /^[a-z0-9-]+$/.test(o.icon);
            if (o.iconOnly && !hasIcon) {
                return null;
            }
            var category = this.buttonCategories.indexOf(o.category) !== -1 ? o.category : 'neutral';
            var isLink = typeof o.href === 'string';
            var el = document.createElement(isLink ? 'a' : 'button');
            var classes = ['ffc-btn', 'ffc-btn-' + category];
            if (o.iconOnly) {
                classes.push('ffc-btn-icon');
            }
            if (hasIcon) {
                classes.push('ffc-icon-' + o.icon);
            }
            String(o.className || '').split(/\s+/).forEach(function(name) {
                if (name && classes.indexOf(name) === -1) {
                    classes.push(name);
                }
            });
            if (isLink) {
                el.setAttribute('href', o.href);
                if (o.disabled) {
                    classes.push('disabled');
                    el.setAttribute('aria-disabled', 'true');
                }
            } else {
                el.type = ['button', 'submit', 'reset'].indexOf(o.type) !== -1 ? o.type : 'button';
                if (o.disabled) {
                    el.disabled = true;
                }
            }
            el.className = classes.join(' ');
            if (o.id) {
                el.id = String(o.id);
            }
            if (o.iconOnly) {
                el.setAttribute('aria-label', String(o.label));
                el.setAttribute('title', String(o.label));
            }
            var attrs = o.attrs || {};
            Object.keys(attrs).forEach(function(key) {
                var value = attrs[key];
                var name = String(key).toLowerCase();
                if (!/^[a-z][a-z0-9_:.-]*$/.test(name) || name.indexOf('on') === 0 || el.hasAttribute(name)) {
                    return;
                }
                if (value === true) {
                    el.setAttribute(name, '');
                } else if (value !== false && value !== null && typeof value !== 'undefined') {
                    el.setAttribute(name, String(value));
                }
            });
            if (!o.iconOnly) {
                el.textContent = String(o.label);
            }
            return el;
        },

        /**
         * {@link FFC.button} as an HTML string, for code that builds markup
         * by concatenation. Every value is escaped by the DOM that built it.
         *
         * @param {Object} opts  See {@link FFC.button}.
         * @return {string}
         */
        buttonHtml: function(opts) {
            var el = this.button(opts);
            return el ? el.outerHTML : '';
        },

        /**
         * Move up / Move down buttons beside each drag handle of a list
         * (#2344), so a list that reorders by drag reorders by keyboard too.
         *
         * `ensure()` adds the pair after every handle in `root` that has
         * none, and is safe to call again; rows added or removed later are
         * picked up on their own, by a mutation observer. A click
         * swaps the row with its neighbour, keeps the focus on the button
         * the visitor pressed, and fires `ffc:reordered` on the list, so a
         * caller that tracks the order can refresh it. The first row's Up
         * and the last row's Down are disabled.
         *
         * @param {Object} cfg
         * @param {string} cfg.list    Selector of the element whose children are the rows.
         * @param {string} cfg.item    Selector of a row.
         * @param {string} cfg.handle  Selector of a row's drag handle.
         * @return {{ensure: function(Element|jQuery=): void}}
         */
        reorder: function(cfg) {
            var self = this;
            // One binding per list: a screen that initialises twice reuses it.
            self._reorders = self._reorders || {};
            if (self._reorders[cfg.list]) {
                self._reorders[cfg.list].ensure(document);
                return self._reorders[cfg.list];
            }
            var strings = (window.ffcCoreConfig && window.ffcCoreConfig.strings) || {};
            var $ = window.jQuery;
            function rowsOf($list) {
                return $list.children(cfg.item);
            }
            function refresh($list) {
                var $rows = rowsOf($list);
                $rows.each(function(i) {
                    var $pair = $(this).find('.ffc-reorder').first();
                    $pair.find('.ffc-reorder-up').prop('disabled', i === 0);
                    $pair.find('.ffc-reorder-down').prop('disabled', i === $rows.length - 1);
                });
            }
            function ensure(root) {
                $(root || document).find(cfg.list).addBack(cfg.list).each(function() {
                    var $list = $(this);
                    rowsOf($list).each(function() {
                        var $handle = $(this).find(cfg.handle).first();
                        if (!$handle.length || $handle.next('.ffc-reorder').length) {
                            return;
                        }
                        var pair = document.createElement('span');
                        pair.className = 'ffc-reorder';
                        pair.appendChild(self.button({ label: strings.moveUp || 'Move up', category: 'neutral', icon: 'chevron-up', iconOnly: true, className: 'ffc-reorder-up' }));
                        pair.appendChild(self.button({ label: strings.moveDown || 'Move down', category: 'neutral', icon: 'chevron-down', iconOnly: true, className: 'ffc-reorder-down' }));
                        $handle.after(pair);
                    });
                    refresh($list);
                });
            }
            $(document).off('click.ffcReorder' + cfg.list).on('click.ffcReorder' + cfg.list, cfg.list + ' .ffc-reorder-up, ' + cfg.list + ' .ffc-reorder-down', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var $row = $btn.closest(cfg.item);
                var $list = $row.parent();
                if (!$list.is(cfg.list)) {
                    return;
                }
                var up = $btn.hasClass('ffc-reorder-up');
                var $other = up ? $row.prevAll(cfg.item).first() : $row.nextAll(cfg.item).first();
                if (!$other.length) {
                    return;
                }
                if (up) {
                    $row.insertBefore($other);
                } else {
                    $row.insertAfter($other);
                }
                refresh($list);
                // The pressed button may now be disabled (row at an end): keep
                // the focus on the row's other button then, never on the body.
                var target = $btn.prop('disabled') ? $row.find(up ? '.ffc-reorder-down' : '.ffc-reorder-up').first() : $btn;
                target.trigger('focus');
                $list.trigger('ffc:reordered');
            });
            $(document).on('sortupdate', cfg.list, function(e) {
                if (e.target === this) {
                    refresh($(this));
                }
            });
            // Rows the screen adds (a new field, a cloned option) and rows it
            // removes keep their buttons and their end states right.
            if (typeof window.MutationObserver === 'function' && document.body) {
                var pending = false;
                new window.MutationObserver(function() {
                    if (pending) {
                        return;
                    }
                    pending = true;
                    setTimeout(function() {
                        pending = false;
                        ensure(document);
                    }, 0);
                }).observe(document.body, { childList: true, subtree: true });
            }
            ensure(document);
            self._reorders[cfg.list] = { ensure: ensure };
            return self._reorders[cfg.list];
        },

        /**
         * Today as `YYYY-MM-DD`, read the way the month grids read it: the
         * visitor's own calendar day (#2728).
         *
         * @param {Date} [now]  The moment to read; defaults to now.
         * @return {string}
         */
        todayYmd: function(now) {
            var d = now instanceof Date ? now : new Date();
            var m = d.getMonth() + 1;
            var day = d.getDate();
            return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
        },

        /**
         * The collapsed group a calendar's side panel puts the month's past
         * days in (#2728): a native `<details>`, so the keyboard and screen
         * readers get the toggle for free. It always starts closed.
         *
         * Callers append the past items to the `.ffc-past-days-items` child.
         * Every string lands through `textContent`.
         *
         * @param {string} label  The summary text ("Earlier days").
         * @param {string} count  What is inside ("7 events").
         * @return {HTMLElement}
         */
        pastDaysGroup: function(label, count) {
            var details = document.createElement('details');
            details.className = 'ffc-past-days';
            var summary = document.createElement('summary');
            summary.className = 'ffc-past-days-summary ffc-icon-chevron-right';
            var text = document.createElement('span');
            text.textContent = label;
            var badge = document.createElement('span');
            badge.className = 'ffc-past-days-count';
            badge.textContent = count;
            summary.appendChild(text);
            summary.appendChild(badge);
            var items = document.createElement('div');
            items.className = 'ffc-past-days-items';
            details.appendChild(summary);
            details.appendChild(items);
            return details;
        },

        /**
         * Build a system notice (#1842): the JS twin of `Core\Notice::render()`,
         * printing the same markup, so no script hand-writes it.
         *
         * Every string lands through `textContent`, never `innerHTML`, so a
         * message from the server or a translation cannot become markup.
         *
         * @param {string} tone  info | warning | danger | success | neutral; anything else is info.
         * @param {string} icon  A `.ffc-icon-*` class name without the prefix (`clock`).
         * @param {string|string[]} text  The message; a list prints one paragraph each.
         * @param {string} [title]  Optional bold title.
         * @param {Object} [options]
         * @param {string} [options.role]  status (default) | alert | note.
         * @param {string} [options.live]  polite | assertive.
         * @param {string} [options.hook]  A `data-ffc-notice` value a script finds it by.
         * @param {Node[]} [options.children]  Nodes appended after the text (a button).
         * @return {HTMLElement}
         */
        notice: function(tone, icon, text, title, options) {
            var fallbacks = { info: 'info', warning: 'warning', danger: 'error', success: 'success', neutral: 'info' };
            var opts = options || {};
            if (!Object.prototype.hasOwnProperty.call(fallbacks, tone)) {
                tone = 'info';
            }
            if (typeof icon !== 'string' || !/^[a-z0-9-]+$/.test(icon)) {
                icon = fallbacks[tone];
            }

            var notice = document.createElement('div');
            notice.className = 'ffc-notice ffc-notice-' + tone;
            notice.setAttribute('role', ['status', 'alert', 'note'].indexOf(opts.role) !== -1 ? opts.role : 'status');
            if (opts.live === 'polite' || opts.live === 'assertive') {
                notice.setAttribute('aria-live', opts.live);
            }
            if (typeof opts.hook === 'string' && opts.hook !== '') {
                notice.setAttribute('data-ffc-notice', opts.hook);
            }

            var mark = document.createElement('span');
            mark.className = 'ffc-notice-icon ffc-icon-' + icon;
            mark.setAttribute('aria-hidden', 'true');

            var body = document.createElement('div');
            body.className = 'ffc-notice-body';
            if (title) {
                var strong = document.createElement('strong');
                strong.className = 'ffc-notice-title';
                strong.textContent = String(title);
                body.appendChild(strong);
            }
            (Array.isArray(text) ? text : [text]).forEach(function(paragraph) {
                if (paragraph === null || typeof paragraph === 'undefined' || paragraph === '') {
                    return;
                }
                var p = document.createElement('p');
                p.className = 'ffc-notice-text';
                p.textContent = String(paragraph);
                body.appendChild(p);
            });
            (opts.children || []).forEach(function(child) {
                if (child) {
                    body.appendChild(child);
                }
            });

            notice.appendChild(mark);
            notice.appendChild(body);
            return notice;
        },

        /**
         * Confirm a booking cancellation. A booking that covers a
         * range is cancelled whole, so the dialog states every day it covers
         * before the confirm button can be pressed. The confirm is the
         * danger button and waits out the same countdown as the override
         * warning.
         *
         * @param {Object}   options
         * @param {number}   options.count    Days the booking covers (1 for a single day).
         * @param {string}   options.label    The booking's dates, already formatted.
         * @param {Object}   options.strings  `AudienceBookingRules::cancel_strings()`.
         * @param {boolean}  [options.series] The booking is a date of a weekly series: the
         *                   dialog asks whether the later dates go too.
         * @param {number}   [options.spaces] How many spaces the booking's event takes (#3348):
         *                   above one, the dialog asks whether every space goes, and the
         *                   answer is `choices.spaces` (`this` or `all`).
         * @param {Object}   [options.reasonField] Ask why inside the same dialog (#2534):
         *                   `{label, hint, min, max}`, as `overrideConfirm()` takes it.
         * @return {Promise<boolean|Object>} True when the person agreed; `{choice}` for a series.
         *                   With a reason field it is always `{choice, reason}`, `choice`
         *                   being `this` for a single booking.
         */
        confirmRangeCancel: function(options) {
            var opts = options || {};
            var s = opts.strings || {};
            var count = parseInt(opts.count, 10) || 1;
            var label = String(opts.label || '');
            var sentence = count > 1
                ? String(s.range || '').replace('%1$d', count).replace('%2$s', label)
                : String(s.single || '').replace('%s', label);
            var confirm = {
                reasons: [sentence],
                strings: s,
                agreeCategory: 'danger'
            };

            // A date of a weekly series (#2243): cancel it alone, or with
            // every later date of its series.
            if (opts.series) {
                confirm.reasons.push(String(s.seriesNote || ''));
                confirm.choiceField = {
                    name: 'scope',
                    legend: s.seriesLegend || '',
                    value: 'this',
                    options: [
                        { value: 'this', label: s.seriesThis || 'This date' },
                        { value: 'following', label: s.seriesFollowing || 'This and following' }
                    ]
                };
            }

            // An event in several spaces (#3348): cancel this space alone, or
            // every space, next to the series' question.
            var spaces = parseInt(opts.spaces, 10) || 0;
            if (spaces > 1) {
                confirm.reasons.push(String(s.spacesNote || '').replace('%d', spaces));
                confirm.choiceFields = [{
                    name: 'spaces',
                    legend: s.spacesLegend || '',
                    value: 'this',
                    options: [
                        { value: 'this', label: s.spacesThis || 'This space' },
                        { value: 'all', label: String(s.spacesAll || 'Every space (%d)').replace('%d', spaces) }
                    ]
                }];
            }

            if (!opts.reasonField) {
                return core.overrideConfirm(confirm);
            }
            // The reason is typed in this dialog, not in a prompt() opened
            // after it (#2534): one answer, one shape for either case.
            confirm.reasonField = opts.reasonField;
            return core.overrideConfirm(confirm).then(function(answer) {
                if (!answer) {
                    return false;
                }
                return typeof answer === 'object' ? answer : { choice: 'this', reason: String(answer) };
            });
        },

        /**
         * Ask a yes/no question in the plugin's dialog (#2535): the
         * replacement for `window.confirm()`.
         *
         * It is `overrideConfirm()` with a plain message instead of the rule
         * list and no countdown, so it shares the focus trap, Escape, the
         * backdrop and the return of focus. Cancel takes the focus first. A
         * `reasonField` turns it into the replacement for `prompt()`: the
         * promise then resolves with the typed text.
         *
         * @param {Object}   options
         * @param {string|string[]} options.message  The question; a newline starts a new paragraph.
         * @param {string}   [options.title]         Dialog title; "Are you sure?" by default.
         * @param {string}   [options.confirmLabel]  Label of the confirm button.
         * @param {string}   [options.cancelLabel]   Label of the cancel button.
         * @param {string}   [options.category]      Button category of the confirm: primary (default),
         *                                           danger, caution, create or neutral.
         * @param {string}   [options.icon]          Registry icon of the confirm; `checkmark` by default.
         * @param {Object}   [options.reasonField]   `{label, hint, min, max}`, as overrideConfirm takes it.
         * @return {Promise<boolean|string>} True (or the reason) when confirmed, false otherwise.
         */
        confirmDialog: function(options) {
            var opts = options || {};
            var s = (window.ffcCoreConfig && window.ffcCoreConfig.strings) || {};
            return core.overrideConfirm({
                message: opts.message === undefined ? '' : opts.message,
                seconds: 0,
                agreeCategory: opts.category || 'primary',
                agreeIcon: opts.icon || 'checkmark',
                reasonField: opts.reasonField || null,
                strings: {
                    title: opts.title || s.confirmTitle || 'Are you sure?',
                    agree: opts.confirmLabel || s.confirm || 'Confirm',
                    agreeIn: opts.confirmLabel || s.confirm || 'Confirm',
                    cancel: opts.cancelLabel || s.cancel || 'Cancel',
                    countdownStart: ' ',
                    countdownEnd: ' ',
                    seconds: 0
                }
            });
        },

        /**
         * Say the outcome of an action in a host on the page (#2535): the
         * replacement for `window.alert()`.
         *
         * The host's content is replaced by one notice: a danger one with
         * `role="alert"` for an error, else a `role="status"` one in the tone
         * given. Text lands through `textContent`, never as markup.
         *
         * @param {HTMLElement|jQuery|string} host  The host, or a selector for it.
         * @param {string} tone     danger | warning | success | info.
         * @param {string|string[]} message  What happened.
         * @param {Object} [options]
         * @param {string} [options.title] Bold title.
         * @param {boolean} [options.focus] Move the focus to the notice, so it is
         *                  seen and read where the action was far from the host.
         * @return {HTMLElement|null} The notice.
         */
        say: function(host, tone, message, options) {
            var opts = options || {};
            var el = host && host.jquery ? host[0] : (typeof host === 'string' ? document.querySelector(host) : host);
            if (!el || message === null || message === undefined || message === '') {
                return null;
            }
            var danger = tone === 'danger' || tone === 'error';
            var notice = this.notice(danger ? 'danger' : tone, '', message, opts.title || '', { role: danger ? 'alert' : 'status' });
            while (el.firstChild) {
                el.removeChild(el.firstChild);
            }
            el.appendChild(notice);
            el.hidden = false;
            if (opts.focus) {
                notice.setAttribute('tabindex', '-1');
                notice.focus();
            }
            return notice;
        },

        /**
         * Say an outcome at the top of an admin screen (#2535), under its
         * header: `#ffc-admin-status`, created on first use right after the
         * `.wp-header-end` every FFC screen prints (or at the top of `.wrap`).
         * The notice takes the focus, because the action that produced it is
         * usually further down the screen.
         *
         * @param {string} tone     danger | warning | success | info.
         * @param {string|string[]} message  What happened.
         * @param {Object} [options] As `say()`; `focus` defaults to true.
         * @return {HTMLElement|null} The notice.
         */
        adminNotice: function(tone, message, options) {
            var opts = Object.assign({ focus: true }, options || {});
            var host = document.getElementById('ffc-admin-status');
            if (!host) {
                host = document.createElement('div');
                host.id = 'ffc-admin-status';
                host.className = 'ffc-admin-status';
                host.setAttribute('aria-live', 'polite');
                var anchor = document.querySelector('.wrap .wp-header-end');
                var wrap = document.querySelector('.wrap');
                if (anchor && anchor.parentNode) {
                    anchor.parentNode.insertBefore(host, anchor.nextSibling);
                } else if (wrap) {
                    wrap.insertBefore(host, wrap.firstChild);
                } else {
                    document.body.insertBefore(host, document.body.firstChild);
                }
            }
            return this.say(host, tone, message, opts);
        },

        /**
         * Reload the screen and say an outcome on the reloaded page (#2535):
         * the replacement for `alert(message); location.reload();`, where the
         * alert was the only way the result survived the reload.
         *
         * The notice waits in `sessionStorage` and `adminNotice()` shows it
         * once the next page of this tab is ready. Without storage the page
         * still reloads, and what it shows is the result.
         *
         * @param {string} tone     danger | warning | success | info.
         * @param {string} message  What happened.
         * @return {void}
         */
        reloadWithNotice: function(tone, message) {
            if (message) {
                try {
                    window.sessionStorage.setItem(FLASH_KEY, JSON.stringify({ tone: tone, message: String(message) }));
                } catch (e) {
                    // No storage: the reloaded page carries the result.
                }
            }
            window.location.reload();
        },

        /**
         * Show the notice `reloadWithNotice()` left for this page, once.
         *
         * @return {HTMLElement|null} The notice, if one was waiting.
         */
        showPendingNotice: function() {
            var raw = null;
            try {
                raw = window.sessionStorage.getItem(FLASH_KEY);
                window.sessionStorage.removeItem(FLASH_KEY);
            } catch (e) {
                return null;
            }
            if (!raw) {
                return null;
            }
            var flash;
            try {
                flash = JSON.parse(raw);
            } catch (e) {
                return null;
            }
            if (!flash || typeof flash.message !== 'string') {
                return null;
            }
            return this.adminNotice(String(flash.tone || 'info'), flash.message);
        },

        /**
         * The override warning (#1859): one dialog listing every rule a
         * booking breaks, with an "I agree" button that stays disabled for a
         * countdown.
         *
         * Audience calendars and personal calendars both open it when a
         * bypass holder books outside the rules. It is the plugin's modal
         * (`.ffc-shortcode.ffc-modal`, appended to `<body>`) carrying a
         * warning notice, so it needs no style of its own. The countdown is
         * shown on the button every second and announced twice through a
         * polite live region — when it starts and when it ends — so a screen
         * reader is told what to wait for without hearing every tick. Cancel,
         * Escape and the backdrop answer at once; focus starts on Cancel,
         * stays inside the dialog, and returns where it was.
         *
         * @param {Object}   options
         * @param {Array}    options.reasons  `{code, message}` entries or plain strings.
         * @param {Object}   [options.strings] Localized words (`OverrideWarning::strings()`).
         * @param {number}   [options.seconds] Countdown length; `strings.seconds`, else 15.
         * @param {string}   [options.agreeCategory] Button category of the confirm; `primary` by default.
         * @param {Object}   [options.reasonField] Ask why (#2243): `{label, hint, min, max}`. The
         *                   confirm then also waits for a reason of that length, and the
         *                   promise resolves with the reason instead of `true`.
         * @param {Object}   [options.matchField] A word to type before confirming (#2338):
         *                   `{label, word}`. The confirm waits until the field holds exactly that word.
         * @param {string}   [options.agreeIcon] Registry icon of the confirm; `checkmark` by default.
         * @param {Object}   [options.choiceField] A choice to make before confirming (#2243):
         *                   `{legend, value, options: [{value, label}]}`, drawn as the segmented
         *                   control. The promise then resolves with `{choice, reason}`.
         * @param {Object[]} [options.choiceFields] More choices after it (#3348), each with a
         *                   `name`; the answer then adds `choices`, every name to its answer.
         * @return {Promise<boolean|string|Object>} True (or the reason, or the choice) when the person agreed.
         */
        overrideConfirm: function(options) {
            var opts = options || {};
            var s = opts.strings || {};
            var seconds = parseInt(opts.seconds || s.seconds, 10);
            if (!(seconds >= 0)) {
                seconds = 15;
            }
            var words = {
                title: s.title || 'Book outside the rules?',
                intro: s.intro || 'This booking breaks the following rules:',
                logged: s.logged || '',
                agree: s.agree || 'I agree',
                agreeIn: s.agreeIn || 'I agree (%d)',
                cancel: s.cancel || 'Cancel',
                countdownStart: s.countdownStart || 'You can confirm in %d seconds.',
                countdownEnd: s.countdownEnd || 'You can confirm now.'
            };
            var reasons = (opts.reasons || []).map(function(r) {
                return (r && typeof r === 'object') ? String(r.message || r.code || '') : String(r);
            }).filter(function(text) { return text !== ''; });

            var uid = 'ffc-override-' + Date.now().toString(36);
            var previous = document.activeElement;

            var dialog = document.createElement('div');
            dialog.className = 'ffc-shortcode ffc-modal ffc-override-dialog';
            dialog.setAttribute('role', 'alertdialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.setAttribute('aria-labelledby', uid + '-title');
            dialog.setAttribute('aria-describedby', uid + '-body');

            var backdrop = document.createElement('div');
            backdrop.className = 'ffc-modal-backdrop';

            var content = document.createElement('div');
            content.className = 'ffc-modal-content';

            var header = document.createElement('div');
            header.className = 'ffc-modal-header';
            var title = document.createElement('h3');
            title.id = uid + '-title';
            title.textContent = words.title;
            header.appendChild(title);

            var body = document.createElement('div');
            body.className = 'ffc-modal-body';
            body.id = uid + '-body';

            var list = document.createElement('ul');
            list.className = 'ffc-override-reasons';
            reasons.forEach(function(text) {
                var item = document.createElement('li');
                item.textContent = text;
                list.appendChild(item);
            });
            if (typeof opts.message === 'string' || Array.isArray(opts.message)) {
                // A plain question (confirmDialog, #2535): its sentences, no
                // warning notice and no rule list.
                (Array.isArray(opts.message) ? opts.message : String(opts.message).split(/\n\s*\n|\n/)).forEach(function(text) {
                    if (String(text).trim() === '') {
                        return;
                    }
                    var paragraph = document.createElement('p');
                    paragraph.className = 'ffc-confirm-message';
                    paragraph.textContent = String(text).trim();
                    body.appendChild(paragraph);
                });
            } else {
                body.appendChild(this.notice('warning', 'warning', words.logged, words.intro, {
                    role: 'note',
                    hook: 'override-reasons',
                    children: [list]
                }));
            }

            var field = null;
            var reasonMin = 0;
            var reasonMax = 0;
            if (opts.reasonField) {
                reasonMin = parseInt(opts.reasonField.min, 10) || 1;
                reasonMax = parseInt(opts.reasonField.max, 10) || 0;
                var group = document.createElement('div');
                group.className = 'ffc-form-group ffc-override-reason';
                var fieldLabel = document.createElement('label');
                fieldLabel.setAttribute('for', uid + '-reason');
                fieldLabel.textContent = String(opts.reasonField.label || '');
                field = document.createElement('textarea');
                field.id = uid + '-reason';
                field.rows = 3;
                field.required = true;
                if (reasonMax > 0) {
                    field.maxLength = reasonMax;
                }
                group.appendChild(fieldLabel);
                group.appendChild(field);
                if (opts.reasonField.hint) {
                    var hint = document.createElement('p');
                    hint.className = 'ffc-field-hint';
                    hint.id = uid + '-reason-hint';
                    hint.textContent = String(opts.reasonField.hint);
                    field.setAttribute('aria-describedby', hint.id);
                    group.appendChild(hint);
                }
                body.appendChild(group);
            }

            var match = null;
            var matchWord = '';
            if (opts.matchField && opts.matchField.word) {
                matchWord = String(opts.matchField.word);
                var matchGroup = document.createElement('div');
                matchGroup.className = 'ffc-form-group ffc-override-match';
                var matchLabel = document.createElement('label');
                matchLabel.setAttribute('for', uid + '-match');
                matchLabel.textContent = String(opts.matchField.label || '');
                match = document.createElement('input');
                match.type = 'text';
                match.id = uid + '-match';
                match.required = true;
                match.setAttribute('autocomplete', 'off');
                match.setAttribute('autocapitalize', 'characters');
                match.setAttribute('spellcheck', 'false');
                matchGroup.appendChild(matchLabel);
                matchGroup.appendChild(match);
                body.appendChild(matchGroup);
            }

            // One group of radios per question (#3348): `choiceField` is
            // the first, `choiceFields` adds more, each keyed by its `name`.
            var fields = (opts.choiceField ? [opts.choiceField] : []).concat(opts.choiceFields || []).filter(function(f) {
                return f && f.options && f.options.length;
            });
            var groups = fields.map(function(choiceField, g) {
                var radios = [];
                var choiceSet = document.createElement('fieldset');
                choiceSet.className = 'ffc-control-segmented ffc-control-segmented-fluid ffc-override-choice';
                var legend = document.createElement('legend');
                legend.textContent = String(choiceField.legend || '');
                choiceSet.appendChild(legend);
                var track = document.createElement('span');
                track.className = 'ffc-control-segmented-track';
                choiceField.options.forEach(function(option, i) {
                    var optionLabel = document.createElement('label');
                    optionLabel.className = 'ffc-control-segmented-option';
                    var radio = document.createElement('input');
                    radio.type = 'radio';
                    radio.name = uid + '-choice' + (g ? '-' + g : '');
                    radio.id = uid + '-choice-' + (g ? g + '-' : '') + (i + 1);
                    radio.value = String(option.value);
                    radio.checked = String(option.value) === String(choiceField.value);
                    var optionText = document.createElement('span');
                    optionText.className = 'ffc-control-segmented-label';
                    optionText.textContent = String(option.label || option.value);
                    optionLabel.appendChild(radio);
                    optionLabel.appendChild(optionText);
                    track.appendChild(optionLabel);
                    radios.push(radio);
                });
                choiceSet.appendChild(track);
                body.appendChild(choiceSet);
                return { name: String(choiceField.name || 'choice'), radios: radios };
            });

            var live = document.createElement('p');
            live.className = 'ffc-override-countdown';
            live.setAttribute('role', 'status');
            live.setAttribute('aria-live', 'polite');
            body.appendChild(live);

            var footer = document.createElement('div');
            footer.className = 'ffc-modal-footer';
            var cancel = core.button({
                label: words.cancel,
                category: 'neutral',
                icon: 'cross',
                attrs: { 'data-ffc-override': 'cancel' }
            });
            // The label is the countdown, which label() below rewrites.
            var agree = core.button({
                label: words.agree,
                category: opts.agreeCategory || 'primary',
                icon: opts.agreeIcon || 'checkmark',
                attrs: { 'data-ffc-override': 'agree' }
            });
            footer.appendChild(cancel);
            footer.appendChild(agree);

            content.appendChild(header);
            content.appendChild(body);
            content.appendChild(footer);
            dialog.appendChild(backdrop);
            dialog.appendChild(content);
            document.body.appendChild(dialog);

            return new Promise(function(resolve) {
                var left = seconds;
                var timer = null;
                var done = false;

                function reasonText() {
                    return field ? field.value.trim() : '';
                }

                function reasonOk() {
                    var length = reasonText().length;
                    return !field || (length >= reasonMin && (reasonMax === 0 || length <= reasonMax));
                }

                function matchOk() {
                    return !match || match.value.trim() === matchWord;
                }

                function label() {
                    var blocked = left > 0 || !reasonOk() || !matchOk();
                    agree.textContent = left > 0 ? words.agreeIn.replace('%d', left) : words.agree;
                    agree.disabled = blocked;
                    agree.setAttribute('aria-disabled', blocked ? 'true' : 'false');
                }

                function finish(answer) {
                    if (done) {
                        return;
                    }
                    done = true;
                    if (timer) {
                        clearInterval(timer);
                    }
                    document.removeEventListener('keydown', onKey, true);
                    if (dialog.parentNode) {
                        dialog.parentNode.removeChild(dialog);
                    }
                    if (previous && typeof previous.focus === 'function') {
                        previous.focus();
                    }
                    resolve(answer);
                }

                function onKey(e) {
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        e.stopPropagation();
                        finish(false);
                        return;
                    }
                    if (e.key !== 'Tab') {
                        return;
                    }
                    // A radio group is one tab stop, the checked radio (the
                    // first when none is): listing every radio made the trap
                    // miss a checked second one and let the focus out.
                    var stops = groups.map(function(group) {
                        return group.radios.filter(function(radio) { return radio.checked; })[0] || group.radios[0];
                    });
                    var focusable = stops.concat([field, match, cancel, agree]).filter(function(el) { return el && !el.disabled; });
                    var first = focusable[0];
                    var last = focusable[focusable.length - 1];
                    if (focusable.indexOf(document.activeElement) === -1) {
                        e.preventDefault();
                        first.focus();
                    } else if (e.shiftKey && document.activeElement === first) {
                        e.preventDefault();
                        last.focus();
                    } else if (!e.shiftKey && document.activeElement === last) {
                        e.preventDefault();
                        first.focus();
                    }
                }

                cancel.addEventListener('click', function() { finish(false); });
                backdrop.addEventListener('click', function() { finish(false); });
                function picked(radios) {
                    var radio = radios.filter(function(r) { return r.checked; })[0];
                    return radio ? radio.value : '';
                }

                agree.addEventListener('click', function() {
                    if (agree.disabled) {
                        return;
                    }
                    if (groups.length) {
                        var answers = {};
                        groups.forEach(function(group) { answers[group.name] = picked(group.radios); });
                        var answer = { choice: picked(groups[0].radios), reason: reasonText() };
                        if (opts.choiceFields) {
                            answer.choices = answers;
                        }
                        finish(answer);
                        return;
                    }
                    finish(field ? reasonText() : true);
                });
                if (field) {
                    field.addEventListener('input', label);
                }
                if (match) {
                    match.addEventListener('input', label);
                }
                document.addEventListener('keydown', onKey, true);

                label();
                // The region is in the document before it is filled, or a
                // screen reader may not announce the first sentence.
                function say(text) {
                    setTimeout(function() {
                        if (!done) {
                            live.textContent = text;
                        }
                    }, 100);
                }
                if (left > 0) {
                    say(words.countdownStart.replace('%d', left));
                    timer = setInterval(function() {
                        left -= 1;
                        label();
                        if (left <= 0) {
                            clearInterval(timer);
                            timer = null;
                            live.textContent = words.countdownEnd;
                        }
                    }, 1000);
                } else {
                    say(words.countdownEnd);
                }

                // Cancel first, as the description says: the safe answer
                // is the one a stray Enter gives.
                cancel.focus();
            });
        },

        /**
         * Set a status line beside a control (#1843): `.ffc-status` plus one
         * state class, a registry icon and the text, announced politely.
         *
         * One look for every "saving… / saved / failed" next to a button or
         * a field, in the admin and on the dashboard. The text lands through
         * `textContent`, so a server message cannot become markup. A call
         * with no state and no text clears the line and hides it.
         *
         * @param {HTMLElement|jQuery|string} target The line, or a selector for it.
         * @param {string} [state] busy | success | error | warning; anything else is plain.
         * @param {string} [text]  The text.
         * @return {HTMLElement|null} The line.
         */
        status: function(target, state, text) {
            var el = target && target.jquery ? target[0] : (typeof target === 'string' ? document.querySelector(target) : target);
            if (!el || !el.classList) {
                return null;
            }
            var icons = { busy: 'sync', success: 'success', error: 'error', warning: 'warning' };
            var known = Object.prototype.hasOwnProperty.call(icons, state);
            var value = (text === null || typeof text === 'undefined') ? '' : String(text);

            el.classList.add('ffc-status');
            el.classList.remove('is-busy', 'is-success', 'is-error', 'is-warning');
            if (!el.hasAttribute('role')) {
                el.setAttribute('role', 'status');
            }
            if (!el.hasAttribute('aria-live')) {
                el.setAttribute('aria-live', 'polite');
            }
            while (el.firstChild) {
                el.removeChild(el.firstChild);
            }

            if (!known && value === '') {
                el.setAttribute('hidden', 'hidden');
                return el;
            }

            if (known) {
                el.classList.add('is-' + state);
                var mark = document.createElement('span');
                mark.className = 'ffc-status-icon ffc-icon-' + icons[state] + ('busy' === state ? ' ffc-icon-spin' : '');
                mark.setAttribute('aria-hidden', 'true');
                el.appendChild(mark);
            }
            var label = document.createElement('span');
            label.className = 'ffc-status-text';
            label.textContent = value;
            el.appendChild(label);
            el.removeAttribute('hidden');
            return el;
        },

        /**
         * Centralized field toggle helper
         *
         * @param {jQuery|string} $trigger - Trigger element (checkbox, radio, select)
         * @param {jQuery|string} $target - Target element(s) to show/hide
         * @param {*} showValue - Value that should show the target (default: true for checkboxes, first option for others)
         * @param {Object} options - Additional options
         * @param {boolean} options.useSlide - Use slideDown/slideUp animation (default: false)
         * @param {number} options.duration - Animation duration in ms (default: 200)
         * @param {boolean} options.invertLogic - Invert the show/hide logic (default: false)
         */
        toggleFields: function($trigger, $target, showValue, options) {
            $trigger = jQuery($trigger);
            $target = jQuery($target);
            options = options || {};

            if ($trigger.length === 0 || $target.length === 0) {
                this.warn('toggleFields: trigger or target not found');
                return;
            }

            var self = this;
            var useSlide = options.useSlide || false;
            var duration = options.duration || 200;
            var invertLogic = options.invertLogic || false;

            // Determine the show value if not provided
            if (typeof showValue === 'undefined') {
                if ($trigger.is(':checkbox')) {
                    showValue = true; // Checked = show
                } else if ($trigger.is('select')) {
                    showValue = $trigger.find('option:first').val();
                }
            }

            // Function to check if target should be visible
            var shouldShow = function() {
                var currentValue;

                if ($trigger.is(':checkbox')) {
                    currentValue = $trigger.is(':checked');
                } else if ($trigger.is(':radio')) {
                    currentValue = $trigger.filter(':checked').val();
                } else {
                    currentValue = $trigger.val();
                }

                var matches = (currentValue === showValue);
                return invertLogic ? !matches : matches;
            };

            // Function to update visibility
            var updateVisibility = function() {
                var show = shouldShow();

                if (useSlide) {
                    if (show) {
                        $target.slideDown(duration);
                    } else {
                        $target.slideUp(duration);
                    }
                } else {
                    $target.toggle(show);
                }

                self.log('toggleFields: visibility updated', { show: show });
            };

            // Bind change event
            $trigger.on('change', updateVisibility);

            // Initial update
            updateVisibility();

            this.log('toggleFields: initialized', {
                trigger: $trigger.length + ' element(s)',
                target: $target.length + ' element(s)',
                showValue: showValue
            });
        },

        /**
         * Enable debug mode
         */
        enableDebug: function() {
            this.config.debug = true;
        },

        /**
         * Disable debug mode
         */
        disableDebug: function() {
            this.config.debug = false;
        }
    };

    /**
     * Dates the way the plugin prints them (#2676).
     *
     * `ffcCoreConfig.dates` carries the plugin's date and time formats
     * (Settings → General, as DateFormatter resolves them) and the WordPress
     * locale's month, weekday and meridiem names, so a script prints a date
     * exactly as the server would, never in the browser's own locale. The
     * values are wall-clock strings (`Y-m-d`, `H:i[:s]`): nothing here
     * shifts a timezone.
     */
    function dateConfig() {
        var cfg = (window.ffcCoreConfig && window.ffcCoreConfig.dates) || {};
        return {
            date: cfg.date || 'd/m/Y',
            time: cfg.time || 'H:i',
            locale: cfg.locale || undefined,
            months: cfg.months || [],
            monthsShort: cfg.monthsShort || [],
            weekdays: cfg.weekdays || [],
            weekdaysShort: cfg.weekdaysShort || [],
            meridiem: cfg.meridiem || { am: 'am', pm: 'pm', AM: 'AM', PM: 'PM' }
        };
    }

    function pad2(n) {
        return (n < 10 ? '0' : '') + n;
    }

    /**
     * Render a PHP date() format string for a wall-clock moment. Covers the
     * tokens a date or time setting uses; a backslash escapes the next
     * character, and any other character is printed as is.
     *
     * @param {string} format PHP date format.
     * @param {{y:number,m:number,d:number,h:number,i:number,s:number}} p Parts.
     * @return {string}
     */
    function formatParts(format, p) {
        var cfg = dateConfig();
        var weekday = new Date(p.y, p.m - 1, p.d).getDay();
        var hour12 = p.h % 12 === 0 ? 12 : p.h % 12;
        var out = '';
        for (var k = 0; k < format.length; k++) {
            var c = format.charAt(k);
            if (c === '\\') {
                k++;
                out += format.charAt(k);
                continue;
            }
            switch (c) {
                case 'd': out += pad2(p.d); break;
                case 'j': out += p.d; break;
                case 'D': out += cfg.weekdaysShort[weekday] || ''; break;
                case 'l': out += cfg.weekdays[weekday] || ''; break;
                case 'N': out += weekday === 0 ? 7 : weekday; break;
                case 'w': out += weekday; break;
                case 'm': out += pad2(p.m); break;
                case 'n': out += p.m; break;
                case 'F': out += cfg.months[p.m - 1] || pad2(p.m); break;
                case 'M': out += cfg.monthsShort[p.m - 1] || pad2(p.m); break;
                case 'Y': out += p.y; break;
                case 'y': out += String(p.y).slice(-2); break;
                case 'H': out += pad2(p.h); break;
                case 'G': out += p.h; break;
                case 'h': out += pad2(hour12); break;
                case 'g': out += hour12; break;
                case 'i': out += pad2(p.i); break;
                case 's': out += pad2(p.s); break;
                case 'a': out += p.h < 12 ? cfg.meridiem.am : cfg.meridiem.pm; break;
                case 'A': out += p.h < 12 ? cfg.meridiem.AM : cfg.meridiem.PM; break;
                default: out += c;
            }
        }
        return out;
    }

    /**
     * A `Y-m-d` date in the plugin's date format; `style: 'long'` writes the
     * month by name and `'longWeekday'` adds the weekday, in the WordPress
     * locale (the documented exception for day headings, #2676). Returns the
     * input unchanged when it is not a `Y-m-d` date.
     *
     * @param {string} ymd   Wall-clock date.
     * @param {string} [style] '' | 'long' | 'longWeekday'.
     * @return {string}
     */
    core.formatDate = function(ymd, style) {
        var match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(ymd || ''));
        if (!match) {
            return ymd ? String(ymd) : '';
        }
        var parts = { y: +match[1], m: +match[2], d: +match[3], h: 0, i: 0, s: 0 };
        if (style === 'long' || style === 'longWeekday') {
            var options = { year: 'numeric', month: 'long', day: 'numeric' };
            if (style === 'longWeekday') {
                options.weekday = 'long';
            }
            try {
                return new Date(parts.y, parts.m - 1, parts.d).toLocaleDateString(dateConfig().locale, options);
            } catch (e) {
                // An unknown locale tag: fall back to the plugin's format.
            }
        }
        return formatParts(dateConfig().date, parts);
    };

    /**
     * An `H:i` or `H:i:s` time in the plugin's time format. Returns the input
     * unchanged when it is not a time.
     *
     * @param {string} hms Wall-clock time.
     * @return {string}
     */
    core.formatTime = function(hms) {
        var match = /^(\d{1,2}):(\d{2})(?::(\d{2}))?/.exec(String(hms || ''));
        if (!match) {
            return hms ? String(hms) : '';
        }
        return formatParts(dateConfig().time, { y: 2000, m: 1, d: 1, h: +match[1], i: +match[2], s: +(match[3] || 0) });
    };

    /**
     * Site PWA's device helpers, when the page runs inside the app (#3175).
     * The app prints them as `window.SitePwa`; outside it the name is not
     * defined, and a page keeps the browser's own APIs. A version below 1
     * is a contract this plugin was not written for.
     *
     * @returns {?Object} The helpers, or null outside the app.
     */
    core.appDevice = function() {
        var app = window.SitePwa;
        if (!app || typeof app.supports !== 'function' || !(Number(app.api) >= 1)) {
            return null;
        }
        return app;
    };

    /**
     * Put a text on the clipboard (#3175). Inside the app through Site PWA's
     * `copy()`, which owns the fallback; elsewhere through the async
     * clipboard, then an off-screen selection for a browser without it.
     *
     * @param {string} text
     * @returns {Promise<boolean>} Whether the text was copied.
     */
    core.copyText = function(text) {
        var value = String(text == null ? '' : text);
        var app = core.appDevice();
        if (app && typeof app.copy === 'function' && app.supports('copy')) {
            return Promise.resolve(app.copy(value, { notice: false })).then(function(result) {
                return !!(result && result.ok);
            }, function() {
                return false;
            });
        }
        var select = function() {
            if (typeof jQuery === 'undefined' || !document.body) {
                return false;
            }
            try {
                var $ta = jQuery('<textarea readonly>').css({ position: 'fixed', top: '-1000px', opacity: 0 }).val(value).appendTo('body');
                $ta[0].select();
                var ok = typeof document.execCommand === 'function' && document.execCommand('copy');
                $ta.remove();
                return !!ok;
            } catch (e) {
                return false;
            }
        };
        var clipboard = window.navigator && window.navigator.clipboard;
        if (clipboard && typeof clipboard.writeText === 'function') {
            return clipboard.writeText(value).then(function() {
                return true;
            }, select);
        }
        return Promise.resolve(select());
    };

    // A script printed before this one may already have created the
    // namespace for its own module (`window.FFC = window.FFC || {}`).
    // Keep what it put there, but always install the core API: skipping
    // it because the name was taken left FFC.request undefined and every
    // form submission dead (#1739).
    var prior = window.FFC;
    if (prior && typeof prior === 'object') {
        Object.keys(prior).forEach(function(key) {
            if (!Object.prototype.hasOwnProperty.call(core, key)) {
                core[key] = prior[key];
            }
        });
    }
    window.FFC = core;

    /**
     * Module registry for tracking loaded modules. A module registered
     * before the core loaded keeps its entry.
     */
    window.FFC._modules = Array.isArray(window.FFC._modules) ? window.FFC._modules : [];
    
    /**
     * Register a module
     * 
     * @param {string} name - Module name
     * @param {string} version - Module version
     */
    window.FFC.registerModule = function(name, version) {
        this._modules.push({
            name: name,
            version: version,
            loadedAt: new Date()
        });
    };
    
    
    /**
     * A read-only field that holds something to copy (a shortcode, a share
     * link) selects its whole value on click, delegated on document instead
     * of an inline handler (#2996).
     */
    document.addEventListener('click', function(e) {
        var el = e.target;
        if (el && el.hasAttribute && el.hasAttribute('data-ffc-select-on-click') && typeof el.select === 'function') {
            el.select();
        }
    });

    /**
     * Copy-to-clipboard buttons. Any `.ffc-copy-link` carrying
     * `data-ffc-copy-target="<selector>"` writes the .val() of the matched
     * input to the clipboard through FFC.copyText(). Delegated on document, so it is
     * bound once at load and covers markup added later.
     */
    if (typeof jQuery !== 'undefined') {
        jQuery(document).on('click', '.ffc-copy-link[data-ffc-copy-target]', function(e) {
            e.preventDefault();
            var $btn    = jQuery(this);
            // Only an element id: jQuery() builds markup from a string that
            // starts with "<", and the attribute can come from post content (#2344).
            var target = String($btn.attr('data-ffc-copy-target') || '');
            if (!/^#[A-Za-z][\w-]*$/.test(target)) { return; }
            var node = document.getElementById(target.slice(1));
            if (!node) { return; }
            var $source = jQuery(node);
            var text = $source.val();
            var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};
            var copiedText = strings.copied || 'Copied!';
            var copyFailedText = strings.copyFailed || 'Copy failed';
            var done = function(ok) {
                var original = $btn.data('ffc-copy-original') || $btn.text();
                $btn.data('ffc-copy-original', original);
                $btn.text(ok ? copiedText : copyFailedText);
                setTimeout(function() { $btn.text(original); }, 1500);
            };
            core.copyText(text).then(done);
        });
    }

    /**
     * Honour "reduce motion" (#2344): the slides, fades and scrolls the
     * plugin's scripts run through jQuery jump to their end state instead,
     * with their callbacks run as before. `jQuery.fx.off` is page-wide, so
     * it follows the reader's own setting both ways, and is only ever
     * switched back on if this script switched it off.
     */
    function applyReducedMotion($, query) {
        if (query.matches) {
            if (!$.fx.off) {
                $.fx.off = true;
                window.FFC._motionOff = true;
            }
        } else if (window.FFC._motionOff) {
            $.fx.off = false;
            window.FFC._motionOff = false;
        }
    }
    if (typeof jQuery !== 'undefined' && jQuery.fx && typeof window.matchMedia === 'function') {
        var motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
        if (motionQuery) {
            applyReducedMotion(jQuery, motionQuery);
            var onMotionChange = function() { applyReducedMotion(jQuery, motionQuery); };
            if (typeof motionQuery.addEventListener === 'function') {
                motionQuery.addEventListener('change', onMotionChange);
            } else if (typeof motionQuery.addListener === 'function') {
                motionQuery.addListener(onMotionChange);
            }
        }
    }

    /**
     * Hold the installed app's busy hook while a form of ours has input the
     * person has not sent (rpgmem/site-pwa#84), so a new release does not
     * reload the screen under them. Typing in a form inside `.ffc-shortcode`
     * holds it; sending a form releases it. Outside the app there is no hook,
     * and nothing happens.
     *
     * @param {Document} doc The document to watch.
     * @return {void}
     */
    core.watchUnsentForms = function(doc) {
        var held = false;
        function hold(on) {
            var app = window.SitePwa;
            if (held === on || !app || typeof app.busy !== 'function') {
                return;
            }
            held = on;
            app.busy('ffc-form', on);
        }
        doc.addEventListener('input', function(e) {
            var form = e.target && e.target.closest ? e.target.closest('form') : null;
            if (form && form.closest('.ffc-shortcode')) {
                hold(true);
            }
        }, true);
        doc.addEventListener('submit', function() {
            hold(false);
        }, true);
    };
    core.watchUnsentForms(document);

    /**
     * Initialize on DOM ready
     */
    if (typeof jQuery === 'undefined') {
        console.warn('[FFC Core] jQuery not found. Some features may not work.');
    } else {
        jQuery(function($) {
            // The module itself, not window.FFC: a page or a test may replace the global.
            core.showPendingNotice();

            // Delegated confirm for destructive actions, in the plugin's dialog
            // (#2535). A script that asks for its own element has already
            // prevented the default by the time this runs, so it is left alone.
            // On yes the click is replayed once, so a link follows its href and
            // a submit button sends its form with its own name and value.
            $(document).on('click', '[data-confirm]', function(e) {
                var el = this;
                if (e.isDefaultPrevented()) {
                    return;
                }
                if (el.getAttribute('data-ffc-confirmed') === '1') {
                    el.removeAttribute('data-ffc-confirmed');
                    return;
                }
                e.preventDefault();
                core.confirmDialog({
                    message: el.getAttribute('data-confirm') || '',
                    category: el.getAttribute('data-confirm-category') || 'danger',
                    icon: el.getAttribute('data-confirm-icon') || 'delete'
                }).then(function(agreed) {
                    if (agreed) {
                        el.setAttribute('data-ffc-confirmed', '1');
                        el.click();
                    }
                });
            });
        });
    }

})(window);