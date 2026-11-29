/**
 * CSV-import handlers for the recruitment admin page's "Import candidates"
 * tab, extracted from an inline <script> in class-ffc-recruitment-admin-page.php
 * (Item 10 of the frontend audit).
 *
 * Two handlers, run by delegated listeners on the markup's
 * `data-ffc-rec-*` attributes (#2996) and exposed as
 * `FFC.RecruitmentCandidatesImport`:
 *   - noticeChanged(select) — enable/disable the "definitive" target radio
 *     based on the picked notice's status.
 *   - importFromCandidates(form) — POST the CSV to the same REST endpoints
 *     the Notice Edit page uses (no new backend).
 *
 * Config (REST root, nonce, i18n strings) arrives via
 * `window.ffcRecruitmentCandidatesImport` (wp_localize_script) so the PHP
 * carries no inline interpolation.
 */
(function () {
	'use strict';

	var cfg = window.ffcRecruitmentCandidatesImport || {};
	var strings = cfg.strings || {};

	function noticeChanged(sel) {
		var opt = sel.options[sel.selectedIndex];
		var st = opt ? opt.getAttribute('data-status') : '';
		var defRadio = document.querySelector('#ffc-recruitment-candidates-import input[name="list_target"][value="definitive"]');
		var prelimRadio = document.querySelector('#ffc-recruitment-candidates-import input[name="list_target"][value="preliminary"]');
		var help = document.getElementById('ffc-cand-import-target-help');
		if (st === 'preliminary') {
			defRadio.disabled = false;
			help.textContent = strings.bothLists || '';
		} else if (st === 'draft') {
			defRadio.disabled = true;
			defRadio.checked = false;
			prelimRadio.checked = true;
			help.textContent = strings.draftOnly || '';
		} else {
			defRadio.disabled = true;
			defRadio.checked = false;
			prelimRadio.checked = true;
			help.textContent = strings.pickNotice || '';
		}
	}

	function importFromCandidates(form) {
		// Resolve controls via form.elements.namedItem rather than the legacy
		// form.<name> shorthand: it's the canonical API (works everywhere) and
		// can't be shadowed by a control happening to share a name with an
		// HTMLFormElement property.
		var els = form.elements;
		var nid = parseInt(els.namedItem('notice_id').value, 10);
		if (!(nid > 0)) {
			window.FFC.status(document.getElementById('ffc-cand-csv-status'), 'error', strings.selectTarget || '');
			return false;
		}
		var target = els.namedItem('list_target').value;
		var file = els.namedItem('csv_file').files[0];
		var url = target === 'definitive'
			? cfg.noticesRoot + nid + '/promote-preview'
			: cfg.noticesRoot + nid + '/import';
		// Lines that differ from a stored candidate are confirmed once, then
		// the file is sent again with the acknowledgement (#2245).
		function send(acknowledge, confirm) {
			var fd = new FormData();
			fd.append('csv_file', file);
			if (target === 'definitive') { fd.append('mode', 'definitive_import'); }
			if (acknowledge) { fd.append('acknowledge_identity', '1'); }
			if (confirm) { fd.append('confirm_reimport', '1'); }
			return fetch(url, {
				method: 'POST',
				headers: { 'X-WP-Nonce': cfg.nonce },
				body: fd,
				credentials: 'same-origin'
			}).then(function (r) {
				return r.json().then(function (d) { return { status: r.status, body: d }; });
			});
		}
		var btn = document.getElementById('ffc-cand-csv-submit');
		var status = document.getElementById('ffc-cand-csv-status');
		var progress = document.getElementById('ffc-cand-csv-progress');
		var progressText = document.getElementById('ffc-cand-csv-progress-text');
		btn.disabled = true;
		progress.style.display = 'inline-flex';
		window.FFC.status(status, '', '');
		var startedAt = Date.now();
		function tick() {
			var sec = Math.floor((Date.now() - startedAt) / 1000);
			progressText.textContent = (strings.processing || '') + ' ' + sec + 's ' + (strings.elapsed || '');
		}
		tick();
		var timer = setInterval(tick, 1000);
		function cleanup() {
			clearInterval(timer);
			progress.style.display = 'none';
			btn.disabled = false;
		}
		window.FFC.RecruitmentImportBatched.sendWithIdentityAck(send, document.getElementById('ffc-cand-csv-errors'))
			.then(function (o) {
				cleanup();
				if (o === null) {
					window.FFC.status(status, 'warning', (window.ffcRecruitmentImportIdentity || {}).cancelled || '');
					return;
				}
				if (o.status >= 200 && o.status < 300) {
					window.FFC.status(status, 'success', 'OK (' + ((o.body && o.body.message) ? o.body.message : JSON.stringify(o.body)) + ')');
					location.reload();
				} else {
					window.FFC.status(status, 'error', 'Error: ' + ((o.body && o.body.message) ? o.body.message : JSON.stringify(o.body)));
				}
			})
			.catch(function (e) {
				cleanup();
				window.FFC.status(status, 'error', 'Network error: ' + e.message);
			});
		return false;
	}

	// Delegated instead of inline handlers (#2996).
	document.addEventListener('change', function (e) {
		if (e.target && e.target.getAttribute && e.target.getAttribute('data-ffc-rec-change') === 'import-notice') {
			noticeChanged(e.target);
		}
	});
	document.addEventListener('submit', function (e) {
		if (e.target && e.target.getAttribute && e.target.getAttribute('data-ffc-rec-submit') === 'import-from-candidates') {
			e.preventDefault();
			importFromCandidates(e.target);
		}
	});

	window.FFC = window.FFC || {};
	window.FFC.RecruitmentCandidatesImport = {
		noticeChanged: noticeChanged,
		importFromCandidates: importFromCandidates
	};
}());
