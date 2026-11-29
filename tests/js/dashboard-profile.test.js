// Render tests for the Profile panel (assets/js/ffc-user-dashboard-profile.js).
//
// The panel renders the user's profile read view + the action buttons
// (edit, change password) + the audience-join section placeholder. The
// password change form / LGPD export buttons are exercised by their own
// handlers — tested separately if/when needed. This file focuses on the
// `render(profile)` path that builds the DOM from the profile state.
//
// Sprint B of #168.
import { describe, it, expect, beforeAll, beforeEach } from 'vitest';
import { installDashboardFixtures, loadDashboardCore, loadPanel } from './dashboard-fixtures.js';

beforeAll(() => {
	installDashboardFixtures();
	Object.assign(window.ffcDashboard.strings, {
		name: 'Name',
		linkedEmails: 'Emails',
		cpfRf: 'CPF/RF',
		phone: 'Phone:',
		department: 'Department:',
		organization: 'Organization:',
		notesLabel: 'Notes:',
		audienceGroups: 'Groups',
		memberSince: 'Member since:',
		editProfile: 'Edit Profile',
		changePassword: 'Change Password',
		leaveAllGroups: 'Leave all groups',
		logout: 'Log out',
		preferences: 'Preferences',
		notifications: 'Notifications',
		lgpd: 'Privacy',
	});

	// Inject the panel's tab container.
	const dash = document.getElementById('ffc-dashboard');
	if (dash && ! document.getElementById('ffc-tabpanel-profile')) {
		const el = document.createElement('div');
		el.id = 'ffc-tabpanel-profile';
		el.className = 'ffc-tab-content';
		dash.appendChild(el);
	}
	loadDashboardCore();
	loadPanel('profile');
});

beforeEach(() => {
	document.getElementById('ffc-tabpanel-profile').innerHTML = '';
});

const panel = () => window.FFC.Dashboard.panels.profile;

function makeProfile(over = {}) {
	return Object.assign({
		display_name: 'Maria Silva',
		names: ['Maria Silva'],
		email: 'maria@example.com',
		emails: ['maria@example.com'],
		cpf_masked: '123.***.***-**',
		cpfs_masked: ['123.***.***-**'],
		phone: '(11) 99999-0000',
		department: 'Engenharia',
		organization: 'ACME',
		notes: '',
		audience_groups: [],
		member_since: '01/01/2025',
		preferences: {},
	}, over);
}

describe('FFC.Dashboard.panels.profile.render', () => {
	it('renders the profile container', () => {
		panel().render(makeProfile());
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-profile-info')).not.toBeNull();
	});

	it('no longer renders Log Out: the shortcode prints it in the tab bar (#1840)', () => {
		panel().render(makeProfile());
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-logout-link')).toBeNull();
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-profile-logout')).toBeNull();
		expect(document.querySelector('#ffc-tabpanel-profile').textContent).not.toContain('Log Out');
	});

	it('links the password form to WordPress\'s own reset (#2246)', () => {
		window.ffcDashboard.lostPasswordUrl = 'https://example.test/wp-login.php?action=lostpassword';
		window.ffcDashboard.strings.forgotPassword = 'Forgot your password?';
		panel().render(makeProfile());
		const link = document.querySelector('#ffc-tabpanel-profile .ffc-password-form .ffc-password-forgot');
		expect(link).not.toBeNull();
		expect(link.getAttribute('href')).toBe('https://example.test/wp-login.php?action=lostpassword');
		expect(link.textContent).toBe('Forgot your password?');

		delete window.ffcDashboard.lostPasswordUrl;
		panel().render(makeProfile());
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-password-forgot')).toBeNull();
	});

	it('renders core fields with their localised labels', () => {
		panel().render(makeProfile({
			phone: '11 99999-0000',
			department: 'TI',
			organization: 'ACME',
		}));
		const text = document.querySelector('#ffc-tabpanel-profile').textContent;
		expect(text).toContain('Phone:');
		expect(text).toContain('11 99999-0000');
		expect(text).toContain('Department:');
		expect(text).toContain('TI');
		expect(text).toContain('Organization:');
		expect(text).toContain('ACME');
	});

	it('renders the birth date in its display form, or a dash when none is stored (#1538)', () => {
		panel().render(makeProfile({ birth_date: '1990-05-20', birth_date_display: '20/05/1990' }));
		expect(document.getElementById('ffc-tabpanel-profile').textContent).toContain('20/05/1990');

		panel().render(makeProfile({ birth_date: '', birth_date_display: '' }));
		const labels = Array.from(document.querySelectorAll('#ffc-tabpanel-profile .ffc-profile-field'));
		const field = labels.find((el) => el.textContent.includes('Birth date:'));
		expect(field).toBeDefined();
		expect(field.querySelector('.ffc-field-value').textContent).toBe('-');
	});

	it('renders the Notes block only when notes is non-empty', () => {
		panel().render(makeProfile({ notes: '' }));
		expect(document.querySelector('#ffc-tabpanel-profile').textContent).not.toContain('Notes:');

		panel().render(makeProfile({ notes: 'Important note' }));
		expect(document.querySelector('#ffc-tabpanel-profile').textContent).toContain('Notes:');
		expect(document.querySelector('#ffc-tabpanel-profile').textContent).toContain('Important note');
	});

	it('renders audience-group chips when audience_groups has items', () => {
		panel().render(makeProfile({
			audience_groups: [
				{ name: 'Alpha', color: '#aa0000' },
				{ name: 'Beta',  color: '#00aa00' },
			],
		}));
		const container = document.querySelector('#ffc-tabpanel-profile');
		expect(container.textContent).toContain('Alpha');
		expect(container.textContent).toContain('Beta');
		// "Leave all groups" button only when there are groups.
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-leave-all-groups-btn')).not.toBeNull();
	});

	it('omits the "Leave all groups" button when audience_groups is empty', () => {
		panel().render(makeProfile({ audience_groups: [] }));
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-leave-all-groups-btn')).toBeNull();
	});

	it('renders the Edit Profile and Change Password buttons', () => {
		panel().render(makeProfile());
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-profile-edit-btn')).not.toBeNull();
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-password-toggle-btn')).not.toBeNull();
	});

	it('renders the privacy request buttons for the account owner', () => {
		panel().render(makeProfile());
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-lgpd-export-btn')).not.toBeNull();
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-lgpd-delete-btn')).not.toBeNull();
	});

	it('omits the privacy request buttons while viewing as another account (#2690)', () => {
		window.ffcDashboard.viewAsUserId = 5;
		try {
			panel().render(makeProfile());
			expect(document.querySelector('#ffc-tabpanel-profile .ffc-lgpd-section')).toBeNull();
		} finally {
			delete window.ffcDashboard.viewAsUserId;
		}
	});

	it('renders the audience-join section placeholder', () => {
		panel().render(makeProfile());
		expect(document.querySelector('#ffc-tabpanel-profile #ffc-audience-join-section')).not.toBeNull();
	});

	it('draws the notification toggles with the plugin\'s one toggle, focusable (#1748)', () => {
		panel().render(makeProfile());
		const toggle = document.querySelector('#ffc-tabpanel-profile .ffc-notif-toggle');
		expect(toggle).not.toBeNull();
		const label = toggle.closest('label');
		expect(label.classList.contains('ffc-control-toggle')).toBe(true);
		// The on/off mark is every toggle's default, the JS-built one included (#1873).
		expect(label.classList.contains('ffc-control-toggle-mark')).toBe(true);
		expect(label.querySelector('.ffc-control-toggle-track').getAttribute('aria-hidden')).toBe('true');
		expect(label.querySelector('.ffc-control-toggle-label').textContent).not.toBe('');
		expect(document.querySelector('#ffc-tabpanel-profile .ffc-toggle-switch')).toBeNull();
		toggle.focus();
		expect(document.activeElement).toBe(toggle);
	});

	it('leaves the date-message preferences to the Messages tab (#2503)', () => {
		window.ffcDashboard.dateMessagesEnabled = true;
		try {
			panel().render(makeProfile());
			const keys = Array.from(document.querySelectorAll('#ffc-tabpanel-profile .ffc-notif-toggle')).map((el) => el.getAttribute('data-key'));
			expect(keys).toEqual(['notify_appointment_reminder']);
			expect(document.querySelector('#ffc-tabpanel-profile .ffc-notif-hint')).toBeNull();
		} finally {
			delete window.ffcDashboard.dateMessagesEnabled;
		}
	});

	it('leaves the notification preferences out where the app shows them in Preferences', () => {
		window.ffcDashboard.notificationPreferences = false;
		try {
			panel().render(makeProfile());
			expect(document.querySelector('#ffc-tabpanel-profile .ffc-notif-toggle')).toBeNull();
			expect(document.querySelector('#ffc-tabpanel-profile .ffc-notif-list')).toBeNull();
		} finally {
			delete window.ffcDashboard.notificationPreferences;
		}
	});

	it('stores the profile on the panel state', () => {
		const profile = makeProfile({ display_name: 'João' });
		panel().render(profile);
		expect(panel().state).toBe(profile);
	});
});
