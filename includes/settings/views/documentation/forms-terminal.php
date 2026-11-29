<?php
/**
 * Documentation partial — Forms: Terminal.
 *
 * The form editor's Terminal tab (#2892): an event terminal issuing the
 * certificate from the participant's app QR, its window, who may receive,
 * the restrictions that apply there and what happens to a missing field.
 *
 * @package FreeFormCertificate\Settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!-- Forms: Terminal Section -->
<div class="card">
	<h3 id="forms-terminal" class="ffc-icon-qr"><?php esc_html_e( 'Certificate at the terminal', 'ffcertificate' ); ?></h3>

	<p><?php esc_html_e( 'The form editor\'s Terminal tab lets an event terminal read the QR in the participant\'s app and issue the certificate at once, from the profile. The form still accepts entries on the site at the same time.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'When it can be turned on', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'The terminal reads while the form is open: the date and hours are the Time tab\'s, with no window of their own, and the opening and closing must fall on the same day. A form with a quiz cannot take the terminal, because the certificate needs the answers. The switch refuses to turn on and says why; a form that stops qualifying when it is saved has the terminal turned off, with a notice.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'The switch is on by default: a form that never set it takes the terminal whenever it qualifies. Turn it off to keep a form out of every terminal. Pairing a terminal lists these forms beside the events, and only what is open today or later, within the next 7 days, ever shows.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'Who may receive at the terminal', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'Any account, or only the people on the Security tab\'s allow list. The deny list, the submission limits and the ticket apply to a reading; the password and the GPS area do not, because standing at the terminal proves both. With the ticket on, the terminal asks for the code before the QR and keeps it for 60 seconds, each code once, and pauses reading while it is offline. The result names what happened: certificate issued, already issued, attendance recorded with data still missing (in amber, the terminal free for the next person), or refused with the reason.', 'ffcertificate' ); ?></p>

	<p><?php esc_html_e( 'In the app, the form shows under Presence for everyone the terminal would accept, over the same 7 days, with the code ready for its day; a form that checks a deny or allow list shows only to whom it lets in, and one whose certificate was already issued shows as recorded. A form with a ticket says to have the code ready.', 'ffcertificate' ); ?></p>

	<p><?php esc_html_e( 'Offline, a form without a ticket keeps each reading with its time and tells the person the certificate reaches the app when the terminal syncs. A form with a ticket shows Reading paused instead, with the reason in the operator menu too, and asks participants to use the form page projected at the event; reading resumes on its own when the connection returns.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'A field the profile cannot fill', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'The tab names each required field with no profile source. Whoever lacks it has the attendance recorded and receives "Complete your certificate". The certificate\'s code is fixed at that reading, and the certificate completed later keeps it, with the reading\'s time as its issue time. When the profile holds both an RF and a CPF, the RF is the one used. The side box shows the reading hours, the paired terminals and how many certificates the terminal issued.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'In the app, the Certificates screen lists it under To complete, with the fields still missing and the date the link closes, and its button opens the form on that screen, filled from the profile, so the form needs no page of its own. The CPF/RF the profile holds is shown masked, and it and every other field the profile answers are locked; only what is missing is left to fill. The certificate carries the full number. Home lists it under Pending, and the e-mail links to the same screen, so a lost e-mail does not lose the certificate. Without the app, the e-mail links to the form\'s page, when one is published. A person who showed the QR in the app does not need to look for it: once the terminal reads the code, the app opens Certificates when the certificate was issued, or the form to complete when data is missing.', 'ffcertificate' ); ?></p>

	<h4 id="forms-terminal-checkout"><?php esc_html_e( 'Check-out', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'Requires check-out, on the Terminal tab, issues the certificate only at the check-out. The first reading checks the person in and makes every check, a ticket included; the second, once the check-out opens, issues the certificate dated by the check-in, or waits on profile data as any reading does. The rule is the one an event\'s Check-in tab offers: Minimum stay, recommended, counted from each person\'s own check-in, or Window at the end, around the form\'s closing time. The readings screen shows a check-in still waiting as Awaiting check-out, and the terminal\'s operator menu lists who owes one.', 'ffcertificate' ); ?></p>

	<h4 id="forms-terminal-signup"><?php esc_html_e( 'Sign-up at the event', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'With Accepts on-site sign-up on, the terminal also offers a code to people without the app, under "I don\'t have the app". Their phone reads it and opens this form on its page, with a pass that lasts 15 minutes. The form adds a password and its confirmation, and submitting it issues the certificate as usual: the form\'s own limits, area and hours still apply. A new account takes the chosen password and is signed in, with no "set your password" e-mail; an account that already exists for the CPF/RF or the e-mail keeps its password, and its owner receives a link to set a new one, at most once a day. The result leads to the certificate in the app; the certificate e-mail follows the form\'s own setting.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'On a form that requires a check-out, the sign-up is the check-in: submitting the form creates or reaches the account and issues no certificate, and the result says the check-out is still owed. What the person typed is kept, encrypted, until the check-out, which they make by showing the app\'s presence code to the terminal, or which an operator records by hand with Register check-out, beside a reading Awaiting check-out on the readings screen, at the time typed. The certificate is then issued, dated by the check-in, as at the terminal.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'While anyone still owes a check-out, the readings screen shows Check-out still pending, with Register check-out for everyone pending: one time of day, applied on each person\'s own check-in day, as an event\'s list does when check-in closes. Each person receives the certificate as at the terminal; anyone whose check-in comes after that time stays pending, to be registered one by one.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'The form must ask for a CPF/RF and an e-mail; the tab says what is missing. A form on a published page of its own sends the phone there; any other form opens on the Event Sign-up page the plugin manages, which shows a form only to a phone that came from the terminal\'s code. Opens only from the terminal hides the form from anyone who arrives without the code. A certificate issued this way is marked Terminal in the submissions list, the readings screen shows it as Signed up at the event, and the activity log records it; to undo one, move the submission to the trash.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'A sign-up the site refuses, such as an expired code, an expired sign-up link or a booking that does not take it, is logged as Sign-up at the Event Refused; repeats of the same refusal fold into one entry every ten minutes. Trashing or restoring a submission a terminal issued says so in its log entry.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'The readings screen', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'View readings, in the Terminal tab\'s side box, opens what the terminals read for this form: how many readings, certificates issued, readings awaiting profile data and refusals; a warning for each offline terminal that still holds readings; and the list, searchable by name, e-mail or full RF and filtered by result, with the reading time, the terminal, the reason for a refusal and the certificate\'s validation code.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'Export CSV writes the same list, with the search and the result filter on screen, for any number of readings. The RF comes masked unless the exporter holds ffc_view_certificates_pii; a file with it in clear is recorded in the activity log.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'A person read twice shows once, with the result of the first valid reading. The RF is masked; a holder of ffc_view_certificates_pii reveals it, and every reveal is recorded in the activity log. The screen needs ffc_checkin_certificates, held by Certificates - Submissions Operator and above, Certificates - Forms Manager and FFC Administrator.', 'ffcertificate' ); ?></p>
</div>
