<?php
/**
 * Audience Admin Terminals
 *
 * The Terminals screen (#2748): the check-in terminals, how they are doing,
 * and the actions that change or end one.
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\AdminUI;
use FreeFormCertificate\Core\AppDevice;
use FreeFormCertificate\Core\Capabilities;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\Notice;
use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Terminals: the stat cards, the list and the event editor.
 *
 * An operator sees the terminals they paired; an administrator sees every
 * one, as in the app. Every action is a POST to the screen itself, checked
 * against the nonce and {@see AudienceTerminalPairing::CAP}, and answered by
 * a redirect that names the result, so a reload never repeats it.
 *
 * @phpstan-import-type TerminalRow from AudienceTerminalReader
 */
class AudienceAdminTerminals {

	/**
	 * The screen's slug, after the menu prefix.
	 */
	public const SLUG_SUFFIX = '-terminals';

	/**
	 * The nonce action every form carries.
	 */
	public const NONCE = 'ffc_terminals_admin';

	/**
	 * A terminal heard from within this many seconds is online. It asks for
	 * its schedule every 30 seconds while it has a connection.
	 */
	public const ONLINE_SECONDS = 120;

	/**
	 * How long an ended terminal stays on the list, in days.
	 */
	public const KEEP_DAYS = 7;

	public const STATE_ONLINE  = 'online';
	public const STATE_OFFLINE = 'offline';
	public const STATE_EXPIRED = 'expired';
	public const STATE_REVOKED = 'revoked';

	/**
	 * Menu slug prefix.
	 *
	 * @var string
	 */
	private string $menu_slug;



	/**
	 * Constructor.
	 *
	 * @param string $menu_slug Menu slug prefix.
	 */
	public function __construct( string $menu_slug ) {
		$this->menu_slug = $menu_slug;
	}

	/**
	 * The screen's address.
	 *
	 * @param array<string, string|int> $args Extra query arguments.
	 * @return string
	 */
	public function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $this->menu_slug . self::SLUG_SUFFIX ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Run a posted action, or turn a result code into a notice. Called on
	 * every `ffc-scheduling*` screen by the coordinator, so it acts only on
	 * its own.
	 *
	 * @return void
	 */
	public function handle_actions(): void {
		if ( RequestInput::get_get_string( 'page' ) !== $this->menu_slug . self::SLUG_SUFFIX ) {
			return;
		}
		if ( ! Capabilities::current_user_can_admin_or( AudienceTerminalPairing::CAP ) ) {
			return;
		}

		$message = RequestInput::get_get_string( 'message' );
		if ( '' !== $message ) {
			$this->notice( $message );
		}

		if ( 'terminals_admin' !== RequestInput::get_post_string( 'ffc_action' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( RequestInput::get_post_string( 'ffc_terminals_nonce' ), self::NONCE ) ) {
			wp_die( esc_html__( 'This page has expired. Reload it and try again.', 'ffcertificate' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; sanitize_targets() keeps only well-formed target keys.
		$bookings = isset( $_POST['bookings'] ) && is_array( $_POST['bookings'] ) ? AudienceTerminalRestController::sanitize_targets( wp_unslash( $_POST['bookings'] ) ) : array();

		$result = $this->run(
			RequestInput::get_post_string( 'op' ),
			RequestInput::get_post_int( 'terminal' ),
			$bookings,
			get_current_user_id(),
			current_user_can( 'manage_options' ),
			time()
		);

		$args = array( 'message' => $result['code'] );
		if ( '' !== $result['error'] ) {
			$args['error'] = $result['error'];
		}
		if ( 'events_failed' === $result['code'] ) {
			$args['edit'] = RequestInput::get_post_int( 'terminal' );
		}
		wp_safe_redirect( $this->url( $args ) );
		exit;
	}

	/**
	 * Carry out one action.
	 *
	 * @param string $op       `events` or `end`.
	 * @param int    $id       Terminal id.
	 * @param array  $bookings The target keys, for `events`.
	 * @param int    $by       Who acts.
	 * @param bool   $any      Whether they may act on a terminal someone else paired.
	 * @param int    $now      Unix time.
	 * @phpstan-param list<int|string> $bookings
	 * @return array{code: string, error: string} The result code the redirect names, and the refusal's own code.
	 */
	public function run( string $op, int $id, array $bookings, int $by, bool $any, int $now ): array {
		if ( 'end' === $op ) {
			$result = AudienceTerminalPairing::revoke( $id, $by, $any, $now );
			return is_wp_error( $result )
				? array(
					'code'  => 'stale',
					'error' => '',
				)
				: array(
					'code'  => 'ended',
					'error' => '',
				);
		}
		if ( 'events' === $op ) {
			$result = AudienceTerminalPairing::update_bookings( $id, $bookings, $by, $any, $now );
			return is_wp_error( $result )
				? array(
					'code'  => 'events_failed',
					'error' => (string) $result->get_error_code(),
				)
				: array(
					'code'  => 'events_saved',
					'error' => '',
				);
		}
		return array(
			'code'  => 'unknown',
			'error' => '',
		);
	}

	/**
	 * Queue the notice a result code stands for.
	 *
	 * @param string $code Result code.
	 * @return void
	 */
	private function notice( string $code ): void {
		$errors   = self::error_messages();
		$error    = RequestInput::get_get_string( 'error' );
		$messages = array(
			'ended'         => array( 'success', __( 'Terminal ended. It stops checking people in at once.', 'ffcertificate' ) ),
			'events_saved'  => array( 'success', __( 'Events saved. The terminal picks them up within a minute.', 'ffcertificate' ) ),
			'events_failed' => array( 'error', $errors[ $error ] ?? __( 'The events could not be saved. Try again.', 'ffcertificate' ) ),
			'stale'         => array( 'warning', __( 'Nothing changed: this terminal had already ended.', 'ffcertificate' ) ),
		);
		if ( isset( $messages[ $code ] ) ) {
			add_settings_error( 'ffc_terminals', 'ffc_terminals_' . $code, $messages[ $code ][1], $messages[ $code ][0] );
		}
	}

	/**
	 * What a refused event change says, by the refusal's code. The overlap
	 * refusal names both events, which a redirect cannot carry, so it says
	 * what to do instead.
	 *
	 * @return array<string, string>
	 */
	private static function error_messages(): array {
		return array(
			'ffc_terminal_no_bookings'   => __( 'Choose at least one event for the terminal.', 'ffcertificate' ),
			/* translators: %d: maximum number of events */
			'ffc_terminal_too_many'      => sprintf( __( 'A terminal holds at most %d events.', 'ffcertificate' ), AudienceTerminalPairing::MAX_BOOKINGS ),
			/* translators: %d: number of days */
			'ffc_terminal_booking'       => sprintf( __( 'Every event must be active and end within the next %d days.', 'ffcertificate' ), AudienceTerminalPairing::DAYS_AHEAD ),
			'ffc_terminal_overlap'       => __( 'Two of these events have check-in windows that cross. A terminal checks in one event at a time: put them on different terminals.', 'ffcertificate' ),
			'ffc_terminal_booking_limit' => __( 'One of these events already has as many terminals as it may. End one before adding it here.', 'ffcertificate' ),
			'ffc_terminal_missing'       => __( 'There is no such terminal.', 'ffcertificate' ),
			'ffc_terminal_path_off'      => __( 'One of these events does not take check-in at a terminal. Turn the terminal path on in its Check-in tab, or leave it out.', 'ffcertificate' ),
		);
	}

	/**
	 * Draw the screen.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! Capabilities::current_user_can_admin_or( AudienceTerminalPairing::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage check-in terminals.', 'ffcertificate' ), '', array( 'response' => 403 ) );
		}

		$now       = time();
		$all       = current_user_can( 'manage_options' );
		$terminals = self::visible( AudienceTerminalReader::recent_terminals( $now - self::KEEP_DAYS * DAY_IN_SECONDS ), $all ? null : get_current_user_id() );
		$edit      = RequestInput::get_get_int( 'edit' );

		$editing = null;
		foreach ( $terminals as $terminal ) {
			if ( $terminal['id'] === $edit && in_array( self::state( $terminal, $now ), array( self::STATE_ONLINE, self::STATE_OFFLINE ), true ) ) {
				$editing = $terminal;
			}
		}

		echo '<div class="wrap ffc-admin-page ffc-page-scheduling-terminals ffc-boxed">';
		echo '<div class="ffc-terminals-head"><h1>' . esc_html__( 'Presence terminals', 'ffcertificate' ) . '</h1></div>';
		\FreeFormCertificate\Core\AdminNotice::settings_errors( 'ffc_terminals' );

		if ( null !== $editing ) {
			$this->render_editor( $editing, $now );
		} else {
			$this->render_stats( $terminals, $now );
			echo self::site_pwa_notice( $now ) . self::reuse_notices( $terminals ) . self::network_notices( $terminals, $now ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes every part.
			echo '<div class="ffc-terminals-layout">';
			$this->render_list( $terminals, $all, $now );
			$this->render_install();
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * How to install the terminal on a tablet (#2813): the install page's
	 * address as a QR code the tablet's camera reads, the address itself,
	 * Copy and Open.
	 *
	 * @return void
	 */
	private function render_install(): void {
		$url = AudienceTerminalPage::shown_install_url();
		$svg = \FreeFormCertificate\Generators\QrSvgRenderer::render( $url, \FreeFormCertificate\Generators\QrDesign::plain(), 'M', 2, 180 );

		echo '<aside class="card ffc-terminals-install">';
		echo '<h2 class="ffc-icon-download">' . esc_html__( 'Install on a tablet', 'ffcertificate' ) . '</h2>';
		echo '<p>' . esc_html__( 'Point the tablet\'s camera at the code, or open the address on it. The page shows the install button or the iPad steps.', 'ffcertificate' ) . '</p>';
		echo '<div class="ffc-terminals-install-qr" role="img" aria-label="' . esc_attr__( 'QR code of the install page\'s address', 'ffcertificate' ) . '">' . $svg . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- QrSvgRenderer builds the SVG from module coordinates and literals.
		echo '<label for="ffc-terminals-install-url">' . esc_html__( 'Address', 'ffcertificate' ) . '</label>';
		echo '<input type="text" id="ffc-terminals-install-url" class="large-text" readonly value="' . esc_url( $url ) . '">';
		echo '<p class="ffc-terminals-install-actions">';
		AdminUI::render_button(
			array(
				'label'    => __( 'Copy address', 'ffcertificate' ),
				'category' => 'neutral',
				'icon'     => 'copy',
				'class'    => 'ffc-copy-link',
				'attrs'    => array( 'data-ffc-copy-target' => '#ffc-terminals-install-url' ),
			)
		);
		AdminUI::render_button(
			array(
				'label'    => __( 'Open', 'ffcertificate' ),
				'category' => 'neutral',
				'icon'     => 'external',
				'href'     => $url,
				'attrs'    => array(
					'target' => '_blank',
					'rel'    => 'noopener',
				),
			)
		);
		echo '</p>';
		echo '<p>' . esc_html__( 'Once installed, the terminal opens straight on "This terminal is not paired": tap its lock and show your Operator QR to pair it.', 'ffcertificate' ) . '</p>';
		echo '</aside>';
	}

	/**
	 * The terminals one person may see: all of them, or those they paired.
	 *
	 * @param array    $terminals Terminal rows.
	 * @param int|null $user_id   Who is looking, or null for an administrator.
	 * @phpstan-param list<TerminalRow> $terminals
	 * @return list<TerminalRow>
	 */
	public static function visible( array $terminals, ?int $user_id ): array {
		if ( null === $user_id ) {
			return $terminals;
		}
		return array_values( array_filter( $terminals, static fn( array $t ): bool => $t['paired_by'] === $user_id ) );
	}

	/**
	 * A terminal's state.
	 *
	 * @param array $terminal Terminal row.
	 * @param int   $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return string One of the `STATE_*` constants.
	 */
	public static function state( array $terminal, int $now ): string {
		if ( null !== $terminal['revoked_at'] ) {
			return self::STATE_REVOKED;
		}
		if ( $terminal['expires_at'] <= $now ) {
			return self::STATE_EXPIRED;
		}
		return null !== $terminal['last_seen_at'] && $now - $terminal['last_seen_at'] <= self::ONLINE_SECONDS ? self::STATE_ONLINE : self::STATE_OFFLINE;
	}

	/**
	 * A state in words.
	 *
	 * @param string $state One of the `STATE_*` constants.
	 * @return string
	 */
	public static function state_label( string $state ): string {
		$labels = array(
			self::STATE_ONLINE  => __( 'Online', 'ffcertificate' ),
			self::STATE_OFFLINE => __( 'Offline', 'ffcertificate' ),
			self::STATE_EXPIRED => __( 'Ended automatically', 'ffcertificate' ),
			self::STATE_REVOKED => __( 'Ended by hand', 'ffcertificate' ),
		);
		return $labels[ $state ] ?? $state;
	}

	/**
	 * The stat cards.
	 *
	 * @param array $terminals Terminal rows.
	 * @param int   $now       Unix time.
	 * @phpstan-param list<TerminalRow> $terminals
	 * @return void
	 */
	private function render_stats( array $terminals, int $now ): void {
		$counts = array(
			self::STATE_ONLINE  => 0,
			self::STATE_OFFLINE => 0,
		);
		$queued = 0;
		foreach ( $terminals as $terminal ) {
			$state = self::state( $terminal, $now );
			if ( isset( $counts[ $state ] ) ) {
				++$counts[ $state ];
				$queued += $terminal['queued'];
			}
		}
		$today = (string) wp_date( 'Y-m-d', $now );

		echo '<div class="ffc-stats">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- get_stat_card() escapes every value.
		echo AdminUI::get_stat_card(
			array(
				'label' => __( 'Online', 'ffcertificate' ),
				'value' => $counts[ self::STATE_ONLINE ],
				'icon'  => 'monitor',
			)
		);
		echo AdminUI::get_stat_card(
			array(
				'label' => __( 'Offline', 'ffcertificate' ),
				'value' => $counts[ self::STATE_OFFLINE ],
				'icon'  => 'cloud',
				// Amber, as in the mockup: a terminal that stopped calling in
				// may still hold readings (#2782).
				'tone'  => 'warning',
			)
		);
		echo AdminUI::get_stat_card(
			array(
				'label' => __( 'Readings today', 'ffcertificate' ),
				'value' => AudienceAttendanceReader::count_by_method_on( AudienceAttendanceWriter::METHOD_TERMINAL, $today ),
				'icon'  => 'user-check',
			)
		);
		echo AdminUI::get_stat_card(
			array(
				'label' => __( 'In the queue (not sent)', 'ffcertificate' ),
				'value' => $queued,
				'icon'  => 'sync',
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	/**
	 * The terminals table.
	 *
	 * @param array $terminals Terminal rows.
	 * @param bool  $all       Whether the list holds every terminal.
	 * @param int   $now       Unix time.
	 * @phpstan-param list<TerminalRow> $terminals
	 * @return void
	 */
	private function render_list( array $terminals, bool $all, int $now ): void {
		echo '<div class="card ffc-terminals-list">';
		if ( array() === $terminals ) {
			echo '<p>' . esc_html(
				$all
					? __( 'No terminal is paired on the site.', 'ffcertificate' )
					: __( 'You have not paired a terminal.', 'ffcertificate' )
			) . '</p></div>';
			return;
		}

		echo '<div class="ffc-terminals-scroll"><table class="widefat striped ffc-terminals-table"><thead><tr>';
		foreach ( array(
			__( 'Terminal', 'ffcertificate' ),
			__( 'Queue', 'ffcertificate' ),
			__( 'Current event', 'ffcertificate' ),
			__( 'Paired by', 'ffcertificate' ),
			__( 'Seen', 'ffcertificate' ),
			__( 'Readings', 'ffcertificate' ),
			__( 'State', 'ffcertificate' ),
			__( 'Actions', 'ffcertificate' ),
		) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$held = array();
		foreach ( $terminals as $terminal ) {
			$state  = self::state( $terminal, $now );
			$active = in_array( $state, array( self::STATE_ONLINE, self::STATE_OFFLINE ), true );
			$queue  = $terminal['targets'];
			if ( $active && '' !== $terminal['location_id'] ) {
				// What the place holds now (#2900), not what the terminal
				// last took from it: it follows the place when it connects.
				$held[ $terminal['location_id'] ] ??= AudienceTerminalLocation::items( $terminal['location_id'], $now, $terminal['targets'] );
				$queue                              = $held[ $terminal['location_id'] ];
			}
			echo '<tr>';
			/* translators: %d: terminal id */
			echo '<td>' . esc_html( '' !== $terminal['label'] ? $terminal['label'] : sprintf( __( 'Terminal %d', 'ffcertificate' ), $terminal['id'] ) ) . '</td>';
			echo '<td>' . esc_html( self::queue_label( $queue, $terminal['location_id'] ) );
			// A terminal paired to a place follows it; its queue is not edited (#2900).
			if ( $active && '' === $terminal['location_id'] ) {
				echo '<br><a href="' . esc_url( $this->url( array( 'edit' => $terminal['id'] ) ) ) . '">' . esc_html__( 'Edit queue', 'ffcertificate' ) . '</a>';
			}
			echo '</td>';
			echo '<td>' . esc_html( $active ? self::current_event( $terminal, $now ) : '—' ) . '</td>';
			echo '<td>' . esc_html( null === $terminal['paired_by'] ? '—' : AudienceAdminPresence::user_label( $terminal['paired_by'] ) . ' · ' . self::moment( $terminal['paired_at'], $now ) ) . '</td>';
			echo '<td>' . esc_html( self::seen( $terminal['last_seen_at'], $now ) ) . '</td>';
			echo '<td>' . esc_html( (string) $terminal['readings'] );
			// A revoked terminal still sends its queue (#2802), so what it
			// holds stays worth showing until it does.
			if ( ( $active || null !== $terminal['revoked_at'] ) && $terminal['queued'] > 0 ) {
				/* translators: %d: number of readings waiting to be sent */
				echo ' · <strong>' . esc_html( sprintf( _n( '%d in the queue', '%d in the queue', $terminal['queued'], 'ffcertificate' ), $terminal['queued'] ) ) . '</strong>';
			}
			if ( $terminal['refused_after_revocation'] > 0 ) {
				/* translators: %d: number of readings refused because the terminal took them after it was revoked */
				echo '<br>' . esc_html( sprintf( _n( '%d refused after revocation', '%d refused after revocation', $terminal['refused_after_revocation'], 'ffcertificate' ), $terminal['refused_after_revocation'] ) );
			}
			echo '</td>';
			echo '<td><span class="ffc-terminal-state ffc-terminal-state-' . esc_attr( $state ) . '">' . esc_html( self::state_text( $terminal, $state ) ) . '</span></td>';
			echo '<td><div class="ffc-terminals-actions">';
			if ( $active ) {
				$this->action_form( 'end', $terminal['id'], __( 'Revoke', 'ffcertificate' ), 'danger', 'cross', __( 'Revoke this terminal? It stops checking people in the next time it connects, and pairing it again needs a new code.', 'ffcertificate' ) );
			} else {
				echo '—';
			}
			echo '</div></td></tr>';
		}
		echo '</tbody></table></div></div>';
		echo '<p class="ffc-terminals-note ffc-icon-info">' . esc_html(
			$all
				/* translators: %d: number of days */
				? sprintf( __( 'Every active terminal on the site, and those that ended in the last %d days. Revoking takes effect the next time the terminal connects.', 'ffcertificate' ), self::KEEP_DAYS )
				/* translators: %d: number of days */
				: sprintf( __( 'The active terminals you paired, and those that ended in the last %d days. Revoking takes effect the next time the terminal connects.', 'ffcertificate' ), self::KEEP_DAYS )
		) . ' ' . esc_html__( 'Readings it took offline before the revocation are still recorded when it connects; later ones are refused, counted here and written to the activity log.', 'ffcertificate' ) . '</p>';
	}

	/**
	 * What a terminal's queue holds, as the mockup words it (#2782): "One
	 * event", or "3 events", with the place when every event is at the same
	 * one.
	 *
	 * A terminal paired to a GPS location says which, and how much the
	 * location holds now, since its queue follows the location (#2900).
	 *
	 * @param array  $bookings    Target keys ({@see \FreeFormCertificate\Core\TerminalTargetKey}).
	 * @param string $location_id GPS location the terminal follows, or ''.
	 * @phpstan-param list<int|string> $bookings
	 * @return string
	 */
	public static function queue_label( array $bookings, string $location_id = '' ): string {
		$count = count( $bookings );
		/* translators: %d: number of events */
		$label = 1 === $count ? __( 'One event', 'ffcertificate' ) : sprintf( _n( '%d event', '%d events', $count, 'ffcertificate' ), $count );
		if ( '' !== $location_id ) {
			/* translators: 1: GPS location name, 2: what it holds now, such as "3 events" */
			return sprintf( __( 'Follows %1$s · %2$s', 'ffcertificate' ), AudienceTerminalRestController::location_name( $location_id ), $label );
		}
		$places = array();
		foreach ( $bookings as $key ) {
			// Only a booking has a place; any other target names none.
			$booking  = is_int( $key ) ? AudienceBookingReader::get_by_id( $key ) : null;
			$places[] = null === $booking ? '' : trim( (string) ( $booking->environment_name ?? '' ) );
		}
		$places = array_values( array_unique( $places ) );
		return $count > 1 && 1 === count( $places ) && '' !== $places[0] ? $label . ' · ' . $places[0] : $label;
	}

	/**
	 * A moment, short: the time when it is today, the date otherwise.
	 *
	 * @param int $timestamp Unix time.
	 * @param int $now       Unix time.
	 * @return string
	 */
	public static function moment( int $timestamp, int $now ): string {
		return wp_date( 'Y-m-d', $timestamp ) === wp_date( 'Y-m-d', $now ) ? DateFormatter::format_time( $timestamp ) : DateFormatter::format_date( $timestamp );
	}

	/**
	 * When a terminal last called in: "now" within the online span, then
	 * minutes and hours ago for the day, then the date and time.
	 *
	 * @param int|null $last_seen Unix time, or null for never.
	 * @param int      $now       Unix time.
	 * @return string
	 */
	public static function seen( ?int $last_seen, int $now ): string {
		if ( null === $last_seen ) {
			return __( 'Not used yet', 'ffcertificate' );
		}
		$ago = max( 0, $now - $last_seen );
		if ( $ago <= self::ONLINE_SECONDS ) {
			return __( 'now', 'ffcertificate' );
		}
		if ( $ago < DAY_IN_SECONDS ) {
			/* translators: %s: a span of time, such as 14 mins */
			return sprintf( __( '%s ago', 'ffcertificate' ), human_time_diff( $last_seen, $now ) );
		}
		return DateFormatter::format_datetime( $last_seen );
	}

	/**
	 * A warning while terminals are active and Site PWA, whose device
	 * helpers the terminal reads codes and keeps the screen on with, is not
	 * (#3173). The Attendance screen shows it too.
	 *
	 * @param int $now Unix time.
	 * @return string
	 */
	public static function site_pwa_notice( int $now ): string {
		if ( AppDevice::available() || array() === AudienceTerminalReader::active_terminals( $now ) ) {
			return '';
		}
		return Notice::render(
			'warning',
			'warning',
			__( 'Site PWA is not active, so the check-in terminals are paused: they read codes with the camera and keep the screen on through it. A paired terminal shows that it is paused, tries again every minute and resumes once Site PWA is active again; one without a connection keeps reading codes from the copy it saved. Install or activate Site PWA in Plugins.', 'ffcertificate' ),
			'',
			array( 'role' => 'alert' )
		);
	}

	/**
	 * One warning per listed terminal the site ended because a replaced
	 * token called again (#3000): a second copy of that tablet exists.
	 *
	 * @param array $terminals Terminal rows.
	 * @phpstan-param list<TerminalRow> $terminals
	 * @return string
	 */
	public static function reuse_notices( array $terminals ): string {
		$html = '';
		foreach ( $terminals as $terminal ) {
			if ( AudienceTerminalTokenRotation::REASON_REUSE !== $terminal['ended_reason'] || null === $terminal['revoked_at'] ) {
				continue;
			}
			$name  = '' !== $terminal['label'] ? $terminal['label'] : sprintf( /* translators: %d: terminal id */ __( 'Terminal %d', 'ffcertificate' ), $terminal['id'] );
			$html .= Notice::render(
				'warning',
				'shield',
				/* translators: 1: terminal name, 2: date and time */
				sprintf( __( '%1$s was ended on %2$s because a token it had already replaced was used again, signed with its key: a copy of that tablet exists. Check the tablet and its backups, then pair it again.', 'ffcertificate' ), $name, DateFormatter::format_datetime( $terminal['revoked_at'] ) ),
				'',
				array( 'role' => 'alert' )
			);
		}
		return $html;
	}

	/**
	 * One warning per listed terminal that kept alternating between networks
	 * in the last day (#3000): two copies may be calling.
	 *
	 * @param array $terminals Terminal rows.
	 * @param int   $now       Unix time.
	 * @phpstan-param list<TerminalRow> $terminals
	 * @return string
	 */
	public static function network_notices( array $terminals, int $now ): string {
		$html = '';
		foreach ( $terminals as $terminal ) {
			if ( ! AudienceTerminalNetwork::alerting( $terminal, $now ) ) {
				continue;
			}
			$name  = '' !== $terminal['label'] ? $terminal['label'] : sprintf( /* translators: %d: terminal id */ __( 'Terminal %d', 'ffcertificate' ), $terminal['id'] );
			$html .= Notice::render(
				'warning',
				'shield',
				/* translators: 1: terminal name, 2: date and time */
				sprintf( __( '%1$s kept switching between networks around %2$s, each change within minutes of the one before. A tablet on a weak Wi-Fi can do this; two copies of the same terminal do it too. If the tablet stayed on one network, revoke it and pair it again.', 'ffcertificate' ), $name, DateFormatter::format_datetime( (int) $terminal['network_alert_at'] ) ),
				'',
				array( 'role' => 'alert' )
			);
		}
		return $html;
	}

	/**
	 * A state as the pill says it: a revoked terminal names who revoked it.
	 *
	 * @param array  $terminal Terminal row.
	 * @param string $state    One of the `STATE_*` constants.
	 * @phpstan-param TerminalRow $terminal
	 * @return string
	 */
	public static function state_text( array $terminal, string $state ): string {
		if ( self::STATE_REVOKED === $state && AudienceTerminalTokenRotation::REASON_REUSE === $terminal['ended_reason'] ) {
			return __( 'Ended: token used twice', 'ffcertificate' );
		}
		if ( self::STATE_REVOKED === $state && null !== $terminal['revoked_by'] ) {
			/* translators: %s: who revoked the terminal */
			return sprintf( __( 'Revoked by %s', 'ffcertificate' ), AudienceAdminPresence::user_label( $terminal['revoked_by'] ) );
		}
		return self::state_label( $state );
	}

	/**
	 * The event editor for one terminal.
	 *
	 * @param array $terminal Terminal row.
	 * @param int   $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return void
	 */
	private function render_editor( array $terminal, int $now ): void {
		AdminUI::render_button(
			array(
				'label'    => __( 'Back to terminals', 'ffcertificate' ),
				'category' => 'neutral',
				'icon'     => 'chevron-left',
				'href'     => $this->url(),
			)
		);
		$events = AudienceTerminalRestController::offered_bookings( $now );

		echo '<div class="card ffc-terminals-editor">';
		/* translators: %s: terminal name */
		echo '<h2 class="ffc-icon-edit">' . esc_html( sprintf( __( 'Events of %s', 'ffcertificate' ), '' !== $terminal['label'] ? $terminal['label'] : sprintf( __( 'Terminal %d', 'ffcertificate' ), $terminal['id'] ) ) ) . '</h2>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: maximum number of events, 2: number of days */
				__( 'Up to %1$d events, each ending within the next %2$d days, and no two whose check-in windows cross. The terminal picks the change up within a minute. An event you remove keeps the readings already taken for it.', 'ffcertificate' ),
				AudienceTerminalPairing::MAX_BOOKINGS,
				AudienceTerminalPairing::DAYS_AHEAD
			)
		) . '</p>';
		echo '<form method="post" action="' . esc_url( $this->url() ) . '">';
		wp_nonce_field( self::NONCE, 'ffc_terminals_nonce' );
		echo '<input type="hidden" name="ffc_action" value="terminals_admin">';
		echo '<input type="hidden" name="op" value="events">';
		echo '<input type="hidden" name="terminal" value="' . esc_attr( (string) $terminal['id'] ) . '">';
		$this->render_event_choices( $events, $terminal['targets'] );
		AdminUI::render_button(
			array(
				'label'    => __( 'Save events', 'ffcertificate' ),
				'category' => 'primary',
				'icon'     => 'save',
				'type'     => 'submit',
			)
		);
		echo '</form></div>';
	}

	/**
	 * One checkbox per event a terminal may take.
	 *
	 * @param array $events   Events from offered_bookings().
	 * @param array $held_ids Target keys already held: ticked, and open even when full.
	 * @phpstan-param list<array{id: int|string, kind: string, description: string, place: string, place_id: int, when: string, starts: int, terminals: int, full: bool}> $events
	 * @phpstan-param list<int|string> $held_ids
	 * @return void
	 */
	private function render_event_choices( array $events, array $held_ids ): void {
		echo '<fieldset class="ffc-terminals-events"><legend class="screen-reader-text">' . esc_html__( 'Events this terminal checks in', 'ffcertificate' ) . '</legend>';
		if ( array() === $events ) {
			echo '<p>' . esc_html__( 'No event in the next 7 days can take a terminal.', 'ffcertificate' ) . '</p>';
		}
		foreach ( $events as $event ) {
			$held = in_array( $event['id'], $held_ids, true );
			echo '<label class="ffc-terminals-event"><input type="checkbox" name="bookings[]" value="' . esc_attr( (string) $event['id'] ) . '"' . checked( $held, true, false ) . disabled( $event['full'] && ! $held, true, false ) . '> ';
			echo '<span><strong>' . esc_html( $event['description'] ) . '</strong><br><span class="description">' . esc_html(
				implode(
					' · ',
					array_filter(
						array(
							$event['when'],
							$event['place'],
							/* translators: %d: number of terminals already paired for the event */
							$event['full'] && ! $held ? __( 'Terminal limit reached', 'ffcertificate' ) : sprintf( __( 'Terminals: %d', 'ffcertificate' ), $event['terminals'] ),
						)
					)
				)
			) . '</span></span></label>';
		}
		echo '</fieldset>';
	}

	/**
	 * The event a terminal checks in now: the one whose window holds the
	 * moment, preferring a window an organiser opened.
	 *
	 * @param array $terminal Terminal row.
	 * @param int   $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return string
	 */
	public static function current_event( array $terminal, int $now ): string {
		$current = null;
		foreach ( AudienceTerminalSchedule::plan( $terminal, $now ) as $entry ) {
			if ( $entry['opens'] <= $now && $now < $entry['closes'] && ( null === $current || ( $entry['open'] && ! $current['open'] ) ) ) {
				$current = $entry;
			}
		}
		return null === $current ? __( 'None now', 'ffcertificate' ) : $current['title'];
	}

	/**
	 * One action as a form of its own.
	 *
	 * @param string $op       Operation.
	 * @param int    $terminal Terminal id.
	 * @param string $label    Button label.
	 * @param string $category Button category.
	 * @param string $icon     Button icon.
	 * @param string $confirm  A question to confirm first, or '' for none.
	 * @return void
	 */
	private function action_form( string $op, int $terminal, string $label, string $category, string $icon, string $confirm ): void {
		echo '<form method="post" class="ffc-terminals-action" action="' . esc_url( $this->url() ) . '">';
		wp_nonce_field( self::NONCE, 'ffc_terminals_nonce' );
		echo '<input type="hidden" name="ffc_action" value="terminals_admin">';
		echo '<input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		echo '<input type="hidden" name="terminal" value="' . esc_attr( (string) $terminal ) . '">';
		$attrs = array();
		if ( '' !== $confirm ) {
			$attrs['data-confirm'] = $confirm;
		}
		AdminUI::render_button(
			array(
				'label'    => $label,
				'category' => $category,
				'icon'     => $icon,
				'type'     => 'submit',
				'attrs'    => $attrs,
			)
		);
		echo '</form>';
	}
}
