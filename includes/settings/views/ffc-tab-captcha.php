<?php
/**
 * Captcha Settings Tab View
 *
 * @package FreeFormCertificate\Settings\Views
 * @since   6.23.0
 */

use FreeFormCertificate\Core\Captcha\CaptchaProvider;
use FreeFormCertificate\Core\Captcha\CaptchaSettings;
use FreeFormCertificate\Core\Captcha\MathCaptcha;
use FreeFormCertificate\Core\SettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$ffc_settings    = SettingsReader::all();
$ffc_attributes  = CaptchaSettings::widget_attributes();
$ffc_complexity  = CaptchaSettings::complexity();
$ffc_ttl         = CaptchaSettings::ttl();
$ffc_hide_logo   = (int) ( $ffc_settings['captcha_altcha_hide_logo'] ?? 0 );
$ffc_hide_footer = (int) ( $ffc_settings['captcha_altcha_hide_footer'] ?? 0 );
$ffc_secure      = CaptchaProvider::secure_site();
?>

<div class="ffc-settings-wrap">

<div class="card">
	<h2 class="ffc-icon-robot"><?php esc_html_e( 'Captcha', 'ffcertificate' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'The challenge that guards public forms: certificate submissions, certificate verification, appointment booking and the public CSV download. It applies to all of them at once.', 'ffcertificate' ); ?>
	</p>

	<form method="post">
		<?php wp_nonce_field( 'ffc_settings_action', 'ffc_settings_nonce' ); ?>
		<input type="hidden" name="_ffc_tab" value="captcha">

		<table class="form-table" role="presentation">
			<tbody>
			<tr>
				<th scope="row"><?php esc_html_e( 'Mode', 'ffcertificate' ); ?></th>
				<td>
					<?php
					/*
					 * A status, not a control (#3300): the site's scheme decides
					 * the mode, so there is nothing to choose here.
					 */
					if ( $ffc_secure ) :
						?>
						<p><strong class="ffc-icon-shield"><?php esc_html_e( 'ALTCHA', 'ffcertificate' ); ?></strong></p>
						<p class="description"><?php esc_html_e( 'Every visitor solves a proof of work in the browser. Nothing is sent to any third party.', 'ffcertificate' ); ?></p>
						<p class="description"><?php esc_html_e( 'Chosen by the site: it is served over HTTPS. A visitor needs JavaScript and a browser from 2022 or later; anyone else is told so on the form.', 'ffcertificate' ); ?></p>
						<?php
					else :
						\FreeFormCertificate\Core\AdminNotice::callout(
							'warning',
							esc_html( MathCaptcha::removal_notice() )
						);
						?>
						<p><strong class="ffc-icon-warning"><?php esc_html_e( 'Math', 'ffcertificate' ); ?></strong></p>
						<p class="description"><?php esc_html_e( 'An arithmetic question the visitor answers. A script that solves arithmetic gets through.', 'ffcertificate' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			</tbody>
		</table>

		<?php
		/*
		 * Its own panel, and only where the widget runs: without HTTPS these
		 * settings have no effect, and a block of inapplicable controls is
		 * harder to read past than no block at all.
		 */
		if ( $ffc_secure ) :
			?>
		<div class="ffc-captcha-widget-panel card" id="ffc-captcha-widget-panel">
			<h3><?php esc_html_e( 'ALTCHA widget', 'ffcertificate' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'How the proof-of-work challenge behaves and how hard it is.', 'ffcertificate' ); ?>
			</p>

		<table class="form-table" role="presentation">
			<tbody>
			<tr>
				<th scope="row">
					<label for="captcha_altcha_complexity"><?php esc_html_e( 'Work factor', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<input type="number" name="ffc_settings[captcha_altcha_complexity]" id="captcha_altcha_complexity"
						value="<?php echo esc_attr( (string) $ffc_complexity ); ?>"
						min="<?php echo esc_attr( (string) CaptchaSettings::COMPLEXITY_MIN ); ?>"
						max="<?php echo esc_attr( (string) CaptchaSettings::COMPLEXITY_MAX ); ?>"
						step="1000" class="regular-text" required />
					<p class="description">
						<?php
						printf(
							/* translators: 1: minimum work factor, 2: maximum work factor */
							esc_html__( 'How much computation the visitor\'s browser spends proving it is not a script. The browser searches for a secret number up to this value, so it does about half this many hash operations. Allowed range: %1$s to %2$s.', 'ffcertificate' ),
							esc_html( number_format_i18n( CaptchaSettings::COMPLEXITY_MIN ) ),
							esc_html( number_format_i18n( CaptchaSettings::COMPLEXITY_MAX ) )
						);
						?>
					</p>
					<p class="description">
						<?php esc_html_e( 'Higher costs an attacker more per attempt, and costs an honest visitor more waiting. The range is bounded on both sides on purpose: too low and the proof means nothing, too high and a slow phone grinds until the widget gives up after 90 seconds.', 'ffcertificate' ); ?>
					</p>
				</td>
			</tr>

			<tr>
				<th scope="row">
					<label for="captcha_altcha_ttl"><?php esc_html_e( 'Challenge lifetime', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<input type="number" name="ffc_settings[captcha_altcha_ttl]" id="captcha_altcha_ttl"
						value="<?php echo esc_attr( (string) $ffc_ttl ); ?>"
						min="<?php echo esc_attr( (string) CaptchaSettings::TTL_MIN ); ?>"
						max="<?php echo esc_attr( (string) CaptchaSettings::TTL_MAX ); ?>"
						step="30" class="small-text" required />
					<span><?php esc_html_e( 'seconds', 'ffcertificate' ); ?></span>
					<p class="description">
						<?php esc_html_e( 'How long a challenge stays valid after it is issued. Long enough to fill in the form without rushing; short enough that a solved challenge is not worth stockpiling.', 'ffcertificate' ); ?>
					</p>
					<p class="description">
						<?php
						printf(
							/* translators: %s: link to the Rate Limit settings tab */
							esc_html__( 'How many challenges one address may request, and over how long, is set under %s — raise it there when many visitors share one address.', 'ffcertificate' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=ffc-settings&tab=rate_limit' ) ) . '">' . esc_html__( 'Rate Limit', 'ffcertificate' ) . '</a>'
						);
						?>
					</p>
				</td>
			</tr>

			<tr>
				<th scope="row">
					<label for="captcha_altcha_type"><?php esc_html_e( 'Control', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<select name="ffc_settings[captcha_altcha_type]" id="captcha_altcha_type">
						<option value="checkbox" <?php selected( $ffc_attributes['type'], 'checkbox' ); ?>><?php esc_html_e( 'Checkbox', 'ffcertificate' ); ?></option>
						<option value="switch" <?php selected( $ffc_attributes['type'], 'switch' ); ?>><?php esc_html_e( 'Switch', 'ffcertificate' ); ?></option>
					</select>
				</td>
			</tr>

			<tr>
				<th scope="row">
					<label for="captcha_altcha_auto"><?php esc_html_e( 'When to verify', 'ffcertificate' ); ?></label>
				</th>
				<td>
					<select name="ffc_settings[captcha_altcha_auto]" id="captcha_altcha_auto">
						<option value="off" <?php selected( $ffc_attributes['auto'], 'off' ); ?>><?php esc_html_e( 'When the visitor activates the control', 'ffcertificate' ); ?></option>
						<option value="onfocus" <?php selected( $ffc_attributes['auto'], 'onfocus' ); ?>><?php esc_html_e( 'When the form is focused', 'ffcertificate' ); ?></option>
						<option value="onload" <?php selected( $ffc_attributes['auto'], 'onload' ); ?>><?php esc_html_e( 'As soon as the page loads', 'ffcertificate' ); ?></option>
						<option value="onsubmit" <?php selected( $ffc_attributes['auto'], 'onsubmit' ); ?>><?php esc_html_e( 'When the form is submitted', 'ffcertificate' ); ?></option>
					</select>
					<p class="description">
						<?php esc_html_e( 'Verifying on page load spends the work before anyone decides to submit, and a challenge started too early can expire while the form is still being filled in.', 'ffcertificate' ); ?>
					</p>
				</td>
			</tr>

			<tr>
				<th scope="row"><?php esc_html_e( 'Display', 'ffcertificate' ); ?></th>
				<td>
					<div class="ffc-control-toggle-stack">
					<?php
					/*
					 * Worded as what is shown, so on means visible (#1758). The
					 * stored keys still say what is hidden, so these post
					 * `captcha_altcha_show_*` and the save handler inverts them.
					 * Each description says what the visitor sees (#1816).
					 */
					\FreeFormCertificate\Core\AdminUI::render_toggle(
						array(
							'name'        => 'ffc_settings[captcha_altcha_show_logo]',
							'id'          => 'captcha_altcha_show_logo',
							'checked'     => 1 !== $ffc_hide_logo,
							'label'       => __( 'ALTCHA logo', 'ffcertificate' ),
							'description' => __( 'On: the widget on the public form shows the ALTCHA logo beside the challenge. Off: the logo is hidden and only the challenge remains.', 'ffcertificate' ),
						)
					);
					\FreeFormCertificate\Core\AdminUI::render_toggle(
						array(
							'name'        => 'ffc_settings[captcha_altcha_show_footer]',
							'id'          => 'captcha_altcha_show_footer',
							'checked'     => 1 !== $ffc_hide_footer,
							'label'       => __( '"Protected by ALTCHA" footer', 'ffcertificate' ),
							'description' => __( 'On: a "Protected by ALTCHA" line linking to altcha.org appears at the bottom of the widget. Off: the line is hidden. The challenge works the same either way.', 'ffcertificate' ),
						)
					);
					?>
					</div>
				</td>
			</tr>
			</tbody>
		</table>
		</div>

			<?php \FreeFormCertificate\Core\AdminUI::render_save_button(); ?>
		<?php endif; ?>
	</form>
</div>

<div class="card">
	<h2 class="ffc-icon-shield"><?php esc_html_e( 'What ALTCHA does, and does not, send', 'ffcertificate' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'The widget is served from this site — nothing is loaded from a content delivery network. The challenge is issued by this WordPress installation, the computation happens in the visitor\'s browser, and the answer is checked here. No request reaches any third party, and no behavioural signal is collected: the widget can record pointer and keyboard timings, and that is switched off.', 'ffcertificate' ); ?>
	</p>
</div>

</div>
