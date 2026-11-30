/**
 * FFC User Capabilities
 *
 * Interactions for the grouped per-user permission manager on the WordPress
 * user-edit / profile screen:
 *   - role preset chips: hover to illuminate the capabilities a role grants,
 *     click to assign/remove the role (applied immediately via AJAX), and the
 *     capability grid recomputes live (role-granted caps lock as "Role");
 *   - grant/revoke-all presets, live search across label + slug, collapsible
 *     group cards, copy-slug, and a live per-group "granted" counter;
 *   - the prompt under the WordPress Role select asking whether a role
 *     change keeps the account's FFC roles.
 *
 * Pure DOM (no jQuery). Markup is rendered server-side by AdminUserCapabilities
 * and carries the data-* hooks this script reads; role data + AJAX wiring come
 * from the localized `ffcUserPerms` object.
 *
 * @since 6.9.0
 * @package FreeFormCertificate\Admin
 */

(function () {
	'use strict';

	var CFG = window.ffcUserPerms || {};
	var roleCaps = CFG.roleCaps || {};
	var i18n = CFG.i18n || {};

	// Live state, seeded per init() from the server-rendered markup.
	var assigned = new Set();
	var userGranted = new Set();

	function originLabel(kind) {
		if (kind === 'user') { return i18n.user || 'User'; }
		if (kind === 'role') { return i18n.role || 'Role'; }
		return i18n.none || '—';
	}

	function setOrigin(el, kind) {
		if (!el) { return; }
		el.className = 'ffc-cap-origin ffc-cap-origin--' + kind;
		el.textContent = originLabel(kind);
	}

	function countGroup(group) {
		var checked = group.querySelectorAll('.ffc-cap-checkbox:checked').length;
		var counter = group.querySelector('.ffc-cap-count');
		if (counter) {
			counter.textContent = String(checked);
		}
	}

	function refreshAllCounts(panel) {
		panel.querySelectorAll('.ffc-cap-group').forEach(countGroup);
	}

	function roleCapSet() {
		var s = new Set();
		assigned.forEach(function (role) {
			(roleCaps[role] || []).forEach(function (cap) { s.add(cap); });
		});
		return s;
	}

	// Fill `%s`, `%d` and `%1$s` / `%2$d` placeholders in order.
	function fill(text, values) {
		var i = 0;
		return String(text || '').replace(/%(\d+)\$[sd]|%[sd]/g, function (whole, position) {
			var index = position ? parseInt(position, 10) - 1 : i++;
			return values[index] !== undefined ? String(values[index]) : whole;
		});
	}

	// The roles held now that grant a capability, by name (#2340).
	function grantingRoles(slug) {
		var names = [];
		var labels = CFG.roleLabels || {};
		assigned.forEach(function (role) {
			if ((roleCaps[role] || []).indexOf(slug) !== -1) {
				names.push(labels[role] || role);
			}
		});
		return names;
	}

	// Reflect current role + per-user state onto one capability row.
	function refreshRow(row, roleSet) {
		var slug = row.getAttribute('data-ffc-cap-slug');
		var cb = row.querySelector('.ffc-cap-checkbox');
		var tg = row.querySelector('.ffc-control-toggle');
		var origin = row.querySelector('[data-ffc-origin]');
		if (!cb) { return; }
		var why = row.querySelector('[data-ffc-why]');
		if (roleSet.has(slug)) {
			cb.checked = true;
			cb.disabled = true; // disabled = not submitted = no redundant per-user grant
			if (tg) { tg.classList.add('ffc-cap-toggle--byrole'); }
			setOrigin(origin, 'role');
			if (why) {
				why.textContent = fill(i18n.grantedBy, [grantingRoles(slug).join(', ')]);
				why.hidden = false;
			}
		} else {
			cb.disabled = false;
			cb.checked = userGranted.has(slug);
			if (tg) { tg.classList.remove('ffc-cap-toggle--byrole'); }
			setOrigin(origin, cb.checked ? 'user' : 'none');
			if (why) {
				why.textContent = '';
				why.hidden = true;
			}
		}
	}

	function recompute(panel) {
		var roleSet = roleCapSet();
		panel.querySelectorAll('.ffc-cap-row').forEach(function (row) {
			refreshRow(row, roleSet);
		});
		refreshAllCounts(panel);
	}

	function illuminate(panel, caps, label) {
		var set = new Set(caps);
		panel.querySelectorAll('.ffc-cap-row').forEach(function (row) {
			var on = set.has(row.getAttribute('data-ffc-cap-slug'));
			row.classList.toggle('is-lit', on);
			var tag = row.querySelector('[data-ffc-role-tag]');
			if (tag) { tag.textContent = (on && label) ? label : ''; }
		});
	}

	// Map a failed AJAX payload to a human message. A bare `-1` (a number, or
	// the string "-1") is WordPress' `check_ajax_referer` die — i.e. an
	// expired/invalid nonce; a structured `{data:{message}}` carries the
	// server's own reason code (see AdminUserCapabilities::ajax_toggle_user_role).
	function roleErrorMessage(res) {
		if (res === -1 || res === '-1' || !res || 'object' !== typeof res) {
			return i18n.errNonce || i18n.error || 'Error';
		}
		var code = (res.data && res.data.message) ? res.data.message : '';
		switch (code) {
			case 'cannot_edit_admin':   return i18n.errAdmin || i18n.error || 'Error';
			case 'role_not_assignable': return i18n.errRole || i18n.error || 'Error';
			case 'forbidden':           return i18n.errForbidden || i18n.error || 'Error';
			case 'user_not_found':      return i18n.errUser || i18n.error || 'Error';
			default:                    return i18n.error || 'Error';
		}
	}

	function toggleRole(panel, chip) {
		var role = chip.getAttribute('data-ffc-role');
		var willAssign = !assigned.has(role);
		chip.disabled = true;
		var body = new URLSearchParams();
		body.append('action', 'ffc_toggle_user_role');
		body.append('nonce', CFG.nonce || '');
		body.append('user_id', String(CFG.userId || 0));
		body.append('role', role);
		body.append('assign', willAssign ? '1' : '0');
		fetch(CFG.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		})
			.then(function (r) { return r.json(); })
			.then(function (res) {
				chip.disabled = false;
				if (!res || !res.success) { window.FFC.adminNotice('danger', roleErrorMessage(res)); return; }
				if (willAssign) { assigned.add(role); } else { assigned.delete(role); }
				chip.classList.toggle('is-on', willAssign);
				chip.setAttribute('aria-pressed', willAssign ? 'true' : 'false');
				recompute(panel);
			})
			.catch(function () { chip.disabled = false; window.FFC.adminNotice('danger', i18n.errNetwork || i18n.error || 'Error'); });
	}

	function applyPreset(panel, grant) {
		panel.querySelectorAll('.ffc-cap-checkbox').forEach(function (cb) {
			if (cb.disabled) { return; } // role-locked rows are not touched by presets
			cb.checked = grant;
			var row = cb.closest('.ffc-cap-row');
			if (row) {
				var slug = row.getAttribute('data-ffc-cap-slug');
				if (grant) { userGranted.add(slug); } else { userGranted.delete(slug); }
				setOrigin(row.querySelector('[data-ffc-origin]'), grant ? 'user' : 'none');
			}
		});
		refreshAllCounts(panel);
	}

	// Grant all names the capabilities it would add that reach personal data,
	// destroy records or open the activity log, and asks first (#2340). It
	// changes the switches only; the profile still saves with Update Profile.
	// Null when there is nothing to ask, else a promise of the answer.
	function confirmGrantAll(panel) {
		var added = [];
		var powerful = [];
		panel.querySelectorAll('.ffc-cap-checkbox').forEach(function (cb) {
			if (cb.disabled || cb.checked) { return; }
			var row = cb.closest('.ffc-cap-row');
			if (!row || row.hidden) { return; }
			added.push(row);
			if (row.getAttribute('data-ffc-confirm') === '1') {
				var name = row.querySelector('.ffc-cap-row-name');
				powerful.push(name && name.firstChild ? String(name.firstChild.textContent).trim() : row.getAttribute('data-ffc-cap-slug'));
			}
		});
		if (powerful.length === 0 || !window.FFC || typeof window.FFC.overrideConfirm !== 'function') {
			return null; // nothing to ask: Grant all applies at once
		}
		return window.FFC.overrideConfirm({
			strings: {
				seconds: 0,
				title: fill(i18n.grantAllTitle, [added.length, CFG.userName || '']),
				intro: i18n.grantAllIntro || '',
				agree: fill(i18n.grantAllAgree, [added.length]),
				cancel: i18n.cancel || 'Cancel'
			},
			reasons: powerful,
			agreeCategory: 'caution',
			agreeIcon: 'checkmark'
		}).then(function (agreed) { return !!agreed; }, function () { return false; });
	}

	function setCollapsed(group, collapsed) {
		group.classList.toggle('is-collapsed', collapsed);
		var header = group.querySelector('.ffc-cap-group-h');
		if (header) {
			header.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
		}
	}

	function runSearch(panel, raw) {
		var q = raw.trim().toLowerCase();
		panel.querySelectorAll('.ffc-cap-group').forEach(function (group) {
			var anyVisible = false;
			group.querySelectorAll('.ffc-cap-row').forEach(function (row) {
				var name = row.getAttribute('data-ffc-cap-name') || '';
				var slug = row.getAttribute('data-ffc-cap-slug') || '';
				var hit = !q || name.indexOf(q) !== -1 || slug.indexOf(q) !== -1;
				row.hidden = !hit;
				if (hit) {
					anyVisible = true;
				}
			});
			group.hidden = !anyVisible;
			// A non-empty query auto-expands the groups that still have hits so
			// matches inside collapsed admin cards are not missed.
			if (q && anyVisible) {
				setCollapsed(group, false);
			}
		});
	}

	function copySlug(btn) {
		var slug = btn.getAttribute('data-ffc-copy') || '';
		if (slug && navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(slug);
		}
		// An icon-only family button: the copy icon turns into a check mark
		// for a moment, and the label it is read by stays the same.
		btn.classList.remove('ffc-icon-copy');
		btn.classList.add('ffc-icon-checkmark');
		setTimeout(function () {
			btn.classList.remove('ffc-icon-checkmark');
			btn.classList.add('ffc-icon-copy');
		}, 900);
	}

	// The demotion prompt (#2340): moved under the WordPress Role select and
	// shown only while that select differs from the role the page loaded
	// with. Hiding it puts the choice back on "Keep", so a role changed and
	// then changed back never removes anything.
	function initDemotionPrompt() {
		var prompt = document.querySelector('.ffc-demote-prompt');
		var select = document.getElementById('role');
		if (!prompt || !select || prompt.getAttribute('data-ffc-bound') === '1') { return; }
		prompt.setAttribute('data-ffc-bound', '1');
		select.parentNode.insertBefore(prompt, select.nextSibling);
		var initial = select.value;
		function sync() {
			var changed = select.value !== initial;
			prompt.hidden = !changed;
			if (!changed) {
				var keep = prompt.querySelector('input[type="radio"][value="keep"]');
				if (keep) { keep.checked = true; }
			}
		}
		select.addEventListener('change', sync);
		sync();
	}

	function init() {
		initDemotionPrompt();
		var panel = document.querySelector('.ffc-cap-panel');
		if (!panel) {
			return;
		}

		// Re-read the localized config at init time (not just module load) so
		// the markup + config can be injected together — e.g. by unit tests.
		CFG = window.ffcUserPerms || {};
		roleCaps = CFG.roleCaps || {};
		i18n = CFG.i18n || {};

		// Seed live state from the freshly-rendered markup.
		assigned = new Set(Array.isArray(CFG.assigned) ? CFG.assigned : []);
		userGranted = new Set();
		panel.querySelectorAll('.ffc-cap-row').forEach(function (row) {
			if (row.getAttribute('data-ffc-user-granted') === '1') {
				userGranted.add(row.getAttribute('data-ffc-cap-slug'));
			}
		});

		// Role preset chips (only when localized role data is present).
		panel.querySelectorAll('.ffc-cap-role[data-ffc-role]').forEach(function (chip) {
			var role = chip.getAttribute('data-ffc-role');
			chip.addEventListener('mouseenter', function () {
				var nm = chip.querySelector('.ffc-cap-role-nm');
				illuminate(panel, roleCaps[role] || [], nm ? nm.textContent : '');
			});
			chip.addEventListener('mouseleave', function () { illuminate(panel, [], ''); });
			chip.addEventListener('focus', function () {
				var nm = chip.querySelector('.ffc-cap-role-nm');
				illuminate(panel, roleCaps[role] || [], nm ? nm.textContent : '');
			});
			chip.addEventListener('blur', function () { illuminate(panel, [], ''); });
			chip.addEventListener('click', function () {
				if (CFG.ajaxUrl) { toggleRole(panel, chip); }
			});
		});

		panel.querySelectorAll('[data-ffc-preset]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var grant = btn.getAttribute('data-ffc-preset') === 'all';
				if (!grant) {
					applyPreset(panel, false);
					return;
				}
				var asking = confirmGrantAll(panel);
				if (!asking) {
					applyPreset(panel, true);
					return;
				}
				asking.then(function (agreed) {
					if (agreed) { applyPreset(panel, true); }
				});
			});
		});

		var search = panel.querySelector('.ffc-cap-search');
		if (search) {
			search.addEventListener('input', function () {
				runSearch(panel, search.value);
			});
		}

		panel.querySelectorAll('.ffc-cap-group-h').forEach(function (header) {
			header.addEventListener('click', function () {
				var group = header.closest('.ffc-cap-group');
				if (group) {
					setCollapsed(group, !group.classList.contains('is-collapsed'));
				}
			});
		});

		panel.querySelectorAll('.ffc-cap-copy').forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				copySlug(btn);
			});
		});

		panel.querySelectorAll('.ffc-cap-checkbox').forEach(function (cb) {
			cb.addEventListener('change', function () {
				if (cb.disabled) { return; }
				var row = cb.closest('.ffc-cap-row');
				if (row) {
					var slug = row.getAttribute('data-ffc-cap-slug');
					if (cb.checked) { userGranted.add(slug); } else { userGranted.delete(slug); }
					setOrigin(row.querySelector('[data-ffc-origin]'), cb.checked ? 'user' : 'none');
				}
				var group = cb.closest('.ffc-cap-group');
				if (group) { countGroup(group); }
			});
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	// Exposed so unit tests can re-init after injecting fresh markup.
	window.FFC = window.FFC || {};
	window.FFC.UserPermissions = { init: init };
})();
