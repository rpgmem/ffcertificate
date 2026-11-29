/**
 * FFC Admin - PDF Management Module
 * v3.1.0 - Extracted from ffc-admin.js
 *
 * Handles PDF template management, background images, and PDF downloads
 *
 * Dependencies:
 * - jQuery
 * - WordPress Media API (wp.media)
 * - FFC Core (for notifications via window.FFC.Admin.notify)
 * - window.FFC.PdfGenerator.generatePDF() - Shared PDF generator module
 *
 * @since 3.1.0
 */

(function($, FFC) {
    'use strict';

    /**
     * Write content into the certificate-layout textarea.
     *
     * Thin wrapper over the shared `window.FFC.CodeEditor.setContent()`
     * (assets/js/ffc-code-editor-core.js): the #ffc_pdf_layout textarea is
     * wrapped by WordPress CodeMirror, which does NOT pick up direct
     * `$textarea.val()` writes, so the write is routed through the editor API
     * when an instance is mounted (falls back to the plain textarea otherwise).
     *
     * @param {jQuery} $textarea The #ffc_pdf_layout jQuery node.
     * @param {string} content   New textarea content.
     */
    function setLayoutContent($textarea, content) {
        window.FFC.CodeEditor.setContent($textarea, content);
    }

    /**
     * Insert an HTML snippet at the cursor of the certificate-layout editor.
     *
     * Thin wrapper over the shared `window.FFC.CodeEditor.insertAtCursor()`:
     * prefers the CodeMirror caret (so the image lands where the user is
     * typing) and falls back to appending to the raw textarea when CodeMirror
     * hasn't mounted (JS-lite, tests).
     *
     * @param {jQuery} $textarea The #ffc_pdf_layout jQuery node.
     * @param {string} snippet   HTML to insert.
     */
    function insertAtCursor($textarea, snippet) {
        window.FFC.CodeEditor.insertAtCursor($textarea, snippet);
    }

    // ==========================================================================
    // TEMPLATE MANAGEMENT
    // ==========================================================================

    // Load Template button - Opens modal to select template
    $(document).on('click', '#ffc_load_template_btn', function(e) {
        e.preventDefault();
        // Templates labels come from PHP (wp_localize_script) so they're
        // translatable via Loco. The fallback list mirrors the PHP default
        // for the rare case where ffcAjax hasn't loaded yet.
        var ajaxData = (typeof ffcAjax !== 'undefined') ? ffcAjax : {};
        // The PHP side (AdminAssetsManager::discover_layout_templates) returns
        // the certificate template POOL -- post ids, since the html/ glob it
        // used to read went with that directory in 6.23.0 (#1087). An empty
        // fallback is correct: if ffcAjax never localized, the modal simply
        // shows no options instead of inventing entries the server cannot
        // resolve.
        var templates = Array.isArray(ajaxData.templates) ? ajaxData.templates : [];

        // Get localized strings with fallbacks
        var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};
        var selectTemplateText = strings.selectTemplate || 'Select a Template';
        var cancelText = strings.cancel || 'Cancel';

        // Build the modal skeleton with static HTML only; every dynamic
        // value (localized strings, per-template label/value) flows through
        // jQuery's text() / attr() so meta-characters stay literal. The
        // earlier `'<div …>' + selectTemplateText + '…'` concatenation
        // tripped CodeQL's "DOM text reinterpreted as HTML" sink even
        // though the strings come from wp_localize_script.
        var $modal = $(
            '<div id="ffc-template-modal" class="ffc-template-modal" role="dialog" aria-modal="true" aria-labelledby="ffc-template-modal-title">' +
                '<div class="ffc-template-modal-box">' +
                    '<h2 id="ffc-template-modal-title" class="ffc-template-modal-title"></h2>' +
                    '<div class="ffc-template-list"></div>' +
                    '<div class="ffc-template-modal-actions"></div>' +
                '</div>' +
            '</div>'
        );
        $modal.find('#ffc-template-modal-title').text(selectTemplateText);
        // The family's button (#1904); FFC.button() sets the label as text.
        $modal.find('.ffc-template-modal-actions').append(
            window.FFC.button({ label: cancelText, icon: 'cross', id: 'ffc-modal-cancel' })
        );

        var $list = $modal.find('.ffc-template-list');
        var defaultBadge = strings.templateDefaultBadge || 'Default template';
        var customBadge = strings.templateCustomBadge || 'My template';
        templates.forEach(function(template) {
            var $opt = $(
                '<div class="ffc-template-option">' +
                    '<strong class="ffc-template-option-label"></strong>' +
                    '<div class="ffc-template-option-kind"></div>' +
                '</div>'
            );
            // Templates are addressed by DB post id (#865). `data-file` went
            // with the `html/` glob (#1309): `discover_layout_templates()`
            // returns `'file' => ''` for every entry it produces.
            $opt.attr('data-id', (template.id != null) ? template.id : 0);
            $opt.find('strong').text(template.label);
            $opt.find('div').text(template.is_default ? defaultBadge : customBadge);
            $list.append($opt);
        });

        $('body').append($modal);

        // Cancel button
        $('#ffc-modal-cancel').on('click', function() {
            $('#ffc-template-modal').fadeOut(200, function() { $(this).remove(); });
        });

        // Click outside to close
        $('#ffc-template-modal').on('click', function(e) {
            if (e.target.id === 'ffc-template-modal') {
                $(this).fadeOut(200, function() { $(this).remove(); });
            }
        });

        // Escape key to close
        $(document).on('keydown.ffcTemplateModal', function(e) {
            if (e.key === 'Escape' && $('#ffc-template-modal').length) {
                $('#ffc-template-modal').fadeOut(200, function() { $(this).remove(); });
                $(document).off('keydown.ffcTemplateModal');
            }
        });

        // Template selection
        $('.ffc-template-option').on('click', function() {
            var templateId = $(this).data('id');
            var templateName = $(this).find('strong').text();

            $('#ffc-template-modal').remove();

            // Get localized string or fallback to English
            var confirmMsg = (typeof ffcAjax !== 'undefined' && ffcAjax.strings && ffcAjax.strings.confirmLoadTemplate)
                ? ffcAjax.strings.confirmLoadTemplate.replace('%s', templateName)
                : 'Load "' + templateName + '"? This will replace your current certificate HTML.';

            return window.FFC.confirmDialog({
                message: confirmMsg,
                confirmLabel: (typeof ffcAjax !== 'undefined' && ffcAjax.strings && ffcAjax.strings.loadTemplate) || '',
                category: 'caution',
                icon: 'template-load'
            }).then(function(agreed) {
                if (agreed) {
                    loadTemplateFile(templateId, templateName);
                }
            });
        });
    });

    // A layout that is an earlier body of a default model is offered the
    // current one (#2577). The button carries the pool id, so the update goes
    // through the same Load path, confirmation included; nothing is saved
    // until the form is.
    $(document).on('click', '#ffc_update_default_layout_btn', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var templateId = $btn.data('template-id');
        var templateName = String($btn.data('template-name') || '');
        var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};
        var confirmMsg = strings.confirmUpdateLayout
            ? strings.confirmUpdateLayout.replace('%s', templateName)
            : 'Replace this layout with the current version of "' + templateName + '"?';

        return window.FFC.confirmDialog({
            message: confirmMsg,
            confirmLabel: strings.updateLayout || '',
            category: 'caution',
            icon: 'template-load'
        }).then(function(agreed) {
            if (agreed) {
                loadTemplateFile(templateId, templateName);
            }
        });
    });

    // Load a certificate template into the layout editor.
    //
    // Primary path (#865): POST ffc_load_template with the DB pool post id
    // (template_id) — the server resolves the HTML via CertTemplateReader.
    // Replaces the old direct fetch() of
    // /wp-content/plugins/.../html/<file>, so template resolution is gated by
    // the nonce + capability check server-side.
    //
    // The by-filename branch this used to carry is gone with the `html/` glob
    // it fed (#1309). That shim was removed server-side in 6.23.0 (#1087), and
    // `ajax_load_template()` has said so in its own body ever since — the
    // client kept posting a `filename` the handler no longer reads, on a path
    // that could not be reached anyway: `discover_layout_templates()` returns
    // pool entries only, each with a real post id, so the id is never 0.
    function loadTemplateFile(templateId, displayName) {
        var showNotification = window.FFC.Admin.notify || function() {};
        var ajaxData = (typeof ffcAjax !== 'undefined') ? ffcAjax : {};
        var strings = ajaxData.strings || {};
        var ajaxUrl = ajaxData.ajax_url || (typeof ajaxurl !== 'undefined' ? ajaxurl : '');

        // Show loading notification
        var loadingText = strings.loadingTemplate || 'Loading template...';
        showNotification(loadingText, 'info', 0);

        var postData = {
            action: 'ffc_load_template',
            nonce: ajaxData.nonce || '',
            template_id: parseInt(templateId, 10) || 0,
        };

        $.post(ajaxUrl, postData)
            .done(function(response) {
                if (response && response.success) {
                    var $htmlField = $('#ffc_pdf_layout');
                    if ($htmlField.length) {
                        // #865: the load response is a structured payload
                        // { html, bg_image, bg_color }. Tolerate the legacy bare-string
                        // shape (older responses) by using response.data as-is.
                        var data = response.data;
                        var html = (data && typeof data === 'object') ? (data.html || '') : data;
                        setLayoutContent($htmlField, html);
                        // Carry the template's background image into the form's
                        // Background Image URL field so a loaded template brings
                        // its background with it (empty clears any prior value).
                        if (data && typeof data === 'object' && 'bg_image' in data) {
                            $('#ffc_bg_image_input').val(data.bg_image || '').trigger('change');
                        }
                        // The page colour travels the same way; a model saved
                        // without one is white, as the defaults are drawn.
                        if (data && typeof data === 'object' && 'bg_color' in data) {
                            $('#ffc_bg_color_input').val(data.bg_color || '#ffffff').trigger('change');
                        }
                        var successTemplate = strings.templateLoadedSuccess || 'Template "%s" loaded successfully!';
                        var successMsg = successTemplate.replace('%s', displayName || '');
                        showNotification(successMsg, 'success', 3000);
                    } else {
                        var fieldMsg = strings.htmlFieldNotFound || 'HTML field not found.';
                        showNotification(fieldMsg, 'error');
                    }
                } else {
                    var notFoundMsg = strings.templateFileNotFound || 'Template not found. It may have been removed from the template pool.';
                    showNotification(notFoundMsg, 'error', 8000);
                }
            })
            .fail(function(jqXHR) {
                var errorMsg;
                if (jqXHR && jqXHR.status === 403) {
                    errorMsg = strings.accessDenied || 'Access denied. Reload the page and try again.';
                } else if (jqXHR && jqXHR.status === 404) {
                    errorMsg = strings.templateFileNotFound || 'Template not found. It may have been removed from the template pool.';
                } else {
                    errorMsg = strings.networkError || 'Network error. Check your connection.';
                }
                showNotification(errorMsg, 'error', 8000);
            });
    }

    // Save the current layout HTML as a new template in the DB pool (#865).
    $(document).on('click', '#ffc_save_as_model_btn', function(e) {
        e.preventDefault();
        var showNotification = window.FFC.Admin.notify || function() {};
        var ajaxData = (typeof ffcAjax !== 'undefined') ? ffcAjax : {};
        var strings = ajaxData.strings || {};

        // Flush CodeMirror into the textarea before reading (mirrors preview).
        var $layout = $('#ffc_pdf_layout');
        window.FFC.CodeEditor.flush($layout);
        var html = $layout.val();
        if (!html || !html.trim()) {
            showNotification(strings.previewEmpty || 'The HTML editor is empty. Add a template first.', 'warning');
            return;
        }

        // The name is asked in the plugin's dialog (#2535): a labelled field
        // whose Save stays off until something is typed.
        return window.FFC.confirmDialog({
            message: strings.saveModelQuestion || 'Save this layout as a template in the pool?',
            title: strings.saveModelTitle || 'Save as template',
            confirmLabel: strings.saveModelConfirm || 'Save template',
            icon: 'template-save',
            reasonField: { label: strings.saveModelPrompt || 'Name for this template:', min: 1 }
        }).then(function(title) {
            if (typeof title === 'string' && title) {
                saveTemplate(title, html, ajaxData, strings, showNotification);
            }
        });
    });

    function saveTemplate(title, html, ajaxData, strings, showNotification) {

        showNotification(strings.loading || 'Loading...', 'info', 0);
        $.post(ajaxData.ajax_url || (typeof ajaxurl !== 'undefined' ? ajaxurl : ''), {
            action: 'ffc_save_template',
            nonce: ajaxData.nonce || '',
            title: title,
            html: html,
            // Round-trip the current background so a saved model carries it back
            // when re-loaded (#865).
            bg_image: $('#ffc_bg_image_input').val() || '',
            bg_color: $('#ffc_bg_color_input').val() || ''
        })
            .done(function(response) {
                if (response && response.success) {
                    showNotification((strings.templateSaved || 'Template saved!'), 'success', 3000);
                } else {
                    showNotification((strings.error || 'Error: '), 'error', 8000);
                }
            })
            .fail(function() {
                showNotification((strings.connectionError || 'Connection error.'), 'error', 8000);
            });
    }

    // ==========================================================================
    // IMPORT HTML FILE
    // ==========================================================================

    // Import HTML file button
    $(document).on('click', '#ffc_btn_import_html', function(e) {
        e.preventDefault();
        var showNotification = window.FFC.Admin.notify || function() {};

        // Try to find file input
        var $fileInput = $('#ffc_import_html_file');
        if (!$fileInput.length) {
            $fileInput = $('input[type="file"][name*="import"]');
        }

        if ($fileInput.length) {
            $fileInput.click();
        } else {
            var $tempInput = $('<input type="file" accept=".html" hidden>');
            $('body').append($tempInput);

            $tempInput.on('change', function(e) {
                var file = e.target.files[0];
                if (!file) return;

                var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};

                if (file.type !== 'text/html' && !file.name.endsWith('.html')) {
                    var warningMsg = strings.selectHtmlFile || 'Please select an HTML file.';
                    showNotification(warningMsg, 'warning');
                    return;
                }

                var reader = new FileReader();
                reader.onload = function(e) {
                    var $htmlField = $('#ffc_pdf_layout');

                    if ($htmlField.length) {
                        setLayoutContent($htmlField, e.target.result);
                        var successMsg = strings.htmlImportedSuccess || 'HTML imported successfully!';
                        showNotification(successMsg, 'success');
                    } else {
                        var errorMsg = strings.htmlFieldNotFound || 'HTML field not found.';
                        showNotification('Error: ' + errorMsg, 'error');
                    }

                    $tempInput.remove();
                };
                reader.readAsText(file);
            });

            $tempInput.click();
        }
    });

    // Also handle file input change (if it exists in HTML)
    $(document).on('change', '#ffc_import_html_file, input[type="file"][name*="import"]', function(e) {
        var file = e.target.files[0];

        if (!file) return;

        var showNotification = window.FFC.Admin.notify || function() {};
        var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};

        var reader = new FileReader();
        reader.onload = function(evt) {
            var $htmlField = $('#ffc_pdf_layout');

            if ($htmlField.length) {
                setLayoutContent($htmlField, evt.target.result);
                var successMsg = strings.htmlImportedSuccess || 'HTML imported successfully!';
                showNotification(successMsg, 'success');
            } else {
                var errorMsg = strings.htmlTextareaNotFound || 'HTML textarea not found';
                showNotification('Error: ' + errorMsg, 'error');
            }
        };
        reader.onerror = function() {
            var errorMsg = strings.errorReadingFile || 'Error reading file';
            showNotification(errorMsg, 'error');
        };
        reader.readAsText(file);

        // Reset input
        $(this).val('');
    });

    // ==========================================================================
    // CERTIFICATE PREVIEW
    // ==========================================================================

    // Preview button click handler. The server fills the placeholders with
    // CertificatePreviewSamples; the page sends only what it alone knows —
    // the unsaved layout, background, colour and the builder's field labels.
    // A form that references a template (#2581) previews that template from
    // its panel's button, with the values typed into its fields so far.
    $(document).on('click', '#ffc_btn_preview, .ffc-btn-preview-template', function(e) {
        e.preventDefault();

        var $panel = $(this).closest('.ffc-layout-template-panel');
        var templateId = $panel.length ? String($panel.data('template-id') || '') : '';
        var templateValues = {};
        $panel.find('[name^="ffc_template_values["]').each(function() {
            var match = /\]\[([a-z0-9_]+)\]$/.exec(this.name);
            if (match) {
                templateValues[match[1]] = $(this).val();
            }
        });

        // Flush the CodeMirror buffer into the textarea before reading so
        // the preview reflects the latest edits (otherwise the textarea
        // still carries the page-load value).
        var $layout = $('#ffc_pdf_layout');
        window.FFC.CodeEditor.flush($layout);
        var htmlContent = $layout.val();
        var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};

        if (!templateId && (!htmlContent || !htmlContent.trim())) {
            var emptyMsg = strings.previewEmpty || 'The HTML editor is empty. Add a template first.';
            (window.FFC.Admin.notify || function() {})(emptyMsg, 'warning');
            return;
        }

        // The form editor names its field `#ffc_bg_image_input`; the template
        // screen names it `#ffc_template_bg_image`. Read whichever is on the page.
        var ajaxData = (typeof ffcAjax !== 'undefined') ? ffcAjax : {};
        var showNotification = window.FFC.Admin.notify || function() {};
        var bgImage = $('#ffc_bg_image_input, #ffc_template_bg_image').first().val() || '';
        // The form editor's colour field; a template screen has none, so it stays white.
        var bgColor = $('#ffc_bg_color_input').val() || '#ffffff';

        // Build modal. Localized strings (previewTitle/closeText/sampleDataNote)
        // come from wp_localize_script — admin-controlled, but CodeQL's taint
        // tracker flags string-concatenated insertion as "DOM text reinterpreted
        // as HTML". Use jQuery's text() / attr() so the strings can never be
        // reparsed as markup regardless of how they were filtered upstream.
        var previewTitle = strings.previewTitle || 'Certificate Preview';
        var closeText = strings.close || 'Close';
        var sampleDataNote = strings.previewSampleNote || 'Placeholders replaced with sample data. QR code shown as placeholder.';

        var $modal = $(
            '<div id="ffc-preview-modal">' +
                '<div class="ffc-preview-backdrop"></div>' +
                '<div class="ffc-preview-container">' +
                    '<div class="ffc-preview-header">' +
                        '<h2></h2>' +
                        // `.attr()` below sets the translated name; the markup
                        // carries the fallback so the button is never nameless.
                        '<button type="button" class="ffc-btn ffc-btn-neutral ffc-btn-icon ffc-icon-cross ffc-preview-close" aria-label="Close" title="Close"></button>' +
                    '</div>' +
                    '<div class="ffc-preview-note"></div>' +
                    '<div class="ffc-preview-body">' +
                        // The page arrives as a PNG captured from the server's render,
                        // so the preview is an image: no frame, and no markup runs.
                        '<img class="ffc-preview-page" alt="">' +
                    '</div>' +
                '</div>' +
            '</div>'
        );
        $modal.find('.ffc-preview-header h2').text(previewTitle);
        $modal.find('.ffc-preview-close').attr({ 'aria-label': closeText, title: closeText });
        $modal.find('.ffc-preview-note').text(sampleDataNote);
        var $page = $modal.find('.ffc-preview-page').attr('alt', previewTitle);

        $('body').append($modal);
        // A close before the first frame must not be undone by the fade-in.
        var closed = false;
        requestAnimationFrame(function() {
            if (!closed) {
                $modal.addClass('ffc-preview-visible');
            }
        });

        function closePreview() {
            closed = true;
            $modal.removeClass('ffc-preview-visible');
            setTimeout(function() { $modal.remove(); }, 200);
        }

        function failPreview() {
            closePreview();
            showNotification((strings.previewError || 'The preview could not be rendered.'), 'error', 3000);
        }

        $modal.find('.ffc-preview-close').on('click', closePreview);
        $modal.find('.ffc-preview-backdrop').on('click', closePreview);

        // The server renders the page through the PDF renderer, so the QR code,
        // the validation link, the background and the colour are the ones the
        // certificate prints. The browser then draws that page to a PNG with the
        // PDF's own canvas step, and stops there: no jsPDF, no download.
        // The form's own fields: a field's label stands in for its value, as the
        // preview has always shown custom variables (#1958 follow-up).
        var fields = [];
        $('#ffc-fields-container .ffc-field-row').each(function() {
            var name = $(this).find('input[name*="[name]"]').val();
            if (name) {
                fields.push({
                    name: name,
                    label: $(this).find('input[name*="[label]"]').val() || name
                });
            }
        });

        var ajaxUrl = ajaxData.ajax_url || (typeof ajaxurl !== 'undefined' ? ajaxurl : '');
        $.post(ajaxUrl, {
            action: 'ffc_preview_form_layout',
            nonce: ajaxData.nonce || '',
            html: htmlContent,
            title: $('#title').val() || '',
            bg_image: bgImage,
            bg_color: bgColor,
            fields: fields,
            template_id: templateId,
            template_values: templateValues,
            signer_id: $('#ffc_signer_id').val() || '',
            signer_id_2: $('#ffc_signer_id_2').val() || '',
            signer_id_3: $('#ffc_signer_id_3').val() || '',
            // The event date as typed on the Time tab, saved or not (#2626).
            post_id: $('input[name="post_ID"]').val() || '',
            event_date_start: $('#ffc_event_date_start').val() || '',
            event_date_end: $('#ffc_event_date_end').val() || ''
        })
            .done(function(response) {
                if (!response || !response.success || !response.data || !(window.FFC && window.FFC.LayoutPreview)) {
                    failPreview();
                    return;
                }
                window.FFC.LayoutPreview.capture(response.data.html, response.data.width, response.data.height)
                    .then(function(src) { $page.attr('src', src); }, failPreview);
            })
            .fail(failPreview);

        // ESC key to close
        $(document).on('keydown.ffcPreview', function(e) {
            if (e.key === 'Escape') {
                closePreview();
                $(document).off('keydown.ffcPreview');
            }
        });
    });

    // ==========================================================================
    // LAYOUT SOURCE (#2581)
    // ==========================================================================

    // Own layout shows the HTML editor; Template shows the picker and the
    // chosen template's panel. Hidden inputs still post, and the save reads
    // only the chosen source.
    function syncLayoutSource() {
        var source = $('input[name="ffc_layout_source"]:checked').val();
        if (typeof source === 'undefined') {
            return;
        }
        var template = source === 'template';
        $('.ffc-layout-own').prop('hidden', template);
        $('.ffc-layout-template').prop('hidden', !template);
        var chosen = String($('#ffc_layout_template_id').val() || '');
        $('.ffc-layout-template-panel').each(function() {
            $(this).prop('hidden', String($(this).data('template-id')) !== chosen);
        });
        if (template) {
            return;
        }
        // The code editor cannot measure itself while hidden.
        if (window.FFC && window.FFC.CodeEditor && typeof window.FFC.CodeEditor.refresh === 'function') {
            window.FFC.CodeEditor.refresh($('#ffc_pdf_layout'));
        }
    }

    $(document).on('change', 'input[name="ffc_layout_source"], #ffc_layout_template_id', syncLayoutSource);
    $(syncLayoutSource);

    // ==========================================================================
    // MEDIA LIBRARY - Background Image
    // ==========================================================================

    var mediaUploader;

    $(document).on('click', '#ffc_btn_media_lib', function(e) {
        e.preventDefault();
        var showNotification = window.FFC.Admin.notify || function() {};
        var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};

        // Check if wp.media is available
        if (typeof wp === 'undefined' || typeof wp.media === 'undefined') {
            var errorMsg = strings.wpMediaNotAvailable || 'WordPress Media Library is not available. Please reload the page.';
            showNotification(errorMsg, 'error');
            return;
        }

        // If the uploader object has already been created, reopen the dialog
        if (mediaUploader) {
            mediaUploader.open();
            return;
        }

        // Create the media uploader
        var titleText = strings.chooseBackgroundImage || 'Choose Background Image';
        var buttonText = strings.useThisImage || 'Use this image';

        mediaUploader = wp.media({
            title: titleText,
            button: {
                text: buttonText
            },
            multiple: false
        });

        // When an image is selected, run a callback
        mediaUploader.on('select', function() {
            var attachment = mediaUploader.state().get('selection').first().toJSON();

            // Both screens that mount this button name the field after
            // `bg_image` — `ffc_config[bg_image]` in the form-editor layout
            // box, `ffc_template_bg_image` on the certificate-template
            // screen — so one attribute selector reaches both. A preferred
            // `#ffc_bg_image_url` lookup used to sit in front of it; no
            // screen has ever emitted that id (#1220).
            var $urlField = $('input[name*="bg_image"], input[name*="background"]').first();

            if ($urlField.length) {
                $urlField.val(attachment.url);
            }

            // Try to find preview element
            var $preview = $('#ffc_bg_image_preview');
            if ($preview.length) {
                // `alt=""`: the preview is decorative — the URL it shows sits
                // in the text field immediately above it.
                $preview.html('').append(
                    $('<img>').attr({ src: attachment.url, alt: '', 'class': 'ffc-bg-image-preview-img' })
                );
            }

            var successMsg = strings.backgroundImageSelected || 'Background image selected!';
            showNotification(successMsg, 'success');
        });

        mediaUploader.open();
    });

    // ==========================================================================
    // MEDIA LIBRARY - Inline Image Insert (#865 Phase 4)
    // ==========================================================================
    //
    // Separate cached frame from the background picker above: this one's
    // `select` handler inserts an <img> into the layout editor rather than
    // writing the bg_image URL field, so the two must not share state.

    var imageInserter;

    $(document).on('click', '#ffc_btn_insert_image', function(e) {
        e.preventDefault();
        var showNotification = window.FFC.Admin.notify || function() {};
        var strings = (typeof ffcAjax !== 'undefined' && ffcAjax.strings) ? ffcAjax.strings : {};

        if (typeof wp === 'undefined' || typeof wp.media === 'undefined') {
            showNotification(strings.wpMediaNotAvailable || 'WordPress Media Library is not available. Please reload the page.', 'error');
            return;
        }

        if (imageInserter) {
            imageInserter.open();
            return;
        }

        imageInserter = wp.media({
            title: strings.insertImageTitle || 'Insert Image',
            button: { text: strings.insertImageButton || 'Insert into layout' },
            library: { type: 'image' },
            multiple: false
        });

        imageInserter.on('select', function() {
            var attachment = imageInserter.state().get('selection').first().toJSON();
            var url = attachment.url || '';
            if (!url) {
                return;
            }

            // Resolve the active certificate-HTML editor: the form editor uses
            // #ffc_pdf_layout, the cert-template edit screen uses
            // #ffc_template_html. Whichever is present on this screen wins.
            var $textarea = $('#ffc_pdf_layout, #ffc_template_html').first();
            if (!$textarea.length) {
                showNotification(strings.htmlTextareaNotFound || 'Error: HTML textarea not found', 'error');
                return;
            }

            // Media Library URLs are Media-Library-hosted (update-safe), so the
            // <img> the picker inserts never trips the save-time html/ linter.
            var alt = (attachment.alt || '').replace(/"/g, '&quot;');
            var tag = '<img src="' + url + '"' + (alt ? ' alt="' + alt + '"' : '') + ' />';
            insertAtCursor($textarea, tag);

            showNotification(strings.imageInserted || 'Image inserted into the layout.', 'success');
        });

        imageInserter.open();
    });

    // ==========================================================================
    // PUBLIC API - Export functions
    // ==========================================================================

    // Initialize FFC.Admin namespace if not exists
    window.FFC = window.FFC || {};
    window.FFC.Admin = window.FFC.Admin || {};
    window.FFC.Admin.PDF = {
        loadTemplate: loadTemplateFile
    };

    // Register module
    if (FFC.registerModule) {
        FFC.registerModule('Admin.PDF', FFC.version);
    }

})(jQuery, window.FFC);
