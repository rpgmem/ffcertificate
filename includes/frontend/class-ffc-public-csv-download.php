<?php
/**
 * PublicCsvDownload
 *
 * Public-facing CSV download feature.
 *
 * Flow (with JavaScript — AJAX batched):
 *  1. Admin enables the feature on a form and generates a hash.
 *  2. Admin embeds [ffc_csv_download] on a WP page and shares it with
 *     the form ID + hash.
 *  3. JS intercepts form submit and drives a 3-step AJAX flow via
 *     {@see PublicCsvExporter}: start → batch (×N) → download.
 *     A progress bar shows real processed/total feedback.
 *
 * Fallback (without JavaScript):
 *  The form submits normally via admin-post.php to {@see handle_request()},
 *  which streams the CSV synchronously (legacy path). Since #3304 it cannot
 *  complete: the ALTCHA challenge needs JavaScript, so the gate refuses the
 *  request; whether the path is retired is #3335.
 *
 * S5 split (#141): the validation gate moved to {@see CsvDownloadValidator}
 * and the intermediate-screen payload builder moved to
 * {@see CsvDownloadFormInfoBuilder}. This class is now the thin facade that
 * owns hooks, request orchestration, the audit-log export, and the flash
 * message helpers. The validation public methods remain on the facade as
 * forwarders so existing callers (PublicCsvExporter, unit tests) keep
 * working unchanged.
 *
 * @package FreeFormCertificate
 * @since   5.1.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend;

use FreeFormCertificate\Core\Button;
use FreeFormCertificate\Core\Utils;
use FreeFormCertificate\Core\Capabilities;
use FreeFormCertificate\Core\RequestInput;

use FreeFormCertificate\Frontend\Csv\CsvDownloadAuditLog;
use FreeFormCertificate\Frontend\Csv\CsvDownloadFlash;

use FreeFormCertificate\Security\Geofence;
use FreeFormCertificate\Security\RateLimiter;
use FreeFormCertificate\Security\ReadRateGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public-facing CSV download handler with intermediate info screen.
 *
 * @since 5.1.0
 */
class PublicCsvDownload {

	const SHORTCODE           = 'ffc_csv_download';
	const ACTION              = 'ffc_public_csv_download';
	const NONCE_ACTION        = 'ffc_public_csv_download';
	const META_ENABLED        = '_ffc_csv_public_enabled';
	const META_HASH           = '_ffc_csv_public_hash';
	const META_LIMIT          = '_ffc_csv_public_limit';
	const META_COUNT          = '_ffc_csv_public_count';
	const META_CPF_MODE       = '_ffc_csv_public_cpf_mode';
	const META_CPF_WHITELIST  = '_ffc_csv_public_cpf_whitelist';
	const META_DOWNLOAD_LOG   = '_ffc_csv_public_download_log';
	const DOWNLOAD_LOG_MAX    = 100;
	const FLASH_TRANSIENT_TTL = 60; // Seconds.

	/**
	 * Read pool of the screen's form details, preview, download and export
	 * start (#2341): the IP limit above it is fed by submissions only, so on
	 * its own it never stopped a caller of these endpoints.
	 */
	const RATE_ENDPOINT = 'public_csv';

	/**
	 * Read pool of the three operator actions.
	 */
	const RATE_ENDPOINT_ACTIONS = 'public_csv_actions';

	/**
	 * The export name a public download's PII-access entry carries (#2341).
	 */
	const PII_EXPORT_TYPE = 'public_csv';

	const EXPORT_LOG_ACTION = 'ffc_export_csv_public_download_log';
	const EXPORT_LOG_NONCE  = 'ffc_export_csv_public_download_log';

	/**
	 * Validation collaborator (form-access / hash / CPF gates).
	 *
	 * @var CsvDownloadValidator
	 */
	private CsvDownloadValidator $validator;

	/**
	 * Intermediate-screen payload builder.
	 *
	 * @var CsvDownloadFormInfoBuilder
	 */
	private CsvDownloadFormInfoBuilder $form_info_builder;

	/**
	 * Flash-message helper (transient keyed by visitor IP).
	 *
	 * @var CsvDownloadFlash
	 */
	private CsvDownloadFlash $flash;

	/**
	 * Wire up the small collaborators that hold the extracted logic.
	 */
	public function __construct() {
		$this->validator         = new CsvDownloadValidator();
		$this->form_info_builder = new CsvDownloadFormInfoBuilder();
		$this->flash             = new CsvDownloadFlash();
	}

	/**
	 * Register shortcode + admin-post + AJAX handlers.
	 */
	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );

		// Synchronous fallback (no-JS path).
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_request' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_request' ) );

		// AJAX: form info (intermediate screen).
		add_action( 'wp_ajax_ffc_public_csv_info', array( $this, 'ajax_info' ) );
		add_action( 'wp_ajax_nopriv_ffc_public_csv_info', array( $this, 'ajax_info' ) );

		// AJAX: certificate preview.
		add_action( 'wp_ajax_ffc_public_cert_preview', array( $this, 'ajax_cert_preview' ) );
		add_action( 'wp_ajax_nopriv_ffc_public_cert_preview', array( $this, 'ajax_cert_preview' ) );

		// AJAX: open the form ahead of its scheduled start.
		add_action( 'wp_ajax_ffc_public_open_early', array( $this, 'ajax_open_early' ) );
		add_action( 'wp_ajax_nopriv_ffc_public_open_early', array( $this, 'ajax_open_early' ) );

		// AJAX: postpone the form's close time (one-shot, same day).
		add_action( 'wp_ajax_ffc_public_extend_end', array( $this, 'ajax_extend_end' ) );
		add_action( 'wp_ajax_nopriv_ffc_public_extend_end', array( $this, 'ajax_extend_end' ) );

		// AJAX: stage a per-submission schedule exception (#366).
		add_action( 'wp_ajax_ffc_public_schedule_exception', array( $this, 'ajax_schedule_exception' ) );
		add_action( 'wp_ajax_nopriv_ffc_public_schedule_exception', array( $this, 'ajax_schedule_exception' ) );

		// AJAX batched export (JS path): register the public source with the
		// shared registry; the unified dispatcher (wired in Loader, #772) routes
		// `type=public_forms` requests through the `ffc_export_*` endpoints.
		\FreeFormCertificate\Core\SourceRegistry::register(
			PublicFormsExportSource::TYPE,
			static function (): PublicFormsExportSource {
				return new PublicFormsExportSource( new \FreeFormCertificate\Repositories\SubmissionRepository() );
			}
		);

		// 6.3.3: admin-only audit log export. Logged-in only, no nopriv.
		// `accepted_args` 0: this handler's parameter is a typed injection seam,
		// and `admin_post_*` fires with no arguments -- which core turns into a
		// literal `''` that `WP_Hook` would pass in, a TypeError under
		// `strict_types`. Same defect as the recruitment example CSV (#1521).
		add_action( 'admin_post_' . self::EXPORT_LOG_ACTION, array( $this, 'handle_export_log_request' ), 10, 0 );
	}

	// ──────────────────────────────────────────────────────────────.
	// Shortcode rendering.
	// ──────────────────────────────────────────────────────────────.

	/**
	 * The browser step's strings on this screen, which downloads a file and
	 * issues nothing (#2341). Merged over the form's by
	 * `BrowserGate::script_config()`.
	 *
	 * @return array<string, string>
	 */
	public static function preflight_strings(): array {
		return array(
			'secureRequired'       => __( 'This page requires a secure connection (HTTPS). Please contact the site administrator.', 'ffcertificate' ),
			/* translators: %s: a list of browsers, such as "Safari, Chrome, Firefox or Edge". */
			'inAppBody'            => __( 'You are viewing this page inside an app, where downloading the file often fails. Open it in %s.', 'ffcertificate' ),
			'browserFeaturesTitle' => __( 'This browser cannot run this page', 'ffcertificate' ),
			/* translators: %s: a list of browsers, such as "Safari, Chrome, Firefox or Edge". */
			'browserFeaturesBody'  => __( 'This browser is missing features this page needs to download the file. Open this page in %s.', 'ffcertificate' ),
		);
	}

	/**
	 * Render the public download form.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'title' => __( 'Public Operator Access', 'ffcertificate' ),
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);

		$flash         = $this->get_flash_message();
		$security_html = \FreeFormCertificate\Core\SecurityService::render_security_fields( \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV );

		// The link may carry the form and the hash in the query or, so the
		// hash stays out of the address bar and of logs, as a POST (#2341).
		// The page script removes a query hash from the address bar.
		$prefill_form_id = RequestInput::get_get_int( 'form_id' );
		$prefill_hash    = RequestInput::get_get_string( 'hash' );
		if ( '' === $prefill_hash ) {
			$prefill_hash = RequestInput::get_post_string( 'hash' );
		}
		if ( 0 === $prefill_form_id ) {
			$prefill_form_id = RequestInput::get_post_int( 'form_id' );
		}

		// CPF gate mode is per-form. We can't read it without a known form_id;
		// when prefilled, honour that form's setting. Otherwise render the
		// CPF field unconditionally so the validator can apply per-form
		// rules server-side.
		$cpf_mode = 'optional';
		if ( $prefill_form_id > 0 && get_post_type( $prefill_form_id ) === 'ffc_form' ) {
			$cpf_mode = (string) get_post_meta( $prefill_form_id, '_ffc_csv_public_cpf_mode', true );
			if ( '' === $cpf_mode ) {
				$cpf_mode = 'none';
			}
		}

		ob_start();
		?>
		<div class="ffc-shortcode ffc-verification-container ffc-verification-manual ffc-public-csv-download">
			<div class="ffc-verification-header">
				<h2><?php echo esc_html( $atts['title'] ); ?></h2>
				<p><?php esc_html_e( 'Enter the Form ID and the access hash to see the form\'s status and, where the form allows it, start it early, postpone its close, create a schedule exception or download its submissions (CSV).', 'ffcertificate' ); ?></p>
			</div>

			<?php if ( $flash ) : ?>
				<div class="ffc-verify-result ffc-pcd-message">
					<?php
					$flash_notice = 'error' === $flash['type']
						? \FreeFormCertificate\Core\Notice::render( 'danger', 'error', (string) $flash['message'], '', array( 'role' => 'alert' ) )
						: \FreeFormCertificate\Core\Notice::render( 'success', 'success', (string) $flash['message'] );
					echo $flash_notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every value.
					?>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ffc-verification-form">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::NONCE_ACTION, '_ffc_pcd_nonce' ); ?>

				<div class="ffc-form-field">
					<label for="ffc-pcd-form-id">
						<?php esc_html_e( 'Form ID', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span>
					</label>
					<input
						type="number"
						id="ffc-pcd-form-id"
						name="form_id"
						class="ffc-input"
						min="1"
						step="1"
						required
						aria-required="true"
						value="<?php echo $prefill_form_id ? esc_attr( (string) $prefill_form_id ) : ''; ?>">
				</div>

				<div class="ffc-form-field">
					<label for="ffc-pcd-hash">
						<?php esc_html_e( 'Access Hash', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span>
					</label>
					<input
						type="text"
						id="ffc-pcd-hash"
						name="hash"
						class="ffc-input"
						required
						aria-required="true"
						autocomplete="off"
						value="<?php echo esc_attr( $prefill_hash ); ?>">
				</div>

				<?php if ( 'none' !== $cpf_mode ) : ?>
					<div class="ffc-lgpd-consent ffc-pcd-cpf-consent">
						<div class="ffc-form-field">
							<label for="ffc-pcd-cpf" class="ffc-consent-text">
								<?php esc_html_e( 'CPF', 'ffcertificate' ); ?>
								<?php if ( 'optional' !== $cpf_mode ) : ?>
									<span class="ffc-required" aria-hidden="true">*</span>
								<?php endif; ?>
							</label>
							<input
								type="text"
								id="ffc-pcd-cpf"
								name="cpf"
								class="ffc-input"
								inputmode="numeric"
								autocomplete="off"
								placeholder="000.000.000-00"
								<?php if ( 'optional' !== $cpf_mode ) : ?>
									required aria-required="true"
								<?php endif; ?>>
						</div>
						<p class="ffc-consent-description">
							<?php
							if ( 'audit' === $cpf_mode ) {
								// Audit mode: CPF IS required and the format is validated;
								// what doesn't happen is matching against any allow-list.
								esc_html_e( 'Your CPF is required for traceability and is recorded in this form\'s audit log (encrypted at rest). It is not validated against any allow-list.', 'ffcertificate' );
							} elseif ( 'optional' === $cpf_mode ) {
								esc_html_e( 'Optional. If the form requires a CPF, enter it here. If filled, it will be recorded (encrypted at rest) in the form\'s audit log even when the form does not require it.', 'ffcertificate' );
							} else {
								esc_html_e( 'Enter the CPF authorized to download this CSV. The CPF is encrypted at rest in the form\'s audit log.', 'ffcertificate' );
							}
							?>
						</p>
					</div>
				<?php endif; ?>

				<div class="ffc-no-js-security">
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside render_security_fields().
					echo $security_html;
					?>
				</div>

				<?php
				// `ffc-submit-btn` is the hook `ffc-csv-download.js` reads (#1880).
				Button::render(
					array(
						'label'    => __( 'View form details', 'ffcertificate' ),
						'category' => 'primary',
						'icon'     => 'checkmark',
						'type'     => 'submit',
						'class'    => 'ffc-btn-block ffc-submit-btn',
					)
				);
				?>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ──────────────────────────────────────────────────────────────.
	// Request handling (admin-post.php)
	// ──────────────────────────────────────────────────────────────.

	/**
	 * Process a CSV download request (synchronous fallback for no-JS).
	 *
	 * Exits on success (streams the CSV) or on error (redirects back
	 * with a flash message transient).
	 */
	public function handle_request(): void {
		/*
		 * 1. Rate limit by IP — run BEFORE anything expensive.
		 *
		 * Pre-form_id checks (rate-limit, nonce) are NOT logged into
		 * the per-form audit ring buffer: those rejections happen
		 * before we know which form the request was aimed at, and
		 * overwhelmingly come from scanners / stale tabs anyway. The
		 * audit dashboard cares about CPF / CAPTCHA / hash / quota
		 * outcomes, which all run after we've parsed form_id below.
		 */
		if ( class_exists( RateLimiter::class ) ) {
			$ip         = \FreeFormCertificate\Core\RequestInput::get_user_ip();
			$rate_check = RateLimiter::check_ip_limit( $ip );
			if ( empty( $rate_check['allowed'] ) ) {
				$this->fail_redirect( $rate_check['message'] );
			}
		}
		$rate_error = ReadRateGuard::check( self::RATE_ENDPOINT );
		if ( null !== $rate_error ) {
			$this->fail_redirect( $rate_error->get_error_message() );
		}

		// 2. Nonce.
		if ( ! wp_verify_nonce( RequestInput::get_post_string( '_ffc_pcd_nonce' ), self::NONCE_ACTION ) ) {
			$this->fail_redirect( __( 'Security check failed. Please refresh the page and try again.', 'ffcertificate' ) );
		}

		/*
		 * 3. Parse form_id + hash up front so subsequent failures can
		 * be attributed to the right form's audit log. This is a
		 * read-only POST extraction — no DB access, no auth
		 * implications; captcha still runs as a gate before any heavy
		 * work below.
		 */
		$form_id     = \FreeFormCertificate\Core\RequestInput::get_post_int( 'form_id', 0 );
		$posted_hash = RequestInput::get_post_string( 'hash' );

		/*
		 * 4. Honeypot + CAPTCHA — spent here, on purpose.
		 *
		 * This is the no-JS path: one request that both validates and
		 * streams, so the challenge is consumed by the very request it
		 * authorizes. The AJAX path splits those across two requests and
		 * therefore only peeks on the first — see `ajax_info()`.
		 */
		$security_check = \FreeFormCertificate\Core\SecurityService::validate_security_fields( $_POST, \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV );
		if ( true !== $security_check ) {
			if ( $form_id > 0 ) {
				$this->validator->record_download_log_entry( $form_id, 'captcha', '', 'fail_captcha' );
			}
			$this->fail_redirect( (string) $security_check );
		}

		// 5. Form-id / hash presence.
		if ( $form_id <= 0 || '' === $posted_hash ) {
			$this->fail_redirect( __( 'Please inform both the Form ID and the Access Hash.', 'ffcertificate' ) );
		}

		// 6–9. Business-logic validation (hash mismatch, form ended, quota).
		$error = $this->validate_form_access( $form_id, $posted_hash );
		if ( null !== $error ) {
			$this->validator->record_download_log_entry( $form_id, 'access', '', 'fail_other' );
			$this->fail_redirect( $error );
		}

		// 9b. CPF gate (per-form opt-in, no-op when mode = 'none').
		$cpf_input = RequestInput::get_post_string( 'cpf' );
		$cpf_error = $this->validate_cpf_requirement( $form_id, $cpf_input );
		if ( null !== $cpf_error ) {
			$this->fail_redirect( $cpf_error );
		}

		// 10. The row cap first, then the quota (#2341): a CSV that is
		// refused for its size must not spend a download, and the quota is
		// claimed in one statement, so two requests racing for the last
		// download cannot both get it.
		$exporter = new PublicCsvExporter();
		$rows     = $exporter->rows_within_sync_limit( $form_id, 'publish' );
		if ( null === $rows ) {
			return;
		}
		if ( ! $this->validator->claim_download( $form_id ) ) {
			$this->validator->record_download_log_entry( $form_id, 'access', '', 'fail_other' );
			$this->fail_redirect(
				sprintf(
					/* translators: %d is the configured download limit */
					__( 'The maximum number of downloads (%d) for this form has been reached.', 'ffcertificate' ),
					CsvDownloadValidator::download_limit( $form_id )
				)
			);
		}

		// 10b. Record an explicit delivery row in the audit ring buffer
		// (post-#241). The pre-existing `success` / `audit_pass` /
		// `voluntary` rows are written by the CPF validator and only
		// confirm the CPF gate passed — they're emitted BEFORE the
		// counter increment, and in `none` mode without a volunteered
		// CPF no row is written at all. This `download_delivered` row
		// is the canonical "the operator actually received the file"
		// audit record, and runs in every mode (CPF + anonymous).
		// Captures the CPF digits when provided so the exported audit
		// CSV always identifies who pulled the file.
		$cpf_digits = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) $cpf_input );
		$this->validator->record_download_log_entry(
			$form_id,
			(string) get_post_meta( $form_id, '_ffc_csv_public_cpf_mode', true ),
			$cpf_digits,
			'download_delivered'
		);

		// 10b'. The file carries CPF, e-mail and RF in clear, behind the
		// access hash: the public CSV is the one export that does, so every
		// delivery is a PII-access audit entry (#2341).
		\FreeFormCertificate\Core\PiiExport::log( self::PII_EXPORT_TYPE, $rows, array( 'form_id' => $form_id ) );

		// 10c. Mirror the delivery into the global Activity Log (the
		// ring-buffer above is per-form; this gives a site-wide audit trail).
		\FreeFormCertificate\Core\ActivityLog::log(
			'csv_downloaded',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			array( 'form_id' => $form_id )
		);

		// 11. Stream the CSV. This exits the request.
		$exporter->stream_form_csv( $form_id, 'publish' );
	}

	// ──────────────────────────────────────────────────────────────.
	// AJAX: Form info (intermediate screen).
	// ──────────────────────────────────────────────────────────────.

	/**
	 * Return form metadata for the intermediate preview screen.
	 *
	 * Validates rate-limit, nonce, honeypot/captcha, and hash only
	 * (does NOT require the form to be ended or quota available).
	 */
	public function ajax_info(): void {
		/*
		 * 1. Rate limit.
		 *
		 * See `handle_request()` for why pre-form_id rejections
		 * (rate-limit, nonce) are intentionally not audit-logged.
		 */
		if ( class_exists( RateLimiter::class ) ) {
			$ip         = \FreeFormCertificate\Core\RequestInput::get_user_ip();
			$rate_check = RateLimiter::check_ip_limit( $ip );
			if ( empty( $rate_check['allowed'] ) ) {
				self::log_panel_refusal( 'rate_limit' );
				wp_send_json_error( array( 'message' => $rate_check['message'] ) );
			}
		}
		$rate_error = ReadRateGuard::check( self::RATE_ENDPOINT );
		if ( null !== $rate_error ) {
			self::log_panel_refusal( 'rate_limit' );
			wp_send_json_error( array( 'message' => $rate_error->get_error_message() ), 429 );
		}

		// 2. Nonce.
		if ( ! wp_verify_nonce( RequestInput::get_post_string( '_ffc_pcd_nonce' ), self::NONCE_ACTION ) ) {
			self::log_panel_refusal( 'nonce' );
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'ffcertificate' ) ) );
		}

		/*
		 * 3. Sanitize input up front so subsequent failures (captcha,
		 * hash mismatch, etc.) can be attributed to the right form's
		 * audit log.
		 */
		$form_id     = \FreeFormCertificate\Core\RequestInput::get_post_int( 'form_id', 0 );
		$posted_hash = RequestInput::get_post_string( 'hash' );

		/*
		 * 4. Honeypot + CAPTCHA — checked, deliberately NOT spent.
		 *
		 * This screen is the first leg of a two-request flow: the download
		 * button that follows re-posts this same payload to
		 * `PublicFormsExportSource::authorize_start()`, which is where the
		 * challenge is consumed. Spending it here would reject, one screen
		 * later, the very answer the visitor was just told was correct —
		 * the regression single-use tokens introduced in 6.23.0.
		 */
		$security_check = \FreeFormCertificate\Core\SecurityService::peek_security_fields( $_POST, \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV );
		if ( true !== $security_check ) {
			if ( $form_id > 0 ) {
				$this->validator->record_download_log_entry( $form_id, 'captcha', '', 'fail_captcha' );
			}
			self::log_panel_refusal( 'captcha', $form_id );
			wp_send_json_error( \FreeFormCertificate\Core\SecurityService::with_fresh_challenge( array( 'message' => (string) $security_check ), \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV ) );
		}

		// 5. Form-id / hash presence.
		if ( $form_id <= 0 || '' === $posted_hash ) {
			self::log_panel_refusal( 'missing_fields', $form_id );
			wp_send_json_error( \FreeFormCertificate\Core\SecurityService::with_fresh_challenge( array( 'message' => __( 'Please inform both the Form ID and the Access Hash.', 'ffcertificate' ) ), \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV ) );
		}

		// 6–7. Hash-only validation (form exists, feature enabled, hash matches).
		$error = $this->validate_hash_only( $form_id, $posted_hash );
		if ( null !== $error ) {
			$this->validator->record_download_log_entry( $form_id, 'access', '', 'fail_other' );
			self::log_panel_refusal( 'hash', $form_id );
			wp_send_json_error( \FreeFormCertificate\Core\SecurityService::with_fresh_challenge( array( 'message' => $error ), \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV ) );
		}

		// 7b. CPF gate (per-form opt-in, no-op when mode = 'none').
		$cpf_input = RequestInput::get_post_string( 'cpf' );
		$cpf_error = $this->validate_cpf_requirement( $form_id, $cpf_input );
		if ( null !== $cpf_error ) {
			self::log_panel_refusal( 'cpf', $form_id, $cpf_input );
			wp_send_json_error( \FreeFormCertificate\Core\SecurityService::with_fresh_challenge( array( 'message' => $cpf_error ), \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV ) );
		}

		// The panel is open (#2632): who reached it, under its own item.
		\FreeFormCertificate\Core\ActivityLog::log(
			'public_panel_opened',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			self::panel_log_context( $form_id, $cpf_input )
		);

		$info = $this->form_info_builder->build_form_info( $form_id );
		// The operator actions' own challenge (#2341): each dialog shows it
		// and the action spends it, so it is never the one this screen
		// peeked at, which the download spends.
		$info['action_security'] = \FreeFormCertificate\Core\SecurityService::render_security_fields( \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV_ACTION );
		wp_send_json_success( $info );
	}

	// ──────────────────────────────────────────────────────────────.
	// AJAX: Certificate preview.
	// ──────────────────────────────────────────────────────────────.

	/**
	 * Return certificate template data for public preview.
	 *
	 * Available until the form's collection period ends (#2682): before it
	 * starts and while it runs. After the end only the CSV download remains.
	 */
	public function ajax_cert_preview(): void {
		$rate_error = ReadRateGuard::check( self::RATE_ENDPOINT );
		if ( null !== $rate_error ) {
			wp_send_json_error( array( 'message' => $rate_error->get_error_message() ), 429 );
		}

		if ( ! wp_verify_nonce( RequestInput::get_post_string( '_ffc_pcd_nonce' ), self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'ffcertificate' ) ) );
		}

		$form_id     = \FreeFormCertificate\Core\RequestInput::get_post_int( 'form_id', 0 );
		$posted_hash = RequestInput::get_post_string( 'hash' );

		// The panel's gates, in its order (#2695): the preview posts the
		// panel's own form, so it carries the same challenge and CPF. The
		// challenge is peeked, not spent — the download spends it.
		$security_check = \FreeFormCertificate\Core\SecurityService::peek_security_fields( $_POST, \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV );
		if ( true !== $security_check ) {
			wp_send_json_error( array( 'message' => (string) $security_check ) );
		}

		$error = $this->validate_hash_only( $form_id, $posted_hash );
		if ( null !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		$cpf_error = $this->validate_cpf_requirement( $form_id, RequestInput::get_post_string( 'cpf' ) );
		if ( null !== $cpf_error ) {
			wp_send_json_error( array( 'message' => $cpf_error ) );
		}

		// Available until collection ends, the same moment the info screen's
		// `form_ended` reads.
		$end_ts = Geofence::get_form_end_timestamp( $form_id );
		if ( null !== $end_ts && time() > $end_ts ) {
			wp_send_json_error( array( 'message' => __( 'Certificate preview is only available until the form collection period ends.', 'ffcertificate' ) ) );
		}

		$config = get_post_meta( $form_id, '_ffc_form_config', true );
		$config = is_array( $config ) ? $config : array();
		$fields = get_post_meta( $form_id, '_ffc_form_fields', true );
		$fields = is_array( $fields ) ? $fields : array();

		$field_names = array();
		foreach ( $fields as $field ) {
			if ( ! empty( $field['name'] ) && ! in_array( ( $field['type'] ?? '' ), array( 'info', 'embed' ), true ) ) {
				$field_names[] = array(
					'name'  => sanitize_text_field( $field['name'] ),
					'label' => sanitize_text_field( $field['label'] ?? $field['name'] ),
				);
			}
		}

		// The same page the PDF prints, minus the PDF: the QR code, the
		// background colour and image, and the orientation come from the
		// same places the generator reads them. Samples pass $form_id so the
		// {{schedule}} sample matches the form's Time tab.
		$portrait = ( \FreeFormCertificate\Core\CertificateTemplateLink::form_config( $form_id )['orientation'] ?? '' ) === 'portrait';
		$size     = \FreeFormCertificate\Generators\FormLayoutPreview::page_size( $portrait );
		$samples  = \FreeFormCertificate\Generators\FormLayoutPreview::with_field_labels(
			\FreeFormCertificate\Core\CertificatePreviewSamples::get_map( $form_id ),
			$field_names
		);
		$body     = \FreeFormCertificate\Generators\FormLayoutPreview::body(
			// The referenced template's layout, or the form's own copy (#2581).
			\FreeFormCertificate\Core\HtmlPolicy::kses_layout( (string) ( \FreeFormCertificate\Core\CertificateTemplateLink::form_config( $form_id )['pdf_layout'] ?? '' ) ),
			get_the_title( $form_id ),
			\FreeFormCertificate\Core\FormBackground::url( $form_id ),
			\FreeFormCertificate\Core\FormBackground::color( $form_id ),
			$samples,
			$portrait
		);

		wp_send_json_success(
			array(
				'html'   => $body,
				'width'  => $size['width'],
				'height' => $size['height'],
			)
		);
	}

	/**
	 * Flip the form's scheduled start datetime to "now".
	 *
	 * Reuses the public CSV hash as the credential — only callable
	 * before the form's scheduled start, and only when CSV public is
	 * enabled (otherwise no hash exists). The action is naturally
	 * one-shot via the form's own state machine: once `date_start` is
	 * now/past, subsequent calls return `already_started` and the JS
	 * never even renders the button.
	 *
	 * @since 6.5.6
	 */
	public function ajax_open_early(): void {
		if ( ! wp_verify_nonce( RequestInput::get_post_string( '_ffc_pcd_nonce' ), self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'ffcertificate' ) ), 403 );
		}

		$form_id     = \FreeFormCertificate\Core\RequestInput::get_post_int( 'form_id', 0 );
		$posted_hash = RequestInput::get_post_string( 'hash' );
		$cpf_input   = RequestInput::get_post_string( 'cpf' );

		$audit_meta = array(
			'user_id' => get_current_user_id(),
			'ip'      => RequestInput::get_user_ip(),
			'ua'      => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
		);

		$this->guard_action( $form_id, $posted_hash, $cpf_input );
		$cpf_digits_clean = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) $cpf_input );

		$result = EarlyOpenAction::execute( $form_id, $posted_hash, $audit_meta, $cpf_digits_clean );

		if ( ! $result['ok'] ) {
			// Map the eligibility reason to a localised user-facing
			// message — keeps the EarlyOpenAction service free of UX
			// strings. The map covers EarlyOpenRefusal's closed list of
			// reasons, which PHPStan checks, so it has no fallback (#2169).
			$reason   = $result['reason'];
			$messages = array(
				'unknown_form'        => __( 'Form not found.', 'ffcertificate' ),
				'csv_disabled'        => __( 'Public access is disabled for this form.', 'ffcertificate' ),
				'early_open_disabled' => __( 'Early-start is disabled for this form.', 'ffcertificate' ),
				'bad_hash'            => __( 'Invalid access hash.', 'ffcertificate' ),
				'already_opened'      => __( 'This form has already been opened early once.', 'ffcertificate' ),
				'datetime_disabled'   => __( 'This form does not have a scheduled start time.', 'ffcertificate' ),
				'no_start_date'       => __( 'This form does not have a scheduled start time.', 'ffcertificate' ),
				'not_today'           => __( 'Early-start is only available on the form\'s scheduled start day.', 'ffcertificate' ),
				'already_started'     => __( 'This form has already started.', 'ffcertificate' ),
				'already_ended'       => __( 'This form has already ended.', 'ffcertificate' ),
			);
			$message  = $messages[ $reason ];
			// The guard spent the action's challenge (#2341): the next try
			// needs the fresh one.
			wp_send_json_error(
				\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
					array(
						'reason'  => $reason,
						'message' => $message,
					),
					\FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV_ACTION
				),
				409
			);
		}

		wp_send_json_success(
			array(
				'message'            => __( 'Form is now open.', 'ffcertificate' ),
				'new_start_iso'      => $result['new_start_iso'],
				'original_start_iso' => $result['original_start_iso'],
			)
		);
	}

	/**
	 * AJAX: postpone the form's `time_end` within the same day.
	 *
	 * Mirrors `ajax_open_early()` in shape — nonce + hash gate, full
	 * eligibility re-check via `ExtendEndAction::execute()`, reason
	 * tags mapped to localised messages. Strictly one-shot per form
	 * via `_ffc_csv_public_end_postponed_at`.
	 *
	 * @since 6.5.12
	 */
	public function ajax_extend_end(): void {
		if ( ! wp_verify_nonce( RequestInput::get_post_string( '_ffc_pcd_nonce' ), self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'ffcertificate' ) ), 403 );
		}

		$form_id      = \FreeFormCertificate\Core\RequestInput::get_post_int( 'form_id', 0 );
		$posted_hash  = RequestInput::get_post_string( 'hash' );
		$new_time_end = RequestInput::get_post_string( 'new_time_end' );
		$cpf_input    = RequestInput::get_post_string( 'cpf' );

		$audit_meta = array(
			'user_id' => get_current_user_id(),
			'ip'      => RequestInput::get_user_ip(),
			'ua'      => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
		);

		$this->guard_action( $form_id, $posted_hash, $cpf_input );
		$cpf_digits_clean = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) $cpf_input );

		$result = ExtendEndAction::execute( $form_id, $posted_hash, $new_time_end, $audit_meta, $cpf_digits_clean );

		if ( ! $result['ok'] ) {
			$reason   = $result['reason'];
			$messages = array(
				'unknown_form'        => __( 'Form not found.', 'ffcertificate' ),
				'csv_disabled'        => __( 'Public access is disabled for this form.', 'ffcertificate' ),
				'bad_hash'            => __( 'Invalid access hash.', 'ffcertificate' ),
				'extend_end_disabled' => __( 'Postponing the close is disabled for this form.', 'ffcertificate' ),
				'datetime_disabled'   => __( 'This form does not have a scheduled window.', 'ffcertificate' ),
				'no_end_date'         => __( 'This form does not have a scheduled close.', 'ffcertificate' ),
				'not_today'           => __( 'You can only postpone the close on the form\'s scheduled close day.', 'ffcertificate' ),
				'not_started_yet'     => __( 'The form has not started yet — wait until it opens before postponing the close.', 'ffcertificate' ),
				'already_ended'       => __( 'This form has already ended.', 'ffcertificate' ),
				'already_postponed'   => __( 'This form\'s close has already been postponed once.', 'ffcertificate' ),
				'last_minute'         => __( 'The form already closes at 23:59, the last minute of the day.', 'ffcertificate' ),
				'bad_time_format'     => __( 'Please pick a valid time (HH:MM).', 'ffcertificate' ),
				'not_extending'       => __( 'The new close time must be later than the current one.', 'ffcertificate' ),
				'past_now'            => __( 'The new close time must be in the future.', 'ffcertificate' ),
				'out_of_day'          => __( 'The new close time must stay within the same day.', 'ffcertificate' ),
			);
			$message  = $messages[ $reason ];
			// The guard spent the action's challenge (#2341): the next try
			// needs the fresh one.
			wp_send_json_error(
				\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
					array(
						'reason'  => $reason,
						'message' => $message,
					),
					\FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV_ACTION
				),
				409
			);
		}

		wp_send_json_success(
			array(
				'message'          => __( 'Close time postponed.', 'ffcertificate' ),
				'new_end_iso'      => $result['new_end_iso'],
				'original_end_iso' => $result['original_end_iso'],
			)
		);
	}

	/**
	 * AJAX: stage a per-submission schedule exception (#366 Sprint 4).
	 *
	 * Hand-off shape: posts `form_id`, `hash`, `cpf`, `start_override`,
	 * `end_override` (last two may be empty to mean "leave at baseline").
	 * On success returns `{ token, form_url }` — the JS layer then opens
	 * the form URL in a new tab (user-gesture preserved) where Sprint 5
	 * reads the cookie + embeds the token in the form body.
	 */
	public function ajax_schedule_exception(): void {
		if ( ! wp_verify_nonce( RequestInput::get_post_string( '_ffc_pcd_nonce' ), self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'ffcertificate' ) ), 403 );
		}

		$form_id        = \FreeFormCertificate\Core\RequestInput::get_post_int( 'form_id', 0 );
		$posted_hash    = RequestInput::get_post_string( 'hash' );
		$start_override = RequestInput::get_post_string( 'start_override' );
		$end_override   = RequestInput::get_post_string( 'end_override' );
		$cpf_input      = RequestInput::get_post_string( 'cpf' );

		$this->guard_action( $form_id, $posted_hash, $cpf_input );
		$cpf_digits_clean = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) $cpf_input );

		$result = ScheduleExceptionAction::execute( $form_id, $posted_hash, $start_override, $end_override, $cpf_digits_clean );

		if ( ! $result['ok'] ) {
			$reason   = $result['reason'];
			$messages = array(
				'unknown_form'                => __( 'Form not found.', 'ffcertificate' ),
				'csv_disabled'                => __( 'Public access is disabled for this form.', 'ffcertificate' ),
				'bad_hash'                    => __( 'Invalid access hash.', 'ffcertificate' ),
				'schedule_exception_disabled' => __( 'Schedule exceptions are disabled for this form.', 'ffcertificate' ),
				'datetime_disabled'           => __( 'This form does not have a scheduled window.', 'ffcertificate' ),
				'no_window'                   => __( 'This form does not have a scheduled start or end.', 'ffcertificate' ),
				'not_started_yet'             => __( 'The form has not started yet.', 'ffcertificate' ),
				'already_ended'               => __( 'This form has already ended.', 'ffcertificate' ),
				'bad_time_format'             => __( 'Please pick valid times (HH:MM).', 'ffcertificate' ),
				'range_inverted'              => __( 'The start time must be earlier than the end time.', 'ffcertificate' ),
				'out_of_window'               => __( 'The override range must stay within the form\'s open window.', 'ffcertificate' ),
				'no_change'                   => __( 'The override is identical to the baseline — nothing to do.', 'ffcertificate' ),
			);
			$message  = $messages[ $reason ];
			// The guard spent the action's challenge (#2341): the next try
			// needs the fresh one.
			wp_send_json_error(
				\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
					array(
						'reason'  => $reason,
						'message' => $message,
					),
					\FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV_ACTION
				),
				409
			);
		}

		// The dialog stays on screen, so the next action takes a fresh
		// challenge from this answer (#2341).
		wp_send_json_success(
			\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
				array(
					'message'  => __( 'Schedule exception staged. Open the participant form in the next tab.', 'ffcertificate' ),
					'token'    => $result['token'],
					'form_url' => $result['form_url'],
				),
				\FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV_ACTION
			)
		);
	}

	/**
	 * Record a refused panel request in the activity log (#2632), under the
	 * "public CSV panel refused" item, which is off by default.
	 *
	 * The posted hash is never recorded; a typed CPF only masked.
	 *
	 * @param string $reason    Reason code: rate_limit, nonce, captcha, missing_fields, hash or cpf.
	 * @param int    $form_id   Form the request named, 0 when unknown.
	 * @param string $cpf_input CPF as typed, '' when none.
	 * @return void
	 */
	private static function log_panel_refusal( string $reason, int $form_id = 0, string $cpf_input = '' ): void {
		if ( 0 === $form_id ) {
			$form_id = max( 0, RequestInput::get_post_int( 'form_id', 0 ) );
		}
		\FreeFormCertificate\Core\ActivityLog::log(
			'public_panel_access_failed',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_WARNING,
			array( 'reason' => $reason ) + self::panel_log_context( $form_id, $cpf_input )
		);
	}

	/**
	 * The details of a panel entry: the form and, when one was typed, the
	 * CPF masked.
	 *
	 * @param int    $form_id   Form post ID, 0 when unknown.
	 * @param string $cpf_input CPF as typed.
	 * @return array<string, int|string>
	 */
	private static function panel_log_context( int $form_id, string $cpf_input ): array {
		$context = array( 'form_id' => $form_id );
		$digits  = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( $cpf_input );
		if ( '' !== $digits ) {
			$context['operator_cpf_masked'] = \FreeFormCertificate\Core\DocumentFormatter::mask( \FreeFormCertificate\Core\DocumentFormatter::MASK_CPF, $digits );
		}
		return $context;
	}

	/**
	 * The checks every public CSV action runs before its own, in this order
	 * (#2241): the address's rate limits, the action's challenge (#2341), the
	 * form's access hash, then the CPF. The challenge is spent here, so every
	 * refusal after it carries a fresh one for the dialog.
	 *
	 * The CPF answer says whether a CPF is authorised on the form, so a caller
	 * without the hash must never reach it: the three actions used to check
	 * the CPF first, which let anyone holding a page nonce probe CPFs against
	 * a form, unthrottled. A CPF that passes writes no row, because each
	 * action writes its own; a CPF that fails is recorded (#2341).
	 *
	 * @param int    $form_id     Form ID.
	 * @param string $posted_hash Access hash.
	 * @param string $cpf_input   CPF as typed.
	 */
	private function guard_action( int $form_id, string $posted_hash, string $cpf_input ): void {
		if ( class_exists( RateLimiter::class ) ) {
			$rate_check = RateLimiter::check_ip_limit( RequestInput::get_user_ip() );
			if ( empty( $rate_check['allowed'] ) ) {
				wp_send_json_error( array( 'message' => $rate_check['message'] ), 429 );
			}
		}
		$rate_error = ReadRateGuard::check( self::RATE_ENDPOINT_ACTIONS );
		if ( null !== $rate_error ) {
			wp_send_json_error( array( 'message' => $rate_error->get_error_message() ), 429 );
		}

		$context        = \FreeFormCertificate\Core\Captcha\CaptchaContext::PUBLIC_CSV_ACTION;
		$security_check = \FreeFormCertificate\Core\SecurityService::validate_security_fields( $_POST, $context ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the page nonce is checked by each action before it calls this guard.
		if ( true !== $security_check ) {
			wp_send_json_error( \FreeFormCertificate\Core\SecurityService::with_fresh_challenge( array( 'message' => (string) $security_check ), $context ), 403 );
		}

		$hash_error = $this->validator->validate_hash_only( $form_id, $posted_hash );
		if ( null !== $hash_error ) {
			wp_send_json_error( \FreeFormCertificate\Core\SecurityService::with_fresh_challenge( array( 'message' => $hash_error ), $context ), 403 );
		}

		$cpf_error = $this->validator->validate_cpf_requirement( $form_id, $cpf_input, true );
		if ( null !== $cpf_error ) {
			wp_send_json_error( \FreeFormCertificate\Core\SecurityService::with_fresh_challenge( array( 'message' => $cpf_error ), $context ), 403 );
		}
	}

	// ──────────────────────────────────────────────────────────────.
	// Shared validation forwarders (delegating to CsvDownloadValidator).
	// ──────────────────────────────────────────────────────────────.

	/**
	 * Validate form access for CSV download (steps 5–9).
	 *
	 * Thin forwarder to {@see CsvDownloadValidator::validate_form_access()}.
	 * Kept on the facade because {@see PublicCsvExporter} and unit tests
	 * call it through a `new PublicCsvDownload()` handle.
	 *
	 * @param int    $form_id     Sanitized form ID.
	 * @param string $posted_hash Sanitized access hash.
	 * @return string|null Error message on failure, null on success.
	 */
	public function validate_form_access( int $form_id, string $posted_hash ): ?string {
		return $this->validator->validate_form_access( $form_id, $posted_hash );
	}

	/**
	 * Validate only steps 5–7 (form exists, feature enabled, hash match).
	 *
	 * Thin forwarder to {@see CsvDownloadValidator::validate_hash_only()}.
	 *
	 * @param int    $form_id     Sanitized form ID.
	 * @param string $posted_hash Sanitized access hash.
	 * @return string|null Error message on failure, null on success.
	 */
	public function validate_hash_only( int $form_id, string $posted_hash ): ?string {
		return $this->validator->validate_hash_only( $form_id, $posted_hash );
	}

	/**
	 * Apply the per-form CPF gate.
	 *
	 * Thin forwarder to {@see CsvDownloadValidator::validate_cpf_requirement()}.
	 *
	 * @param int    $form_id   Form post ID.
	 * @param string $cpf_input Raw CPF as posted by the user.
	 * @return string|null Error message on block, null when allowed.
	 */
	public function validate_cpf_requirement( int $form_id, string $cpf_input ): ?string {
		return $this->validator->validate_cpf_requirement( $form_id, $cpf_input );
	}

	// ──────────────────────────────────────────────────────────────.
	// Audit log export.
	// ──────────────────────────────────────────────────────────────.

	/**
	 * Admin-post handler for the audit-log CSV export. Streams
	 * `_ffc_csv_public_download_log` for a single form as a CSV download
	 * with CPFs decrypted on the fly via {@see Encryption::decrypt}.
	 *
	 * Auth: nonce + user must satisfy {@see Capabilities::current_user_can_admin_or}
	 * with `ffc_manage_settings` AND have `edit_post` on the target form.
	 *
	 * @param \FreeFormCertificate\Core\SyncCsvExport|null $exporter Sync export driver; defaults to the live HTTP download (injected in tests).
	 * @return void Streams CSV and exits; never returns on success.
	 */
	public function handle_export_log_request( ?\FreeFormCertificate\Core\SyncCsvExport $exporter = null ): void {
		$form_id = RequestInput::get_get_int( 'form_id' );

		// The nonce + form + capability gate, the column layout and the
		// decrypting row generator live in the source; the download lifecycle
		// lives in the driver. The `$exporter` param is kept for test injection.
		$exporter = $exporter ?? new \FreeFormCertificate\Core\SyncCsvExport();
		$exporter->handle( new \FreeFormCertificate\Frontend\Csv\CsvDownloadLogExportSource( $form_id ) );
	}

	/**
	 * Public read-only count + URL builder for the metabox button.
	 *
	 * Returns three operator-facing buckets (6.5.13):
	 *
	 *   - `access_success` — captcha + CPF gate both passed (i.e. the
	 *     visitor reached the info / preview screen successfully).
	 *     Computed from the `success` / `audit_pass` / `voluntary` rows
	 *     emitted by `CsvDownloadValidator::validate_cpf_requirement()`;
	 *     by construction those rows imply captcha already passed,
	 *     since captcha runs as an earlier gate.
	 *   - `download_success` — count of CSV files actually delivered
	 *     by `handle_request()`. Sourced from the long-lived
	 *     `_ffc_csv_public_count` counter rather than from the audit
	 *     ring buffer (which only keeps the most recent
	 *     DOWNLOAD_LOG_MAX rows). A single counter survives log
	 *     rotation and never under-counts after the buffer fills.
	 *   - `failed_access` — every `fail_*` row in the ring buffer
	 *     (`fail_missing`, `fail_format`, `fail_match`,
	 *     `fail_unknown_mode`, `fail_captcha`, `fail_other`). Unknown
	 *     future tags fall through to this bucket so a silent
	 *     "success" inflation is impossible.
	 *
	 * The legacy `success` / `fail` keys were removed in 6.17.0 (#730) after
	 * their deprecation window closed — use `access_success` /
	 * `download_success` / `failed_access` instead. `count` stays (the
	 * metabox reads it).
	 *
	 * @param int $form_id Form ID.
	 * @return array{count: int, access_success: int, download_success: int, failed_access: int, full: bool, url: string|null}
	 */
	public static function get_audit_log_summary( int $form_id ): array {
		// Thin public delegator. The implementation lives in
		// {@see CsvDownloadAuditLog::get_summary()} (#589 phase-2,
		// Sprint E3). This method stays put because it is a public API
		// contract (consumed by the form-editor metabox + pinned by
		// PublicCsvDownloadTest); the returned array shape — including the
		// legacy count/success/fail keys — is unchanged.
		return CsvDownloadAuditLog::get_summary( $form_id );
	}

	// ──────────────────────────────────────────────────────────────.
	// Flash messages (transient keyed by IP hash)
	// ──────────────────────────────────────────────────────────────.

	/**
	 * Redirect back to the referring page after saving a flash message.
	 *
	 * Thin wrapper around {@see CsvDownloadFlash::fail_redirect()}.
	 *
	 * @param string $message User-facing error message.
	 * @return never
	 */
	private function fail_redirect( string $message ): void {
		$this->flash->fail_redirect( $message );
	}

	/**
	 * Pull and clear the current visitor's flash message, if any.
	 *
	 * Thin wrapper around {@see CsvDownloadFlash::get_flash_message()}.
	 *
	 * @return array{type: string, message: string}|null
	 */
	private function get_flash_message(): ?array {
		return $this->flash->get_flash_message();
	}
}
