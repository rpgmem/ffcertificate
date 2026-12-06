<?php
/**
 * Template: Date Messages — send now.
 *
 * Included from page.php; see it for the variables in scope.
 *
 * @var bool                                             $can_send  Whether the user may send a rule now.
 * @var array<int, \FreeFormCertificate\DateMessages\Rule> $rules       Every rule.
 * @var bool                                             $queue_ready Whether a mail queue is active.
 * @var \DateTimeImmutable                               $today       Today, site timezone.
 * @var list<array{id: int, label: string, location: string}>|null $panels WaitCast's panels, null without WaitCast (#3181).
 *
 * @package FreeFormCertificate\DateMessages
 * @since   6.33.0
 */

use FreeFormCertificate\DateMessages\DateMessagesAdminPage;
use FreeFormCertificate\DateMessages\Runner;
use FreeFormCertificate\Integrations\WaitCastPanels;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Only an active rule can be sent (#2336), so only active rules are offered.
$ffc_dm_sendable = array_values( array_filter( $rules, static fn( $rule ): bool => $rule->is_active ) );

// An announcement has no date to choose: the dates row starts hidden when the
// first rule is one (#1949). The script follows the rule picker.
$ffc_dm_first_ann = array() !== $ffc_dm_sendable && $ffc_dm_sendable[0]->is_announcement();
?>
<p class="description">
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: maximum number of days */
			__( 'Sends one rule to everyone whose date falls in a range of up to %d days. People already sent this rule for that date are skipped, so running a range twice sends nothing new. An announcement has no date: it goes to everyone in its audience, on the one day it is sent.', 'ffcertificate' ),
			Runner::MAX_RANGE_DAYS
		)
	);
	?>
</p>

<?php if ( ! $queue_ready ) : ?>
	<?php
	\FreeFormCertificate\Core\AdminNotice::callout(
		'info',
		esc_html__( 'No mail queue is active, so a large range is handed to wp_mail() as fast as PHP runs. Installing a mail queue plugin paces the sending.', 'ffcertificate' )
	);
	?>
<?php endif; ?>

<?php if ( ! $can_send ) : ?>
	<?php
	// Explained, not just a missing button (#2336).
	\FreeFormCertificate\Core\AdminNotice::callout(
		'info',
		esc_html__( 'Your account can preview who a rule would reach, but not send it: sending takes the "Send date messages" capability. Ask an administrator for it, or ask someone who holds it to send.', 'ffcertificate' )
	);
	?>
<?php endif; ?>

<?php if ( array() === $rules ) : ?>
	<p><?php esc_html_e( 'No rules yet.', 'ffcertificate' ); ?></p>
<?php elseif ( array() === $ffc_dm_sendable ) : ?>
	<p><?php esc_html_e( 'No rule is active. Only an active rule can be sent: activate one on the Rules tab.', 'ffcertificate' ); ?></p>
<?php else : ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ffc-dm-send-form">
		<?php wp_nonce_field( DateMessagesAdminPage::SEND_ACTION ); ?>
		<input type="hidden" name="action" value="<?php echo esc_attr( DateMessagesAdminPage::SEND_ACTION ); ?>">
		<div class="ffc-dm-preview" data-ffc-dm-preview="saved">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ffc-dm-send-rule"><?php esc_html_e( 'Rule', 'ffcertificate' ); ?></label></th>
					<td>
						<select id="ffc-dm-send-rule" name="rule_id" class="ffc-dm-rule">
							<?php foreach ( $ffc_dm_sendable as $ffc_dm_rule ) : ?>
								<option value="<?php echo esc_attr( (string) $ffc_dm_rule->id ); ?>" data-ffc-dm-kind="<?php echo esc_attr( $ffc_dm_rule->kind ); ?>" data-ffc-dm-summary-only="<?php echo $ffc_dm_rule->send_to_user ? '0' : '1'; ?>"><?php echo esc_html( $ffc_dm_rule->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr data-ffc-dm-dated-only
				<?php
				if ( $ffc_dm_first_ann ) :
					?>
					hidden<?php endif; ?>>
					<th scope="row"><?php esc_html_e( 'Dates in the profile', 'ffcertificate' ); ?></th>
					<td>
						<label><?php esc_html_e( 'From', 'ffcertificate' ); ?> <input type="date" name="from" class="ffc-dm-from" value="<?php echo esc_attr( $today->format( 'Y-m-d' ) ); ?>"></label>
						<label><?php esc_html_e( 'To', 'ffcertificate' ); ?> <input type="date" name="to" class="ffc-dm-to" value="<?php echo esc_attr( $today->format( 'Y-m-d' ) ); ?>"></label>
					</td>
				</tr>
				<?php if ( $can_send && is_array( $panels ) && array() !== $panels ) : ?>
					<tr data-ffc-dm-announcement-only
					<?php
					if ( ! $ffc_dm_first_ann ) :
						?>
						hidden<?php endif; ?>>
						<th scope="row"><?php esc_html_e( 'Also show on panels', 'ffcertificate' ); ?></th>
						<td>
							<fieldset class="ffc-dm-panels">
								<legend class="screen-reader-text"><?php esc_html_e( 'WaitCast panels', 'ffcertificate' ); ?></legend>
								<?php foreach ( $panels as $ffc_dm_panel ) : ?>
									<label>
										<input type="checkbox" name="panels[]" value="<?php echo esc_attr( (string) $ffc_dm_panel['id'] ); ?>">
										<?php
										/* translators: 1: a panel's name, 2: its location. */
										echo esc_html( sprintf( __( '%1$s (%2$s)', 'ffcertificate' ), $ffc_dm_panel['label'], $ffc_dm_panel['location'] ) );
										?>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<label class="ffc-dm-panel-minutes">
								<?php esc_html_e( 'Minutes on screen', 'ffcertificate' ); ?>
								<input type="number" name="panel_minutes" min="1" max="240" required value="<?php echo esc_attr( (string) WaitCastPanels::DEFAULT_MINUTES ); ?>">
							</label>
							<p class="description"><?php esc_html_e( 'The ticked WaitCast panels show the subject and the start of the text in place of their media, then go back to it. Personal fields such as the name are left out: a panel is a public screen.', 'ffcertificate' ); ?></p>
						</td>
					</tr>
				<?php endif; ?>
			</table>
			<p>
				<?php
				\FreeFormCertificate\Core\AdminUI::render_button(
					array(
						'label' => __( 'Preview recipients', 'ffcertificate' ),
						'icon'  => 'users',
						'class' => 'ffc-dm-preview-button',
					)
				);
				if ( $can_send ) {
					\FreeFormCertificate\Core\AdminUI::render_button(
						array(
							'label'    => __( 'Send now', 'ffcertificate' ),
							'category' => 'primary',
							'icon'     => 'send',
							'type'     => 'submit',
						)
					);
				}
				?>
			</p>
			<div class="ffc-dm-preview-result" aria-live="polite"></div>
		</div>
	</form>
<?php endif; ?>
