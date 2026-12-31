<?php
/**
 * SubmissionContext
 *
 * Mutable value object threaded through the submission entry guards
 * (#563 Sprint 1). Each guard reads what it needs and writes back the
 * state later stages depend on, replacing the long run of local
 * variables the monolithic `handle_submission_ajax()` used to carry.
 *
 * Intentionally a plain DTO (public typed properties, no behaviour) so
 * guards stay the unit under test and the context is trivial to assemble
 * in tests.
 *
 * @package FreeFormCertificate\Frontend\Submission
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared state for the submission pipeline.
 */
class SubmissionContext {

	/**
	 * Request values the stages read instead of `$_POST`, or null to read
	 * `$_POST`. The REST submit route sets it to the JSON body, so it runs
	 * the same stages as the web form (#1861). Read through
	 * {@see SubmissionInput}, never directly.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $input = null;

	/**
	 * Whether a valid schedule-exception token accompanied the request.
	 *
	 * @var bool
	 */
	public bool $has_exception = false;

	/**
	 * Verified schedule-exception payload, or null when none.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $schedule_exception_payload = null;

	/**
	 * Resolved form post id.
	 *
	 * @var int
	 */
	public int $form_id = 0;

	/**
	 * `_ffc_form_config` post meta.
	 *
	 * @var array<string, mixed>
	 */
	public array $form_config = array();

	/**
	 * `_ffc_form_fields` post meta.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $fields_config = array();

	/**
	 * Sanitized submission values keyed by field name.
	 *
	 * @var array<string, mixed>
	 */
	public array $submission_data = array();

	/**
	 * Normalized (lowercased) submitter email.
	 *
	 * @var string
	 */
	public string $user_email = '';

	/**
	 * Restriction password captured from POST.
	 *
	 * @var string
	 */
	public string $val_password = '';

	/**
	 * Restriction ticket captured from POST (uppercased).
	 *
	 * @var string
	 */
	public string $val_ticket = '';

	/**
	 * Submitted CPF/RF digits, when present.
	 *
	 * @var string
	 */
	public string $val_cpf = '';

	/**
	 * Cleaned device-fingerprint signals, or null when none usable.
	 *
	 * @var array<string, string>|null
	 */
	public ?array $device_signals = null;

	/**
	 * Whether the per-device rate-limit gate is bypassed (manager / reprint).
	 *
	 * @var bool
	 */
	public bool $skip_device = false;

	/**
	 * Whether the per-address gate is bypassed: the authenticated Forms API,
	 * whose calls all come from one server address (#2342).
	 *
	 * @var bool
	 */
	public bool $skip_ip = false;

	/**
	 * Result of the access-restriction check (whitelist/ticket/etc.).
	 *
	 * @var array<string, mixed>
	 */
	public array $restriction_result = array();

	/**
	 * Whether this request claimed a one-use ticket that no saved row holds
	 * yet (#2341). Set by AccessRestrictionGuard; SubmissionPersister settles
	 * it, consuming the ticket once a row is written and releasing the claim
	 * when the request ends without one.
	 *
	 * @var bool
	 */
	public bool $ticket_claim_open = false;

	/**
	 * The invitation this submission answers (#1948), or null.
	 *
	 * @var array{booking_id: int, user_id: int, name: string, email: string, event: string, completion: bool}|null
	 */
	public ?array $invite = null;

	/**
	 * Persisted (or resolved) submission row id.
	 *
	 * @var int
	 */
	public int $submission_id = 0;

	/**
	 * Submission date string (wall-clock 'mysql') for the success render.
	 *
	 * @var string
	 */
	public string $real_submission_date = '';

	/**
	 * Whether this resolved to a reprint of an existing certificate.
	 *
	 * @var bool
	 */
	public bool $is_reprint = false;

	/**
	 * Whether the form runs in quiz mode.
	 *
	 * @var bool
	 */
	public bool $is_quiz = false;

	/**
	 * Quiz score breakdown, when quiz mode is active.
	 *
	 * @var array{score: int, max_score: int, percent: int, correct_count: int, question_count: int, results: array<string, bool>, pending: list<string>}|null
	 */
	public ?array $quiz_score = null;

	/**
	 * Whether the submission waits for a person to grade an open answer
	 * (#1732): no certificate, no PDF, and a response that says so.
	 *
	 * @var bool
	 */
	public bool $awaiting_grading = false;

	/**
	 * What the screen says instead of handing over a reprint (#2241): the
	 * certificate's link went to its stored address. Null when the
	 * certificate is shown.
	 *
	 * @var string|null
	 */
	public ?string $reprint_notice = null;

	/**
	 * The stored submission this form, CPF/RF and ticket already have (#2241),
	 * looked up once and read by every stage that needs it: the rate-limit
	 * guard, the spent-ticket check and the persister. `false` until the
	 * lookup runs; null when nothing matched. Filled by
	 * {@see \FreeFormCertificate\Frontend\ReprintDetector::row_for()}.
	 *
	 * @var object|false|null
	 */
	public $existing_row = false;

	/**
	 * The terminal whose sign-up pass the submission carried (#2968); 0
	 * when it carried none or the pass came from a booking's projected
	 * code (#3358). Whether there was a pass is {@see self::$join_target}.
	 *
	 * @var int
	 */
	public int $join_terminal = 0;

	/**
	 * What the sign-up pass was issued for (#2968): the form itself, or an
	 * audience booking whose linked form this is. Null without a pass.
	 *
	 * @var array{target_type: string, target_id: int}|null
	 */
	public ?array $join_target = null;

	/**
	 * The password a person signing up at the event chose (#2968). Empty
	 * when the submission is no sign-up, or the person is signed in.
	 *
	 * @var string
	 */
	public string $join_password = '';

	/**
	 * The account a sign-up landed on (#2968): its id, and whether this
	 * submission made it. Null when no sign-up reached an account.
	 *
	 * @var array{user_id: int, created: bool}|null
	 */
	public ?array $join_account = null;

	/**
	 * Whether a sign-up at the event was taken as a check-in (#2974): its
	 * target counts the person only once they check out, so no certificate
	 * was saved and the certificate is issued at the check-out.
	 *
	 * @var bool
	 */
	public bool $join_checkin = false;

	/**
	 * The account a sign-up taken as a check-in belongs to (#2974): the one
	 * it made or reached, or the signed-in person's; 0 otherwise.
	 *
	 * @var int
	 */
	public int $join_user_id = 0;

	/**
	 * Whether a sign-up was taken as a check-in because the day it records
	 * does not yet meet the booking's attendance rule (#3231), rather than
	 * because a check-out is owed.
	 *
	 * @var bool
	 */
	public bool $join_awaits_attendance = false;

	/**
	 * The group the person declared on a form with linked audiences (#3209),
	 * as {@see FormAudienceGuard} resolved it; 0 when the form offers none.
	 *
	 * @var int
	 */
	public int $audience_id = 0;

	/**
	 * The signed-in account a web submission belongs to (#3212), as
	 * {@see SignedInIdentity} set it; 0 for a visitor, an invitation, a
	 * terminal sign-up or the REST pipeline.
	 *
	 * @var int
	 */
	public int $account_user_id = 0;

	/**
	 * Generated PDF payload handed back to the client.
	 *
	 * @var mixed
	 */
	public $pdf_data = null;

	/**
	 * Final success response payload for wp_send_json_success().
	 *
	 * @var array<string, mixed>
	 */
	public array $response = array();
}
