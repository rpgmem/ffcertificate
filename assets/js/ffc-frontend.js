/**
 * Free Form Certificate - Frontend JavaScript
 * Handles form submission, verification, and delegates masks to FFC.Frontend
 *
 * PDF Generation: Uses ffc-pdf-generator.js (shared module)
 * Utilities: Uses ffc-frontend-helpers.js (modular)
 *
 * @version 3.1.0 - Cleaned up defensive code
 *
 * Changelog:
 * v3.1.0: Removed defensive backward compatibility code - uses FFC.Frontend namespace exclusively
 * v3.0.0: REFACTORED - Updated to use FFC.Frontend namespace (backward compatible)
 * v2.9.12: REFACTORED - Moved masks and messages to ffc-frontend-utils.js
 * v2.9.11: Fixed 4 frontend bugs (layout, captcha, error display, CPF/RF mask)
 */

(function($) {
    'use strict';

    /**
     * 6.6.4 follow-up (#361 Sprint 1) — browser-environment diagnostic
     * log. Was inside ffc-geofence-frontend.js (ran always-on, polluted
     * console for every visitor). Moved here so it covers ALL form
     * pages (not just geofenced ones) and gated on the new
     * `debug_browser_env` toggle.
     *
     * Captures:
     *   - Service worker registrations — typically empty; populated on
     *     hosts that bundle a PWA shell SW that can intercept admin-
     *     ajax and break the nonce flow.
     *   - Clipboard write permission — relevant for the Copy buttons
     *     on the 6.6.2 success card. Chromium reports
     *     granted/prompt/denied; iOS Safari rejects the query, which
     *     itself is a signal worth logging.
     *
     * Default OFF. Toggle in Settings → Debug → Browser environment.
     */
    function ffcLogBrowserEnvDiagnostics() {
        if (typeof window.ffcAjax === 'undefined'
            || !window.ffcAjax.debug_browser_env) {
            return;
        }

        try {
            if (navigator.serviceWorker && typeof navigator.serviceWorker.getRegistrations === 'function') {
                navigator.serviceWorker.getRegistrations().then(function (regs) {
                    var scopes = regs.map(function (r) { return r.scope; });
                    console.info('[FFC Diagnostics] Service workers:', scopes.length, scopes);
                }).catch(function () {
                    // Some legacy browsers reject the promise outright.
                });
            } else {
                console.info('[FFC Diagnostics] Service workers: API not available');
            }
        } catch (e) {
            // Diagnostics must never break the form flow.
        }

        try {
            if (navigator.permissions && typeof navigator.permissions.query === 'function') {
                navigator.permissions.query({ name: 'clipboard-write' }).then(function (status) {
                    console.info('[FFC Diagnostics] Clipboard write permission:', status.state);
                }).catch(function () {
                    console.info('[FFC Diagnostics] Clipboard write permission: not queryable');
                });
            } else {
                console.info('[FFC Diagnostics] Permissions API: not available');
            }
        } catch (e) {
            // Swallow.
        }
    }

    // Fire diagnostic log once on script load, before any form
    // interaction. The gate is inside the function so the cost is
    // a single property read when the toggle is off.
    ffcLogBrowserEnvDiagnostics();

    /**
     * Show an accessible inline alert message instead of window.alert()
     *
     * @param {string} message - Message text
     * @param {jQuery|null} $context - Element near which to show the message (falls back to body)
     */
    function showAccessibleAlert(message, $context) {
        // Remove any previous transient alerts
        $('[data-ffc-notice="accessible-alert"]').remove();

        var $alert = $(FFC.notice('danger', 'error', message, '', { role: 'alert', hook: 'accessible-alert' }));

        if ($context && $context.length) {
            $context.before($alert);
        } else {
            $('body').prepend($alert);
        }

        // Auto-remove after 8 seconds
        setTimeout(function() {
            $alert.fadeOut(300, function() { $(this).remove(); });
        }, 8000);

        // Focus the alert for screen readers
        $alert.attr('tabindex', '-1').focus();
    }

    /**
     * sessionStorage key carrying the code typed into the magic-link error
     * card across the reload to the full verification form (#1893).
     */
    var AUTH_CODE_PREFILL_KEY = 'ffc_verify_auth_code';

    /**
     * Reduce a value to what an authentication code can contain: letters,
     * digits and dashes, at most 16 characters (the input's maxlength).
     *
     * @param {*} value Raw value.
     * @return {string} Sanitised code, possibly empty.
     */
    function sanitizeAuthCode(value) {
        return String(value == null ? '' : value)
            .trim()
            .replace(/[^A-Za-z0-9-]/g, '')
            .slice(0, 16);
    }

    /**
     * Prefill the verification form with the code the visitor typed into
     * the error card before the reload (#1893). Read once and removed, never
     * submitted: the captcha still gates the request.
     */
    function prefillAuthCode() {
        var code = '';
        try {
            code = window.sessionStorage.getItem(AUTH_CODE_PREFILL_KEY) || '';
            window.sessionStorage.removeItem(AUTH_CODE_PREFILL_KEY);
        } catch (e) {
            return;
        }
        code = sanitizeAuthCode(code);
        if (!code) {
            return;
        }
        var $input = $('.ffc-verification-form input[name="ffc_auth_code"]').first();
        if ($input.length && !$input.val()) {
            $input.val(code);
        }
    }

    /**
     * Handle magic link verification (automatic on page load)
     * 
     * v2.8.0: Supports both query string (?token=) and hash (#token=)
     * v2.9.0: Hash format preferred to avoid WordPress redirects
     * Format: /valid/#token=xxx
     */
    function handleMagicLinkVerification() {
        var $container = $('.ffc-magic-link-container, .ffc-verification-auto-check');
        
        if ($container.length === 0) {
            return; // No verification container on this page
        }

        var token = null;
        
        // Priority 1: Get token from data attribute (pre-loaded from query string)
        token = $container.data('token');
        
        // Priority 2: Get token from URL hash (#token=xxx)
        if (!token && window.location.hash) {
            var hash = window.location.hash;
            
            // Remove leading # if present
            if (hash.startsWith('#')) {
                hash = hash.slice(1);
            }
            
            var hashParams = new URLSearchParams(hash);
            token = hashParams.get('token');

            // console.log('[FFC] Hash detected:', window.location.hash);
            // console.log('[FFC] Token extracted from hash:', token ? token.substring(0, 8) + '...' : 'null');
        }
        
        // Priority 3: Get token from query string (?token=xxx) - fallback
        if (!token) {
            var urlParams = new URLSearchParams(window.location.search);
            token = urlParams.get('token');
        }
        
        if (!token) {
            // No token found - show manual form (already visible by default)
            return;
        }

        // A signed QR code (#2639) is checked in the browser at once, so the
        // result stands even when the site does not answer.
        var signedCheck = startSignedCheck();

        // Auto-verify with token - hide manual form, show loading
        $container.find('.ffc-verification-manual').hide();
        $container.find('.ffc-verify-loading').show();

        FFC.request('ffc_verify_magic_token', { token: token })
            .then(function (data) {
                displayVerificationResult(data, $container);
                showSignedCheck(signedCheck, $container, data && data.integrity_hash);
            })
            .catch(function (err) {
                if (err && err.fromServer) {
                    showVerificationError(err.message || 'Invalid token', $container);
                } else {
                    showVerificationError('Connection error. Please try again.', $container);
                }
                showSignedCheck(signedCheck, $container, '');
            });
    }

    /**
     * Start checking the signed payload of the QR code that opened the page
     * (#2639), or return null when the verifier is not loaded.
     *
     * The check always runs: a page opened without a payload verifies an
     * empty one, which comes back malformed without touching the keys, and
     * only the notice is skipped for it (#3068). Nothing the address carries
     * decides whether the verification runs.
     *
     * @return {Promise<{present: boolean, result: object}>|null}
     */
    function startSignedCheck() {
        if (!(window.FFC && window.FFC.SignedQr) || !window.ffcSignedQr) {
            return null;
        }
        var signed = window.FFC.SignedQr.signedFrom(window.location.hash);
        return window.FFC.SignedQr.verify(signed, window.ffcSignedQr.keys).then(function (result) {
            return { present: signed !== '', result: result };
        });
    }

    /**
     * Put the signed QR code's result at the top of the verification result.
     *
     * @param {Promise<{present: boolean, result: object}>|null} check From startSignedCheck().
     * @param {jQuery} $container Verification container.
     * @param {string} currentHash The record hash the site holds now; '' when unknown.
     */
    function showSignedCheck(check, $container, currentHash) {
        if (!check) {
            return;
        }
        check.then(function (outcome) {
            // A page opened without a signed payload has nothing to show.
            if (!outcome.present) {
                return;
            }
            var d = window.FFC.SignedQr.describe(outcome.result, window.ffcSignedQr.strings, currentHash || '', window.ffcSignedQr.dates);
            $container.find('[data-ffc-notice="signed-qr"]').remove();
            $container.prepend(FFC.notice(d.tone, d.icon, d.lines, d.title, { role: 'note', hook: 'signed-qr' }));
        });
    }
    
    /**
     * Display verification result
     * 
     * ✅ v2.9.8: Use HTML from backend directly (beautiful layout)
     * ✅ v2.9.10: Add pdf_data to download button
     */
    function displayVerificationResult(data, $container) {
        // ✅ Priority: Use HTML from backend (v2.9.7+ beautiful layout)
        if (data.html) {
            $container.html(data.html);
            
            // ✅ v2.9.10: Add pdf_data to download button
            if (data.pdf_data) {
                var $downloadBtn = $container.find('.ffc-download-btn, .ffc-download-pdf-btn');
                if ($downloadBtn.length) {
                    $downloadBtn.attr('data-pdf-data', JSON.stringify(data.pdf_data));
                    // console.log('[FFC] PDF data added to button');
                }
            }
            
            return;
        }
        
        // Fallback: Legacy format
        var html = '<div class="ffc-verification-success">';
        html += '<h3>' + (ffcAjax.strings.certificateValid || 'Document Valid!') + '</h3>';
        
        if (data.html_preview) {
            html += '<div class="ffc-certificate-preview">' + data.html_preview + '</div>';
        }
        
        if (data.form_title) {
            html += '<p><strong>' + (ffcAjax.strings.formTitle || 'Form') + ':</strong> ' + data.form_title + '</p>';
        }
        
        if (data.auth_code) {
            html += '<p><strong>' + (ffcAjax.strings.authCode || 'Auth Code') + ':</strong> ' + data.auth_code + '</p>';
        }
        
        if (data.submission_date) {
            html += '<p><strong>' + (ffcAjax.strings.issueDate || 'Issue Date') + ':</strong> ' + data.submission_date + '</p>';
        }
        
        if (data.template || data.pdf_data) {
            var pdfDataToUse = data.pdf_data || {
                template: data.template,
                form_title: data.form_title,
                submission: data.submission,
                bg_image: data.bg_image
            };
            
            // `ffc-download-pdf-btn` is the hook the click handler reads (#1880).
            html += FFC.buttonHtml({
                label: ffcAjax.strings.downloadPDF || 'Download PDF',
                category: 'primary',
                icon: 'download',
                className: 'ffc-download-pdf-btn',
                attrs: { 'data-pdf-data': JSON.stringify(pdfDataToUse) }
            });
        }
        
        html += '</div>';
        
        $container.html(html);
    }
    
    /**
     * Show verification error — uses the same .ffc-certificate-preview
     * card structure as the success path so the visual identity stays
     * consistent across success / error states (6.7.4). The red-gradient
     * header + the .ffc-status-badge-error pill live in CSS so the
     * markup here is just structural.
     */
    function showVerificationError(message, $container) {
        var s = (ffcAjax && ffcAjax.strings) || {};
        // `.ffc-verification-error` kept as secondary class so the
        // 4 pre-6.7.4 `frontend-extra.test.js` cases that query it
        // (and any 3rd-party CSS hooking it) keep working.
        var html = '<div class="ffc-certificate-preview ffc-error ffc-verification-error">';
        html += '<div class="ffc-preview-header">';
        html += '<span class="ffc-status-badge ffc-status-badge-error ffc-icon-error">' + (s.certificateInvalid || 'Document Invalid') + '</span>';
        html += '</div>';
        html += '<div class="ffc-preview-body">';
        html += '<p class="ffc-error-message">' + message + '</p>';
        html += '<div class="ffc-manual-verification-form">';
        html += '<h4>' + (s.tryManually || 'Or try manual verification') + ':</h4>';
        html += '<input type="text" class="ffc-manual-auth-code" placeholder="' + (s.enterAuthCode || 'Enter validation code') + '">';
        // `ffc-manual-verify-btn` is the hook its click handler reads (#1880).
        // It must NOT carry `ffc-download-btn`: that class is the PDF
        // handler's hook, and one click would run both (#1893).
        html += FFC.buttonHtml({
            label: s.verify || 'Verify',
            category: 'primary',
            icon: 'checkmark',
            className: 'ffc-manual-verify-btn'
        });
        html += '</div>';
        html += '</div>';
        html += '</div>';

        $container.html(html);
    }

    /**
     * Handle manual verification form submit
     */
    $(document).on('submit', '.ffc-verification-form', function(e) {
        var $form = $(this);
        var $authCode = $form.find('input[name="ffc_auth_code"]');

        // `.ffc-verification-form` is also the class on the public CSV
        // download's form, which is a NATIVE post to admin-post.php — the
        // no-JavaScript path that exists on purpose. This handler is delegated
        // from `document`, so it sees that form whenever both shortcodes share
        // a page, and it must let it through untouched: the guard runs BEFORE
        // preventDefault(), and it tests for the field's existence rather than
        // its value, because `.val()` on an empty set is `undefined` and
        // `undefined.trim()` throws — after the submit was already cancelled.
        if (!$authCode.length) {
            return;
        }

        e.preventDefault();

        var authCode = ($authCode.val() || '').trim();

        if (!authCode) {
            showAccessibleAlert(ffcAjax.strings.enterCode || 'Please enter the code', $form);
            return;
        }

        // Normalised in place, so what is submitted is what the visitor sees.
        $authCode.val(authCode);

        // SERIALIZE THE FORM — do not list the fields (#1305).
        //
        // This used to hand-build the payload from four named inputs, two of
        // them the math captcha's. Under ALTCHA the widget posts a single field
        // named `altcha`, which appeared in no list, so the solved proof was
        // never sent and the server answered "Please complete the
        // verification" — with the widget sitting there green.
        //
        // The widget's hidden input IS reachable this way: the element is
        // registered without a shadow root (the `use_shadow_dom` argument of
        // its `create_custom_element` call is absent in the vendored 3.3.0
        // bundle), so the input lands in the light DOM inside the form. That is
        // also why the two sibling paths — `ffc_submit_form` here and the
        // booking form in ffc-calendar-frontend.js — were never affected: both
        // already serialize.
        //
        // Serializing rather than adding `altcha` to the list is the point: a
        // field a future provider introduces travels on its own, and this class
        // of defect cannot come back.
        FFC.request('ffc_verify_certificate', $form.serialize())
            .then(function (data) {
                displayVerificationResult(data, $form.closest('.ffc-verification-container'));
            })
            .catch(function (err) {
                if (!(err && err.fromServer)) {
                    showAccessibleAlert(ffcAjax.strings.connectionError || 'Connection error', $form);
                    return;
                }
                // Refresh captcha if the server signalled it.
                if (err.data && err.data.refresh_captcha) {
                    FFC.Frontend.UI.refreshCaptcha($form, err.data);
                }
                // Show error inline without destroying the form.
                var errorMsg = err.message || (ffcAjax.strings.error || 'Error');
                var notice = FFC.notice('danger', 'error', errorMsg, '', { role: 'alert', hook: 'verify-error' });
                var $previous = $form.find('[data-ffc-notice="verify-error"]');
                if ($previous.length) {
                    $previous.replaceWith(notice);
                } else {
                    $form.find('.ffc-form-field').first().before(notice);
                }
            });
    });

    /**
     * Handle manual verify button (in error state - magic link failures)
     * Re-renders the full verification form so user can enter code with captcha
     */
    $(document).on('click', '.ffc-manual-verify-btn', function() {
        // Carry the typed code to the reloaded form (#1893). It travels in
        // sessionStorage, not the URL, so it stays out of history, server
        // logs and the page-cache key; prefillAuthCode() reads it once.
        var code = sanitizeAuthCode(
            $(this).closest('.ffc-manual-verification-form').find('.ffc-manual-auth-code').val()
        );
        if (code) {
            try {
                window.sessionStorage.setItem(AUTH_CODE_PREFILL_KEY, code);
            } catch (e) {
                // Storage blocked (private mode, disabled site data): the
                // reload still works, the visitor types the code again.
            }
        }
        // Reload the page to get a fresh form with captcha
        window.location.href = window.location.pathname;
    });

    /**
     * ✅ PDF Download (uses shared ffc-pdf-generator.js)
     */
    $(document).on('click', '.ffc-download-pdf-btn, .ffc-download-btn', function() {
        // 6.6.2 (Sprint 4) — offline check. The PDF generation itself is
        // client-side and would technically work offline, but the certificate
        // background image is fetched from the server. Failing fast with a
        // clear message beats html2canvas rendering a half-broken canvas.
        if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            showAccessibleAlert(ffcAjax.strings.offlineMessage || 'You appear to be offline. Reconnect to the internet and try again.', $(this).parent());
            return;
        }
        try {
            var pdfData = JSON.parse($(this).attr('data-pdf-data') || '{}');
            var filename = pdfData.filename || 'certificate.pdf';

            // ✅ Uses shared PDF generator module
            if ((window.FFC && window.FFC.PdfGenerator && typeof window.FFC.PdfGenerator.generatePDF === 'function')) {
                window.FFC.PdfGenerator.generatePDF(pdfData, filename);
            } else {
                console.error('[FFC] PDF generator not loaded');
                showAccessibleAlert(ffcAjax.strings.pdfLibrariesFailed || 'PDF generation not available', $(this).parent());
            }
        } catch (e) {
            console.error('[FFC] Error parsing PDF data:', e);
            showAccessibleAlert(ffcAjax.strings.error || 'Error occurred', $(this).parent());
        }
    });

    /**
     * Hide the platform-guidance lines that don't apply to the visitor's
     * device. The matching line stays visible.
     *
     * @param {jQuery} $form Form (or success card) container.
     */
    function filterPlatformGuidance($form) {
        var platform = FFC.Platform.os();
        $form.find('.ffc-success-where-is-file li[data-platform]').each(function () {
            var $li = $(this);
            if ($li.attr('data-platform') !== platform) {
                $li.hide();
            }
        });
    }

    /**
     * Copy-to-clipboard handler for the success card (auth code + magic
     * link). Falls back to the legacy document.execCommand path on
     * browsers without async clipboard (older mobile Safari).
     */
    $(document).on('click', '.ffc-copy-btn', function () {
        var $btn = $(this);
        var text = $btn.attr('data-ffc-copy') || '';
        if (!text) {
            return;
        }
        var originalLabel = $btn.data('ffc-original-label');
        if (typeof originalLabel === 'undefined') {
            originalLabel = $btn.text();
            $btn.data('ffc-original-label', originalLabel);
        }
        var copiedLabel = (ffcAjax.strings && ffcAjax.strings.copied) || 'Copied!';
        var failedLabel = (ffcAjax.strings && ffcAjax.strings.copyFailed) || 'Could not copy';

        var showFeedback = function (ok) {
            $btn.text(ok ? copiedLabel : failedLabel);
            setTimeout(function () {
                $btn.text(originalLabel);
            }, 2000);
        };

        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            navigator.clipboard.writeText(text).then(function () {
                showFeedback(true);
            }, function () {
                showFeedback(legacyClipboardCopy(text));
            });
            return;
        }
        showFeedback(legacyClipboardCopy(text));
    });

    function legacyClipboardCopy(text) {
        try {
            var $ta = $('<textarea>').css({ position: 'fixed', top: '-1000px', opacity: 0 }).val(text).appendTo('body');
            $ta[0].select();
            var ok = document.execCommand && document.execCommand('copy');
            $ta.remove();
            return !!ok;
        } catch (e) {
            return false;
        }
    }

    /**
     * Handle form submission
     * 
     * ✅ v3.0.0: Updated to use FFC.Frontend namespace (backward compatible)
     */
    function handleFormSubmission() {
        $(document).on('submit', '.ffc-submission-form, .ffc-form', function(e) {
            e.preventDefault();
            
            var $form = $(this);
            var $submitBtn = $form.find('button[type="submit"]');
            var originalBtnText = $submitBtn.text();
            
            // Basic validation. An empty required field says so under
            // itself, in the field-message standard (#1844); the summary
            // alert below still names the problem for the whole form.
            var isValid = true;
            $form.find('[required]').each(function() {
                // Only the message this check put there is withdrawn, so a
                // CPF/RF verdict from the mask is left standing.
                if (!$(this).val()) {
                    isValid = false;
                    FFC.fieldMessage(this, 'error', FFC.requiredMessage());
                    $(this).data('ffcEmptyRequired', true);
                } else if ($(this).data('ffcEmptyRequired')) {
                    FFC.clearFieldMessage(this);
                    $(this).removeData('ffcEmptyRequired');
                }
            });
            
            // 6.6.2 (Sprint 4) — offline detection. The AJAX would fail
            // with a generic connectionError anyway, but the user has no
            // way to act on that. Telling them "you appear to be offline"
            // points at the actual fix.
            if (typeof navigator !== 'undefined' && navigator.onLine === false) {
                showAccessibleAlert(ffcAjax.strings.offlineMessage || 'You appear to be offline. Reconnect to the internet and try again.', $form);
                return;
            }

            if (!isValid) {
                showAccessibleAlert(ffcAjax.strings.fillRequired || 'Please fill all required fields', $form);
                // Focus the first invalid field
                $form.find('.is-invalid').first().focus();
                return;
            }
            
            // Disable submit button
            $submitBtn.prop('disabled', true).text(ffcAjax.strings.processing || 'Processing...');
            
            // Prepare form data (FFC.request appends action + nonce).
            var formData = $form.serialize();

            // The GPS reading goes with the submission: the server decides
            // the area by it (#2040).
            var geoFields = window.FFC && window.FFC.Geofence && typeof window.FFC.Geofence.submissionFields === 'function'
                ? window.FFC.Geofence.submissionFields($form)
                : Promise.resolve('');

            geoFields
                .then(function (fields) {
                    return FFC.request('ffc_submit_form', formData + fields);
                })
                .then(function (data) {
                    if (!data) {
                        FFC.Frontend.UI.showFormError($form, ffcAjax.strings.error || 'Error occurred');
                        $submitBtn.prop('disabled', false).text(originalBtnText);
                        return;
                    }
                    // The quiz's "stay on this page" notice sits above the
                    // title, outside the form the response replaces; it is
                    // done once the attempt is in (#1842), as is the
                    // sign-up note above an on-site sign-up (#2968).
                    $form.closest('.ffc-form-wrapper').find('[data-ffc-notice="quiz-leave"], [data-ffc-notice="terminal-join"]').remove();
                    if (data.html && (data.notice || (data.quiz && data.quiz.pending))) {
                        // An attempt a person has still to grade (#1732), or
                        // a reprint whose link went by e-mail (#2241), is
                        // a system notice: it takes the place of the form
                        // and sits above the title, like the form's other
                        // notices (#1842).
                        var $wrapper = $form.closest('.ffc-form-wrapper');
                        var $title = $wrapper.children('.ffc-form-title').first();
                        if ($title.length) {
                            $title.before(data.html);
                            $form.remove();
                        } else {
                            $form.html(data.html);
                        }
                    } else if (data.html) {
                        $form.html(data.html);
                        // Add PDF data to download button if available
                        if (data.pdf_data) {
                            var $downloadBtn = $form.find('.ffc-download-btn, .ffc-download-pdf-btn');
                            if ($downloadBtn.length) {
                                $downloadBtn.attr('data-pdf-data', JSON.stringify(data.pdf_data));
                            }
                        }
                        // Show only the platform-specific "where is my file"
                        // hint relevant to this device. The other lines stay
                        // in the DOM (so a forwarded link still renders them
                        // if JS is disabled), just hidden visually here.
                        filterPlatformGuidance($form);
                    } else {
                        FFC.Frontend.UI.showFormSuccess($form, '');
                    }
                    // Auto-download PDF if available
                    if (data.pdf_data && (window.FFC && window.FFC.PdfGenerator && typeof window.FFC.PdfGenerator.generatePDF === 'function')) {
                        setTimeout(function () {
                            var filename = data.pdf_data.filename || 'certificate.pdf';
                            window.FFC.PdfGenerator.generatePDF(data.pdf_data, filename);
                        }, 500);
                    }
                })
                .catch(function (err) {
                    // Rate-limit path (server returns 429 with rate_limit
                    // flag); the legacy code read it via xhr.responseJSON,
                    // which FFC.request doesn't surface for connection
                    // errors. Server-issued protocol errors carry err.data.
                    // The countdown shows only when the server says so and
                    // knows the wait (#2339); otherwise the refusal reads
                    // like any other and the button comes back at once.
                    if (err && err.data && err.data.rate_limit && false !== err.data.countdown && (parseInt(err.data.wait_seconds, 10) || 0) > 0) {
                        // The helper holds the button until the wait ends
                        // and then restores this label (#1846).
                        FFC.Frontend.RateLimit.show(err.data.message, err.data.wait_seconds, $form, originalBtnText);
                        return;
                    }
                    // A 429 arrives on the transport's failure path, so it is
                    // not `fromServer`; without the countdown it still reads
                    // as the server's refusal, not a connection error.
                    if (err && err.data && err.data.rate_limit) {
                        FFC.Frontend.UI.showFormError($form, err.data.message || ffcAjax.strings.error || 'Error occurred');
                        $submitBtn.prop('disabled', false).text(originalBtnText);
                        return;
                    }
                    if (err && err.fromServer) {
                        FFC.Frontend.UI.showFormError($form, err.message || ffcAjax.strings.error || 'Error occurred');
                        markQuizResults($form, err.data && err.data.quiz ? err.data.quiz.results : null);
                        if (err.data && err.data.refresh_captcha) {
                            FFC.Frontend.UI.refreshCaptcha($form, err.data);
                        }
                    } else {
                        showAccessibleAlert(ffcAjax.strings.connectionError || 'Connection error', $form);
                    }
                    $submitBtn.prop('disabled', false).text(originalBtnText);
                });
        });
    }

    /**
     * Mark each scored question right or wrong after a quiz attempt, when
     * the form shows it (#1730). Names the verdict, never the answer.
     *
     * @param {jQuery} $form
     * @param {{fields: Object<string, boolean>}|null} results
     */
    function markQuizResults($form, results) {
        $form.find('.ffc-quiz-verdict').remove();
        $form.find('.ffc-quiz-right, .ffc-quiz-wrong').removeClass('ffc-quiz-right ffc-quiz-wrong');
        if (!results || !results.fields) {
            return;
        }
        var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};
        Object.keys(results.fields).forEach(function(name) {
            var $input = $form.find('[name="' + name + '"], [name="' + name + '[]"]').first();
            var $field = $input.closest('.ffc-form-field');
            if (!$field.length) {
                return;
            }
            var right = results.fields[name] === true;
            $field.addClass(right ? 'ffc-quiz-right' : 'ffc-quiz-wrong');
            $('<p class="ffc-quiz-verdict"></p>')
                .addClass(right ? 'ffc-icon-checkmark' : 'ffc-icon-cross')
                .text(right ? (strings.quizCorrect || 'Correct') : (strings.quizIncorrect || 'Incorrect'))
                .appendTo($field);
        });
    }

    /**
     * Setup MutationObserver to re-apply masks when DOM changes
     */
    function setupDynamicMaskObserver() {
        if (!FFC.Frontend.Masks) {
            console.warn('[FFC] Frontend helpers not loaded - dynamic masks disabled');
            return;
        }
        
        // Create observer instance
        var observer = new MutationObserver(function(mutations) {
            var needsAuthMask = false;
            var needsCpfMask = false;
            var needsTicketMask = false;
            
            mutations.forEach(function(mutation) {
                // Only process added nodes
                if (mutation.addedNodes.length === 0) {
                    return;
                }
                
                mutation.addedNodes.forEach(function(node) {
                    // Skip text nodes
                    if (node.nodeType !== 1) {
                        return;
                    }
                    
                    var $node = $(node);
                    
                    // Check for auth code inputs
                    if ($node.hasClass('ffc-manual-auth-code') || 
                        $node.find('.ffc-manual-auth-code').length ||
                        $node.find('.ffc-verify-input').length) {
                        needsAuthMask = true;
                    }
                    
                    // Check for CPF/RF inputs
                    if ($node.attr('name') === 'cpf_rf' || 
                        $node.attr('name') === 'cpf' ||
                        $node.find('input[name="cpf_rf"], input[name="cpf"]').length) {
                        needsCpfMask = true;
                    }
                    
                    // Check for ticket fields
                    if ($node.attr('name') === 'ffc_ticket' ||
                        $node.hasClass('ffc-ticket-input') ||
                        $node.find('input[name="ffc_ticket"], .ffc-ticket-input').length) {
                        needsTicketMask = true;
                    }
                });
            });
            
            // Apply masks if needed (debounced)
            if (needsAuthMask || needsCpfMask || needsTicketMask) {
                clearTimeout(observer.maskTimeout);
                observer.maskTimeout = setTimeout(function() {
                    if (needsAuthMask) {
                        FFC.Frontend.Masks.applyAuthCode();
                        // console.log('[FFC] Auth code mask re-applied');
                    }

                    if (needsCpfMask) {
                        FFC.Frontend.Masks.applyCpfRf();
                        // console.log('[FFC] CPF/RF mask re-applied');
                    }

                    if (needsTicketMask) {
                        FFC.Frontend.Masks.applyTicket();
                        // console.log('[FFC] Ticket mask re-applied');
                    }
                }, 50);
            }
        });
        
        // Configuration
        var config = {
            childList: true,  // Observe direct children
            subtree: true     // Observe all descendants
        };
        
        // Start observing document body
        observer.observe(document.body, config);

        // console.log('[FFC] MutationObserver initialized for dynamic masks');

        // Return observer for cleanup if needed
        return observer;
    }

    // Initialize on document ready
    /**
     * Ask the PDF generator for its libraries when this page is about to
     * need them (#2241).
     */
    function loadPdfLibrariesOnDemand() {
        var generator = (window.FFC || {}).PdfGenerator;
        if (!generator || typeof generator.load !== 'function') {
            return;
        }
        var load = function () { generator.load(); };

        if ($('.ffc-verification-form, .ffc-magic-link-container').length) {
            if (document.readyState === 'complete') {
                load();
            } else {
                $(window).one('load', load);
            }
        }

        $(document).one('focusin', '.ffc-submission-form :input, .ffc-form :input', load);
    }

    $(document).ready(function() {
        // Delay magic link to ensure hash is available
        setTimeout(function() {
            handleMagicLinkVerification();
        }, 100);
        
        handleFormSubmission();

        prefillAuthCode();

        // Apply masks using FFC.Frontend.Masks
        if (FFC.Frontend.Masks) {
            FFC.Frontend.Masks.applyAuthCode();
            // console.log('[FFC] Auth code mask applied');

            FFC.Frontend.Masks.applyCpfRf();
            // console.log('[FFC] CPF/RF mask applied');

            FFC.Frontend.Masks.applyTicket();
            // console.log('[FFC] Ticket mask applied');

            // Setup dynamic mask observer
            setupDynamicMaskObserver();
        } else {
            console.warn('[FFC] Frontend helpers not loaded - masks disabled');
        }

        // Auto-resize textareas on input
        $(document).on('input', '.ffc-textarea', function() {
            this.style.setProperty('height', 'auto', 'important');
            this.style.setProperty('height', this.scrollHeight + 'px', 'important');
        });

        // The PDF libraries come when a page is about to need them (#2241):
        // on the first focus in a form field, and right after the page loads
        // where a certificate is shown without a form to fill (verification,
        // the magic link). A submit that arrives first waits for them.
        loadPdfLibrariesOnDemand();

        // Tell the boot watchdog the form can be sent (#2030): this setup
        // ran, and what a submit goes through is on the page — the request
        // helper and the PDF generator, which fetches its libraries itself.
        if (window.FFC && FFC.Preflight
            && typeof FFC.request === 'function'
            && FFC.PdfGenerator && typeof FFC.PdfGenerator.generatePDF === 'function'
            && typeof FFC.PdfGenerator.load === 'function') {
            FFC.Preflight.ready('frontend');
        }
    });

    // console.log('[FFC Frontend] Script loaded v3.1.0 (cleaned up defensive code)');

})(jQuery);