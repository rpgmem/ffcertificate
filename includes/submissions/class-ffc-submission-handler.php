<?php
/**
 * SubmissionHandler v3.3.0
 * Complete refactored version with Repository Pattern
 *
 * @package FreeFormCertificate\Submissions
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 * @since 3.1.0 Optimized bulk operations (single query + suspended logging)
 * @since 3.0.0 Repository Pattern integration
 * @since 2.10.0 Encryption & LGPD support
 */

declare(strict_types=1);

namespace FreeFormCertificate\Submissions;

use FreeFormCertificate\Repositories\SubmissionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handler for submission operations.
 */
class SubmissionHandler {

	/**
	 * Repository.
	 *
	 * @var SubmissionRepository
	 */
	private $repository;

	/**
	 * Lifecycle / maintenance collaborator.
	 *
	 * @var SubmissionLifecycleService
	 */
	private $lifecycle;

	/**
	 * The INTERNAL hook wp-cron fires after a submission (#1248).
	 *
	 * It carries one integer. The PUBLIC hook
	 * `ffc_process_submission_hook` still receives the same eight
	 * arguments, fired by {@see self::dispatch_async_pipeline()} after
	 * rehydrating -- which is why the swap is invisible to outside listeners.
	 *
	 * @var string
	 */
	public const ASYNC_PIPELINE_HOOK = 'ffc_process_submission_async';

	/**
	 * The PUBLIC end-of-line hook, with the eight-argument signature.
	 *
	 * @var string
	 */
	public const PIPELINE_HOOK = 'ffc_process_submission_hook';

	/**
	 * The account the last sign-up at the event landed on (#2968).
	 *
	 * @var array{user_id: int, created: bool}|null
	 */
	private $join_account = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->repository = new SubmissionRepository();
		$this->lifecycle  = new SubmissionLifecycleService( $this );
	}

	/**
	 * The account the last {@see self::process_submission()} call with a
	 * `join_password` linked its submission to, and whether that call made
	 * it (#2968). Null when the call made no sign-up or reached no account.
	 *
	 * @return array{user_id: int, created: bool}|null
	 */
	public function join_account(): ?array {
		return $this->join_account;
	}

	/**
	 * Get the submission repository instance
	 *
	 * @return SubmissionRepository
	 */
	public function get_repository(): SubmissionRepository {
		return $this->repository;
	}

	/**
	 * Generate unique magic token
	 */
	private function generate_magic_token(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Generate unique auth code
	 */
	private function generate_unique_auth_code(): string {
		return \FreeFormCertificate\Core\AuthCodeService::generate_globally_unique_auth_code();
	}

	/**
	 * Get submission by ID
	 *
	 * @uses Repository::findById()
	 *
	 * @param int $id ID.
	 * @return array<string, mixed>|null
	 */
	public function get_submission( int $id ) {
		$submission = $this->repository->findById( $id );

		if ( ! $submission ) {
			return null;
		}

		return $this->decrypt_submission_data( $submission );
	}

	/**
	 * Get submission by magic token
	 *
	 * @uses Repository::findByToken()
	 *
	 * @param string $token Token.
	 * @return array<string, mixed>|null
	 */
	public function get_submission_by_token( string $token ) {
		$clean_token = preg_replace( '/[^a-f0-9]/i', '', $token ) ?? '';

		if ( strlen( $clean_token ) !== 32 ) {
			return null;
		}

		$submission = $this->repository->findByToken( $clean_token );

		if ( ! $submission ) {
			return null;
		}

		return $this->decrypt_submission_data( $submission );
	}

	/**
	 * The account a submission belongs to, made when none exists: the
	 * dual lookup over the identifier hashes and the e-mail (#1313).
	 *
	 * A sign-up at the event (#2968) passes the password the person chose:
	 * an account this call makes takes it and is announced by no e-mail,
	 * and {@see self::join_account()} says which account it was.
	 *
	 * @param string|null          $cpf_hash        CPF hash, or null.
	 * @param string|null          $rf_hash         RF hash, or null.
	 * @param string               $user_email      E-mail.
	 * @param array<string, mixed> $submission_data Submission data, for the name.
	 * @param string               $join_password   Password a sign-up chose, or ''.
	 * @param int                  $account         Signed-in account the submission belongs to, or 0 (#3212).
	 * @return int|null Account id, or null when none was reached.
	 */
	private function link_user( ?string $cpf_hash, ?string $rf_hash, string $user_email, array $submission_data, string $join_password, int $account = 0 ): ?int {
		$user_id            = null;
		$this->join_account = null;
		if ( $account > 0 ) {
			// A signed-in person's web form belongs to their own account
			// (#3212): no lookup by what was typed, so an identifier or an
			// e-mail on the form never reaches someone else's account, and
			// none is made.
			\FreeFormCertificate\UserDashboard\CapabilityManager::grant_context_capabilities( $account, \FreeFormCertificate\UserDashboard\CapabilityManager::CONTEXT_CERTIFICATE );
			return $account;
		}
		if ( ( ! empty( $cpf_hash ) || ! empty( $rf_hash ) ) && ! empty( $user_email ) ) {
			if ( class_exists( '\FreeFormCertificate\UserDashboard\UserManager' ) ) {
				// A sign-up at the event (#2968) is told apart from an
				// account that already exists before anything is written.
				$existing_user = '' !== $join_password
					? \FreeFormCertificate\UserDashboard\UserManager::resolve_existing_user( $cpf_hash, $rf_hash, $user_email )
					: 0;
				$user_result   = \FreeFormCertificate\UserDashboard\UserManager::get_or_create_user_dual(
					$cpf_hash,
					$rf_hash,
					$user_email,
					$submission_data,
					\FreeFormCertificate\UserDashboard\CapabilityManager::CONTEXT_CERTIFICATE,
					// The person chose a password on the form, so the
					// "set your password" e-mail would only confuse.
					'' === $join_password,
					// An anonymous form proves no identifier, so it claims no
					// one else's unlinked records (#2244); a logged-in person,
					// or Identity Resolution, does.
					is_user_logged_in()
				);

				if ( ! is_wp_error( $user_result ) ) {
					$user_id = $user_result;
					if ( '' !== $join_password && $user_result > 0 ) {
						// Only an account this submission made takes the
						// password: an existing one is never changed here.
						$created = 0 === $existing_user;
						if ( $created ) {
							wp_set_password( $join_password, (int) $user_result );
						}
						$this->join_account = array(
							'user_id' => (int) $user_result,
							'created' => $created,
						);
					}
				}
			}
		}
		return $user_id;
	}

	/**
	 * Make or reach the account of a sign-up at the event, and save no
	 * certificate (#2974): the form's target counts the person only once
	 * they check out, so the certificate is issued then.
	 *
	 * @param array<string, mixed> $submission_data Sanitized submission data.
	 * @param string               $user_email      E-mail.
	 * @param string               $join_password   Password the person chose.
	 * @return array{user_id: int, created: bool}|null Null when no account was reached.
	 */
	public function join_account_only( array $submission_data, string $user_email, string $join_password ): ?array {
		$digits = isset( $submission_data['cpf_rf'] ) && '' !== (string) $submission_data['cpf_rf']
			? \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) $submission_data['cpf_rf'] )
			: '';
		$kind   = '' === $digits ? '' : \FreeFormCertificate\Core\DataSanitizer::classify_cpf_rf( $digits );
		$hash   = '' === $digits ? null : \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( 'rf' === $kind ? 'rf' : 'cpf', $digits );
		$this->link_user( 'rf' === $kind ? null : $hash, 'rf' === $kind ? $hash : null, $user_email, $submission_data, $join_password );
		return $this->join_account;
	}

	/**
	 * Process submission (main method)
	 *
	 * @uses Repository::insert()
	 *
	 * @param int                                                                                                      $form_id         Form ID.
	 * @param string                                                                                                   $form_title      Form title.
	 * @param array<string, mixed>                                                                                     $submission_data Submission data (passed by reference).
	 * @param string                                                                                                   $user_email      User email.
	 * @param array<int, array<string, mixed>>                                                                         $fields_config   Fields configuration (list of field definitions).
	 * @param array<string, mixed>                                                                                     $form_config     Form configuration.
	 * @param array{submission_date?: int, send_email?: bool, record_ip?: bool, join_password?: string, account?: int} $options Optional. `submission_date` overrides the issue time (unix UTC, default now); `send_email` set to false skips the async e-mail pipeline (default true); `record_ip` set to false stores no IP (default true), since an operator's request is not the participant's — the bulk issue uses all three (#1945). `join_password` is what a person signing up at the event chose (#2968): an account this submission makes takes it and is announced by no e-mail, and {@see self::join_account()} says which account it was. `account` is the signed-in person a web form belongs to (#3212): the submission links to it with no lookup.
	 * @return int|\WP_Error
	 */
	public function process_submission( int $form_id, string $form_title, array &$submission_data, string $user_email, array $fields_config, array $form_config, array $options = array() ) {
		/**
		 * Fires before a submission is saved to the database.
		 *
		 * @since 4.6.4
		 * @param int    $form_id         Form ID.
		 * @param array<string, mixed>  $submission_data Submission data (passed by reference via the method).
		 * @param string $user_email      User email.
		 * @param array<string, mixed>  $form_config     Form configuration.
		 */
		do_action( 'ffc_before_submission_save', $form_id, $submission_data, $user_email, $form_config );

		// 1. Generate auth code if not present.
		if ( empty( $submission_data['auth_code'] ) ) {
			$submission_data['auth_code'] = $this->generate_unique_auth_code();
		}

		// 2. Clean mandatory fields.
		$clean_auth_code = \FreeFormCertificate\Core\DocumentFormatter::clean_auth_code( $submission_data['auth_code'] );

		$clean_cpf_rf = null;
		if ( isset( $submission_data['cpf_rf'] ) && ! empty( $submission_data['cpf_rf'] ) ) {
			$clean_cpf_rf = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) $submission_data['cpf_rf'] );
		}

		// 2b. Classify identifier as CPF or RF by digit length.
		$clean_cpf = null;
		$clean_rf  = null;
		if ( ! empty( $clean_cpf_rf ) ) {
			if ( 'rf' === \FreeFormCertificate\Core\DataSanitizer::classify_cpf_rf( $clean_cpf_rf ) ) {
				$clean_rf = $clean_cpf_rf;
			} else {
				$clean_cpf = $clean_cpf_rf;
			}
		}

		// 3. Generate magic token.
		$magic_token = $this->generate_magic_token();

		// 4. Extract extra data.
		$mandatory_keys = array( 'email', 'cpf_rf', 'auth_code', 'ffc_lgpd_consent' );
		$extra_data     = array_diff_key( $submission_data, array_flip( $mandatory_keys ) );

		$data_json = wp_json_encode( $extra_data );
		if ( 'null' === $data_json || false === $data_json || empty( $data_json ) ) {
			$data_json = '{}';
		}

		// 5. Get user IP. An issue made on the participant's behalf records none:
		// the request is the operator's.
		$user_ip = ( $options['record_ip'] ?? true ) ? \FreeFormCertificate\Core\RequestInput::get_user_ip() : null;

		// 5b. Extract ticket value (for hash-based lookup)
		$ticket_value = isset( $extra_data['ticket'] ) ? strtoupper( trim( (string) $extra_data['ticket'] ) ) : null;

		// 6. Encryption via SensitiveFieldRegistry — single policy source for
		// every field this handler treats as sensitive.
		$encrypted = \FreeFormCertificate\Core\SensitiveFieldRegistry::encrypt_fields(
			\FreeFormCertificate\Core\SensitiveFieldRegistry::CONTEXT_SUBMISSION,
			array(
				'email'   => $user_email,
				'cpf'     => $clean_cpf,
				'rf'      => $clean_rf,
				'user_ip' => $user_ip,
				'ticket'  => $ticket_value,
				// The JSON "{}" means no extra data — skip encryption instead
				// of writing a ciphertext for an empty payload.
				'data'    => '{}' === $data_json ? null : $data_json,
			)
		);

		$email_encrypted   = $encrypted['email_encrypted'] ?? null;
		$email_hash        = $encrypted['email_hash'] ?? null;
		$cpf_encrypted_val = $encrypted['cpf_encrypted'] ?? null;
		$cpf_hash_val      = $encrypted['cpf_hash'] ?? null;
		$rf_encrypted_val  = $encrypted['rf_encrypted'] ?? null;
		$rf_hash_val       = $encrypted['rf_hash'] ?? null;
		$ticket_hash       = $encrypted['ticket_hash'] ?? null;
		$ip_encrypted      = $encrypted['user_ip_encrypted'] ?? null;
		$data_encrypted    = $encrypted['data_encrypted'] ?? null;

		// 7. LGPD Consent. `consent_date` is unix UTC int since 6.6.0 (#249 sub-escopo d).
		$consent_given = isset( $submission_data['ffc_lgpd_consent'] ) && '1' === $submission_data['ffc_lgpd_consent'] ? 1 : 0;
		$consent_date  = $consent_given ? time() : null;
		$consent_text  = $consent_given ? __( 'User agreed to Privacy Policy and data storage', 'ffcertificate' ) : null;

		// 8. Link to WordPress user (v3.1.0)
		//
		// Through the DUAL entry point since 6.26.0 (#1313 PR 7). The lookup is
		// unchanged -- the form carries one `cpf_rf` field, split above into
		// `$clean_cpf` XOR `$clean_rf`, so exactly one of these hashes is ever
		// non-null and the dual resolver queries the same single column the
		// legacy entry point did. What changes is the two things only the dual
		// path does: it asks `ffc_user_profiles` BEFORE the module table, and
		// it feeds that index with whatever it resolved. Certificates are the
		// highest-volume writer of `cpf_hash`, so while this call stayed on the
		// legacy entry point the invariant #1313 exists to create -- whenever a
		// record gains a link to a user, that user's identity index receives
		// the identifiers -- was false for most of the rows in the database.
		$user_id = $this->link_user( $cpf_hash_val, $rf_hash_val, $user_email, $submission_data, (string) ( $options['join_password'] ?? '' ), (int) ( $options['account'] ?? 0 ) );

		$issued_at  = isset( $options['submission_date'] ) ? (int) $options['submission_date'] : time();
		$send_email = $options['send_email'] ?? true;

		// 9. Prepare insert data.
		$insert_data = array(
			'form_id'           => $form_id,
			'user_id'           => $user_id,  // v3.1.0: Link to WordPress user.
			// `submission_date` is unix UTC int since 6.6.0 (#249 sub-escopo a).
			// `time()` is TZ-neutral by construction so we don't go through
			// `current_time()` here.
			'submission_date'   => $issued_at,
			'auth_code'         => $clean_auth_code,
			'status'            => 'publish',
			'magic_token'       => $magic_token,
			'email_encrypted'   => $email_encrypted,
			'email_hash'        => $email_hash,
			'cpf_encrypted'     => $cpf_encrypted_val,
			'cpf_hash'          => $cpf_hash_val,
			'rf_encrypted'      => $rf_encrypted_val,
			'rf_hash'           => $rf_hash_val,
			'ticket_hash'       => $ticket_hash,
			'user_ip_encrypted' => $ip_encrypted,
			'data_encrypted'    => $data_encrypted,
			'consent_given'     => $consent_given,
			'consent_date'      => $consent_date,
			'consent_text'      => $consent_text,
		);

		// Plaintext data column — only if encryption NOT configured.
		if ( class_exists( '\FreeFormCertificate\Core\Encryption' ) && \FreeFormCertificate\Core\Encryption::is_configured() ) {
			$insert_data['data'] = null;
		} else {
			$insert_data['data'] = $data_json;
		}

		// 9. Insert using repository.
		$submission_id = $this->repository->insert( $insert_data );

		if ( ! $submission_id ) {
			return new \WP_Error( 'db_error', __( 'Error saving submission to the database.', 'ffcertificate' ) );
		}

		/**
		 * Fires after a submission is saved to the database.
		 *
		 * @since 4.6.4
		 * @param int    $submission_id   Newly created submission ID.
		 * @param int    $form_id         Form ID.
		 * @param array<string, mixed>  $submission_data Original submission data.
		 * @param string $user_email      User email.
		 */
		do_action( 'ffc_after_submission_save', $submission_id, $form_id, $submission_data, $user_email );

		// Dispatch the async email/notification pipeline. EmailHandler listens
		// on `ffc_process_submission_hook` and decides whether the
		// user email is enabled (and no-ops when emails are globally
		// disabled). Restores the trigger that was orphaned — the hook was
		// registered but never scheduled (#649).
		//
		// WHAT TRAVELS IN THE SCHEDULE IS ONE INTEGER (#1248)
		//
		// Until now eight arguments went, among them the whole
		// `$submission_data` and the `$magic_token`. The schedule lives in the
		// `cron` option, which is AUTOLOADED: while the event was pending,
		// every request to the site would load and unserialize that. And it is
		// worse than cost -- twenty lines above, this same method ENCRYPTS
		// email, CPF, RF and the extra data before the INSERT, and the payload
		// wrote the originals in clear text into `wp_options`, alongside the
		// `magic_token`, which is the entire authentication behind certificate
		// access.
		//
		// `dispatch_async_pipeline()` rehydrates the eight values from the row
		// and the form and fires the public hook with them, so no external
		// listener notices the change.
		if ( $send_email ) {
			$this->schedule_async_pipeline( (int) $submission_id );
		}

		return $submission_id;
	}

	/**
	 * Schedules the e-mail pipeline for one submission, one second from now.
	 *
	 * Public because a quiz retry that passes updates its row instead of
	 * inserting one, and is e-mailed its certificate the same way (#2241).
	 *
	 * @param int $submission_id Submission ID.
	 * @return void
	 */
	public function schedule_async_pipeline( int $submission_id ): void {
		if ( $submission_id > 0 && function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 1, self::ASYNC_PIPELINE_HOOK, array( $submission_id ) );
		}
	}

	/**
	 * Wires the wp-cron listener to {@see self::dispatch_async_pipeline()} (#1248).
	 *
	 * WHY A METHOD AND NOT THE CONSTRUCTOR
	 *
	 * `SubmissionHandler` is instantiated in SEVEN places, and WordPress does
	 * not deduplicate callbacks of distinct objects: an `add_action` in the
	 * constructor would leave seven listeners, that is, seven emails per
	 * submission. What calls this is the `Loader`, which holds the single
	 * instance.
	 *
	 * WHY HERE AND NOT A LOOSE `add_action` IN THE `Loader`
	 *
	 * The hook name stays in one place, next to whoever schedules it. Written
	 * in the `Loader` as a literal, renaming the constant would unregister the
	 * listener in silence -- and a missing listener here raises no error: it
	 * simply stops sending email, which is the shape of #649's defect.
	 *
	 * @return void
	 */
	public function register_async_pipeline(): void {
		add_action( self::ASYNC_PIPELINE_HOOK, array( $this, 'dispatch_async_pipeline' ), 10, 1 );
		add_action( 'ffc_link_sent', array( $this, 'record_link_sent' ), 10, 1 );
	}

	/**
	 * Stores when the link e-mail for a submission was handed to the mailer (#1967).
	 *
	 * Fired by EmailHandler after a successful send that carries the magic link.
	 *
	 * @param int $submission_id Submission ID.
	 * @return void
	 */
	public function record_link_sent( int $submission_id ): void {
		$this->repository->update( $submission_id, array( 'link_sent_at' => time() ) );
	}

	/**
	 * Rehydrates a submission's context and fires the public hook (#1248).
	 *
	 * The wp-cron listener calls this with an integer; out of here comes the eight-argument
	 * `do_action` that `EmailHandler::async_process_submission()` -- and any
	 * third-party integration -- has always received. They are DIFFERENT hooks,
	 * so there is no recursion, and the old listener stays registered: events
	 * scheduled in the old shape, pending at the moment of the update, keep
	 * processing normally.
	 *
	 * TWO NORMALISATIONS THAT DO NOT SHOW -- MEASURED, NOT ASSUMED
	 *
	 * The database stores `cpf_rf` as digits only and `auth_code` as
	 * alphanumerics only, while the visitor may have typed `123.456.789-00`.
	 * That changes no email, because the only two consumers of those values
	 * normalise the INPUT before formatting:
	 * `DocumentFormatter::format_document()` applies `preg_replace('/\D/','')`
	 * and `format_auth_code()` applies `/[^A-Z0-9]/i`. Raw and normalised come
	 * out identical.
	 *
	 * WHAT DOES CHANGE, DELIBERATELY: THE ROW ORDER IN THE ADMIN NOTIFICATION
	 *
	 * `EmailHandler::send_admin_notification()` draws one row per key, in the
	 * array's order. In the original that order was the POST's, with the four
	 * "mandatory" keys interleaved among the form fields. The database split
	 * them from the rest, and their original position is stored nowhere -- so
	 * it is not recoverable.
	 *
	 * The reconstruction therefore groups: identification first, form fields in
	 * the middle, code and consent at the end. The form fields keep their
	 * original order among themselves, because `array_diff_key()` preserves
	 * order and that is how the JSON was written.
	 *
	 * A minor consequence of the same origin: an `ffc_lgpd_consent` posted as
	 * `'0'` disappears from the table, because the database stores a boolean and
	 * a refused consent is indistinguishable from one never sent.
	 *
	 * THE CONFIGURATION READ IS TODAY'S, NOT THE ONE FROM A SECOND AGO
	 *
	 * `_ffc_form_fields` and `_ffc_form_config` are read at fire time. If
	 * somebody edits the form inside the ~1s window, the email goes out with
	 * the new configuration -- which is more correct than going out with the
	 * old one, and than the snapshot the previous payload carried.
	 *
	 * @param int $submission_id The freshly created submission's ID.
	 * @return void
	 */
	public function dispatch_async_pipeline( int $submission_id ): void {
		if ( $submission_id <= 0 ) {
			return;
		}

		$submission = $this->get_submission( $submission_id );
		if ( ! is_array( $submission ) ) {
			// The row may have been deleted between the schedule and the fire.
			return;
		}

		// A quiz attempt is inserted as a certificate and lowered to its
		// result right after, before this fires: one that did not pass must
		// not be emailed its certificate link (#1744).
		if ( \FreeFormCertificate\Core\SubmissionStatus::is_unpassed_quiz( $submission ) ) {
			return;
		}

		// The certificate is final here, so the app hears of it whatever the
		// e-mail settings say (#3152).
		\FreeFormCertificate\Core\AppPush::send( \FreeFormCertificate\Core\AppPush::CERTIFICATE, (int) ( $submission['user_id'] ?? 0 ), \FreeFormCertificate\Core\AppPush::EVENT_ISSUED );

		$form_id     = isset( $submission['form_id'] ) ? (int) $submission['form_id'] : 0;
		$user_email  = isset( $submission['email'] ) ? (string) $submission['email'] : '';
		$magic_token = isset( $submission['magic_token'] ) ? (string) $submission['magic_token'] : '';

		$submission_data = self::submission_data( $submission );

		$fields_config = $form_id > 0 ? get_post_meta( $form_id, '_ffc_form_fields', true ) : array();
		$form_config   = $form_id > 0 ? get_post_meta( $form_id, '_ffc_form_config', true ) : array();

		/**
		 * Fires after a submission is saved, to run the async email pipeline.
		 *
		 * @since 4.6.4
		 * @param int                  $submission_id   Submission ID.
		 * @param int                  $form_id         Form ID.
		 * @param string               $form_title      Form title.
		 * @param array<string, mixed> $submission_data Submission data.
		 * @param string               $user_email      User email.
		 * @param array<string, mixed> $fields_config   Field configuration.
		 * @param array<string, mixed> $form_config     Form configuration.
		 * @param string               $magic_token     Magic token.
		 */
		do_action(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The constant holds the literal `ffc_process_submission_hook`, which already carries the plugin's prefix; the sniff does not resolve constants.
			self::PIPELINE_HOOK,
			$submission_id,
			$form_id,
			$form_id > 0 ? (string) get_the_title( $form_id ) : '',
			$submission_data,
			$user_email,
			is_array( $fields_config ) ? $fields_config : array(),
			is_array( $form_config ) ? $form_config : array(),
			$magic_token
		);
	}

	/**
	 * Drops the cached copies of a row that verification reads.
	 *
	 * The auth-code and magic-token lookups cache the row under their own
	 * keys, which an update by id does not clear: after a change to the
	 * answers, verification would keep serving the old ones until the key
	 * expired.
	 *
	 * @param array<string, mixed> $submission The row, as read before the change.
	 */
	public static function forget_cached_lookups( array $submission ): void {
		foreach ( \FreeFormCertificate\Repositories\SubmissionReader::LOOKUP_CACHE_KEYS as $prefix => $column ) {
			$value = $submission[ $column ] ?? '';
			if ( is_string( $value ) && '' !== $value ) {
				wp_cache_delete( $prefix . $value, 'ffc_submissions' );
			}
		}
	}

	/**
	 * Rebuilds the array the visitor posted, out of the decrypted row.
	 *
	 * The key order is the counterpart documented in
	 * {@see self::dispatch_async_pipeline()} -- it is what the admin
	 * notification draws, so it is pinned here and held by a test.
	 *
	 * @param array<string, mixed> $submission The already decrypted row.
	 * @return array<string, mixed>
	 */
	public static function submission_data( array $submission ): array {
		$data = array();

		$email = isset( $submission['email'] ) ? (string) $submission['email'] : '';
		if ( '' !== $email ) {
			$data['email'] = $email;
		}

		$cpf_rf = isset( $submission['cpf_rf'] ) ? (string) $submission['cpf_rf'] : '';
		if ( '' !== $cpf_rf ) {
			$data['cpf_rf'] = $cpf_rf;
		}

		// The form fields live in the `data` column's JSON, and arrive in the
		// order they were written -- which is their original order among
		// themselves.
		$raw = isset( $submission['data'] ) ? $submission['data'] : '';
		if ( is_string( $raw ) && '' !== $raw ) {
			$extra = json_decode( $raw, true );
			if ( is_array( $extra ) ) {
				foreach ( $extra as $key => $value ) {
					$data[ (string) $key ] = $value;
				}
			}
		}

		$auth_code = isset( $submission['auth_code'] ) ? (string) $submission['auth_code'] : '';
		if ( '' !== $auth_code ) {
			$data['auth_code'] = $auth_code;
		}

		if ( ! empty( $submission['consent_given'] ) ) {
			$data['ffc_lgpd_consent'] = '1';
		}

		return $data;
	}

	/**
	 * Update submission - FIXED v3.0.1
	 *
	 * @uses Repository::updateWithEditTracking()
	 *
	 * @param int                  $id         Submission ID.
	 * @param string               $new_email  New email.
	 * @param array<string, mixed> $clean_data Clean data.
	 */
	public function update_submission( int $id, string $new_email, array $clean_data ): bool {
		/**
		 * Fires before a submission is updated.
		 *
		 * @since 4.6.4
		 * @param int    $id         Submission ID.
		 * @param string $new_email  New email value.
		 * @param array<string, mixed>  $clean_data Sanitized submission data.
		 */
		do_action( 'ffc_before_submission_update', $id, $new_email, $clean_data );

		$update_data = array();
		$has_data    = ! empty( $clean_data );
		$data_json   = null;

		if ( $has_data ) {
			// Remove edit tracking from JSON data (should be in columns).
			unset( $clean_data['is_edited'], $clean_data['edited_at'] );
			$data_json = wp_json_encode( $clean_data, JSON_UNESCAPED_UNICODE );
		}

		// Route sensitive fields through the registry.
		$encrypted   = \FreeFormCertificate\Core\SensitiveFieldRegistry::encrypt_fields(
			\FreeFormCertificate\Core\SensitiveFieldRegistry::CONTEXT_SUBMISSION,
			array(
				'email' => '' !== $new_email ? $new_email : null,
				'data'  => $has_data ? ( $data_json ? $data_json : '{}' ) : null,
			)
		);
		$update_data = array_merge( $update_data, $encrypted );

		// When data is updated and encryption is active, the plaintext column
		// must be NULLed out; otherwise store the plaintext json.
		if ( $has_data ) {
			if ( isset( $encrypted['data_encrypted'] ) ) {
				$update_data['data'] = null;
			} else {
				$update_data['data'] = $data_json;
			}
		}

		$result = $this->repository->updateWithEditTracking( $id, $update_data );

		if ( false !== $result ) {
			/**
			 * Fires after a submission is updated.
			 *
			 * @since 4.6.4
			 * @param int   $id          Submission ID.
			 * @param array $update_data Data that was updated.
			 */
			do_action( 'ffc_after_submission_update', $id, $update_data );
		}

		return (bool) $result;  // Convert int|false to bool.
	}

	/**
	 * Update user link for a submission
	 *
	 * @since 4.3.0
	 * @param int      $id Submission ID.
	 * @param int|null $user_id WordPress user ID or null to unlink.
	 * @return bool True on success
	 */
	public function update_user_link( int $id, ?int $user_id ): bool {
		// `edited_at` is unix UTC int since 6.6.0 (#249 sub-escopo d).
		$update_data = array(
			'user_id'   => $user_id,
			'edited_at' => time(),
			'edited_by' => get_current_user_id(),
		);

		$result = $this->repository->update( $id, $update_data );

		if ( false !== $result && class_exists( '\FreeFormCertificate\Core\ActivityLog' ) ) {
			// The action goes in the first argument; the second is the level.
			// These were swapped, so every link/unlink logged as the generic
			// `submission` while the real action name landed in the level slot
			// and was discarded by the level validation (#1024).
			$ffc_action = $user_id ? 'user_linked' : 'user_unlinked';
			\FreeFormCertificate\Core\ActivityLog::log(
				$ffc_action,
				\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
				array(
					'submission_id' => $id,
					'user_id'       => $user_id,
					'admin_id'      => get_current_user_id(),
				)
			);
		}

		return (bool) $result;
	}

	/**
	 * Decrypt submission data.
	 * Uses Encryption::decrypt_field() for each sensitive field.
	 *
	 * @param mixed $submission Submission.
	 * @return array<string, mixed>
	 */
	public function decrypt_submission_data( $submission ): array {
		if ( ! $submission || ! class_exists( '\FreeFormCertificate\Core\Encryption' ) ) {
			return $submission;
		}

		$submission['email']   = \FreeFormCertificate\Core\Encryption::decrypt_field( $submission, 'email' );
		$submission['user_ip'] = \FreeFormCertificate\Core\Encryption::decrypt_field( $submission, 'user_ip' );
		$submission['data']    = \FreeFormCertificate\Core\Encryption::decrypt_field( $submission, 'data' );

		// Decrypt split cpf/rf columns.
		$cpf_val = \FreeFormCertificate\Core\Encryption::decrypt_field( $submission, 'cpf' );
		$rf_val  = \FreeFormCertificate\Core\Encryption::decrypt_field( $submission, 'rf' );

		if ( ! empty( $cpf_val ) ) {
			$submission['cpf_rf'] = $cpf_val;
			$submission['cpf']    = $cpf_val;
			$submission['rf']     = null;
		} elseif ( ! empty( $rf_val ) ) {
			$submission['cpf_rf'] = $rf_val;
			$submission['rf']     = $rf_val;
			$submission['cpf']    = null;
		} else {
			$submission['cpf_rf'] = '';
			$submission['cpf']    = null;
			$submission['rf']     = null;
		}

		return $submission;
	}

	/**
	 * Trash submission
	 *
	 * @uses Repository::updateStatus()
	 * @param int $id ID.
	 */
	public function trash_submission( int $id ): bool {
		return $this->lifecycle->trash_submission( $id );
	}

	/**
	 * Restore submission
	 *
	 * @uses Repository::updateStatus()
	 * @param int $id ID.
	 */
	public function restore_submission( int $id ): bool {
		return $this->lifecycle->restore_submission( $id );
	}

	/**
	 * Permanently delete submission
	 *
	 * @uses Repository::delete()
	 * @param int $id ID.
	 */
	public function delete_submission( int $id ): bool {
		return $this->lifecycle->delete_submission( $id );
	}

	/**
	 * Bulk trash submissions (optimized)
	 *
	 * @uses Repository::bulkUpdateStatus()
	 *
	 * @param array<int, int> $ids Array of submission IDs.
	 * @return int|false Number of rows affected or false on error
	 */
	public function bulk_trash_submissions( array $ids ) {
		return $this->lifecycle->bulk_trash_submissions( $ids );
	}

	/**
	 * Bulk restore submissions (optimized)
	 *
	 * @uses Repository::bulkUpdateStatus()
	 *
	 * @param array<int, int> $ids Array of submission IDs.
	 * @return int|false Number of rows affected or false on error
	 */
	public function bulk_restore_submissions( array $ids ) {
		return $this->lifecycle->bulk_restore_submissions( $ids );
	}

	/**
	 * Move submissions between forms, skipping conflicts.
	 *
	 * Wraps SubmissionRepository::moveBetweenForms with the same
	 * disable-logging-then-log-once pattern used by the other bulk methods,
	 * so a 50-row move produces a single `submission_moved` activity entry
	 * instead of 50 individual `data_modified` entries.
	 *
	 * @param int             $from_form_id Source form ID.
	 * @param int             $to_form_id   Target form ID.
	 * @param array<int, int> $ids          Submission IDs.
	 * @return array{moved: list<int>, conflicts: list<int>}
	 */
	public function move_submissions_between_forms( int $from_form_id, int $to_form_id, array $ids ): array {
		return $this->lifecycle->move_submissions_between_forms( $from_form_id, $to_form_id, $ids );
	}

	/**
	 * Bulk delete submissions permanently (optimized)
	 *
	 * @uses Repository::bulkDelete()
	 *
	 * @param array<int, int> $ids Array of submission IDs.
	 * @return int|false Number of rows deleted or false on error
	 */
	public function bulk_delete_submissions( array $ids ) {
		return $this->lifecycle->bulk_delete_submissions( $ids );
	}

	/**
	 * Delete all submissions for a form
	 *
	 * @uses Repository::deleteByFormId()
	 */
	/**
	 * Delete all submissions (optionally by form_id)
	 *
	 * @param int|null $form_id Form ID to delete from, or null for all forms.
	 * @param bool     $reset_auto_increment Reset ID counter to 1.
	 * @return int Number of rows deleted
	 */
	public function delete_all_submissions( ?int $form_id = null, bool $reset_auto_increment = false ): int {
		return $this->lifecycle->delete_all_submissions( $form_id, $reset_auto_increment );
	}

	/**
	 * Reset AUTO_INCREMENT counter
	 *
	 * @return bool Query result
	 */
	public function reset_submission_counter(): bool {
		return $this->lifecycle->reset_submission_counter();
	}

	/**
	 * Run data cleanup (old submissions)
	 *
	 * @return int Number of deleted submissions
	 */
	public function run_data_cleanup(): int {
		return $this->lifecycle->run_data_cleanup();
	}

	/**
	 * Ensure magic token exists
	 *
	 * @param int $submission_id Submission ID.
	 * @return string The stored token, or '' when the submission is missing or the save failed.
	 */
	public function ensure_magic_token( int $submission_id ): string {
		$submission = $this->repository->findById( $submission_id );

		// If submission not found, return empty string.
		if ( ! $submission ) {
			return '';
		}

		// If token already exists, return it.
		if ( ! empty( $submission['magic_token'] ) ) {
			return $submission['magic_token'];
		}

		// Generate new token.
		$magic_token = $this->generate_magic_token();

		// Save to database; a token the save refused would open nothing (#2187).
		$saved = $this->repository->update(
			$submission_id,
			array(
				'magic_token' => $magic_token,
			)
		);

		return false === $saved ? '' : $magic_token;
	}
}
