<?php
/**
 * Documentation partial — Reference: Capabilities & Roles.
 *
 * GENERATED at render time from `CapabilityCatalog::groups()` (the canonical
 * human metadata, kept in sync with the registry by `CapabilityCatalogTest`),
 * so this page can never drift from the shipped capabilities. Part of the
 * documentation reorganization (rpgmem/ffcertificate#674). The role list is
 * generated the same way, from `RoleRegistrar::ffc_managed_role_labels()`,
 * the map both User Access role pickers read (#1638).
 *
 * @package FreeFormCertificate\Settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$ffc_cap_catalog = '\FreeFormCertificate\UserDashboard\CapabilityCatalog';
?>
<!-- Capabilities & Roles Section -->
<div class="card">
	<h3 id="reference-capabilities" class="ffc-icon-users"><?php esc_html_e( 'Capabilities & Roles', 'ffcertificate' ); ?></h3>
	<p><?php esc_html_e( 'The plugin ships fine-grained capabilities and its own roles, and manages both itself — no capability-management plugin is needed. A WordPress administrator receives the FFC Administrator role once, when the plugin is activated or when the account becomes an administrator; taking the role off holds, and the plugin does not put it back.', 'ffcertificate' ); ?></p>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'Where they are assigned', 'ffcertificate' ); ?></h4>
		<ul>
			<li><strong><?php esc_html_e( 'Per role:', 'ffcertificate' ); ?></strong> <?php esc_html_e( 'Settings → User Access → "FFC Roles & Capabilities" edits which capabilities each FFC role carries. A capability added or removed there stays that way across requests and plugin updates. A role that differs from its default says so, tags each changed capability and offers Restore role default, which puts the plugin\'s definition back after asking; every change and every restore is recorded in the activity log.', 'ffcertificate' ); ?></li>
			<li><strong><?php esc_html_e( 'Per user:', 'ffcertificate' ); ?></strong> <?php esc_html_e( 'the "FFC Permissions" section of the user-edit screen adds or removes FFC roles and grants individual capabilities on top of them. Roles are toggled one at a time and kept alongside the user\'s other WordPress roles. Changing someone\'s WordPress role there asks whether their FFC roles stay: they stay unless Remove FFC roles is chosen, which takes them off on Update User (FFC End User excepted) and records it in the activity log.', 'ffcertificate' ); ?> <?php esc_html_e( 'Its Audiences box lists the active audiences in two columns, Available and Selected, the user\'s memberships on the right, with a filter and how many people each one reaches; moving an audience across sets that membership alone, never its sub-audiences, and Update User saves it.', 'ffcertificate' ); ?></li>
		</ul>
		<p><?php esc_html_e( 'Every module has four roles, named "FFC <module> - <tier>" after the module\'s menu, each tier holding everything the one below it holds:', 'ffcertificate' ); ?></p>
		<ul>
			<li><strong><?php esc_html_e( 'Viewer', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'sees the module\'s screens, with personal data masked.', 'ffcertificate' ); ?></li>
			<li><strong><?php esc_html_e( 'Operator', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'also performs the module\'s day-to-day actions: editing and grading submissions, approving and cancelling bookings, importing members, calling candidates, sending a test. Exporting is a Manager action, except in Reregistration and Short URLs, whose Operators export too.', 'ffcertificate' ); ?></li>
			<li><strong><?php esc_html_e( 'Manager', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'also manages, exports and deletes, and may reveal personal data.', 'ffcertificate' ); ?></li>
			<li><strong><?php esc_html_e( 'Administrator', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'also holds the module\'s bypass and settings, where it has them; elsewhere it equals the Manager.', 'ffcertificate' ); ?></li>
		</ul>
		<p><?php esc_html_e( 'Personal data stays masked for every tier. The Manager and the Administrator hold the module\'s ffc_view_<module>_pii capability, which reveals a value or a whole list page with the Reveal button; every reveal is recorded in the activity log, except one made on the activity log itself. No role, FFC Administrator included, sees another person\'s data without revealing it, and FFC Read-only never reveals.', 'ffcertificate' ); ?> <?php esc_html_e( 'Each account may reveal up to 2,000 values every 15 minutes, a page counting every value it shows; past that, Reveal says how many minutes to wait.', 'ffcertificate' ); ?></p>
		<p><?php esc_html_e( 'In the role editor and on a user\'s profile, every capability is marked with what it does: Read, Act, Personal data, Change, Override or Destructive. The coloured bar beside it says the same thing, more strongly the more the capability can change.', 'ffcertificate' ); ?></p>
		<p><?php esc_html_e( 'A module whose screens split into parts names the part in its roles: Certificates - Submissions and Certificates - Forms, Personal Calendars - Bookings and Personal Calendars - Setup. Forms and Setup have no day-to-day or administrator action, so they keep Viewer and Manager only. Beside the modules sit "FFC Administrator", which holds every FFC capability, "FFC Read-only", which sees every module masked, and "FFC End User", given automatically to people who submit a form with a CPF or RF. The activity log and identity resolution belong to FFC Administrator alone among these roles. The roles the plugin currently registers:', 'ffcertificate' ); ?></p>
		<?php
		$ffc_role_registrar = '\\FreeFormCertificate\\UserDashboard\\RoleRegistrar';
		if ( class_exists( $ffc_role_registrar ) && method_exists( $ffc_role_registrar, 'ffc_managed_role_labels' ) ) :
			?>
			<ul>
				<?php foreach ( $ffc_role_registrar::ffc_managed_role_labels() as $ffc_role_slug => $ffc_role_label ) : ?>
					<li><?php echo esc_html( (string) $ffc_role_label ); ?> — <code><?php echo esc_html( (string) $ffc_role_slug ); ?></code></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</div>

	<div class="ffc-doc-example">
		<h4><?php esc_html_e( 'The 3-state permission model', 'ffcertificate' ); ?></h4>
		<p><?php esc_html_e( 'Each admin domain exposes a view/manage pair, giving every surface three states:', 'ffcertificate' ); ?></p>
		<ul>
			<li><strong><?php esc_html_e( 'No access', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'neither capability: the surface is hidden.', 'ffcertificate' ); ?></li>
			<li><strong><?php esc_html_e( 'Read-only', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'the view capability: inputs disabled, no save, row/bulk actions hidden.', 'ffcertificate' ); ?></li>
			<li><strong><?php esc_html_e( 'Read-write', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'the manage capability: full create/edit/delete/configure.', 'ffcertificate' ); ?></li>
		</ul>
		<p>
			<?php esc_html_e( 'Capabilities follow one grammar:', 'ffcertificate' ); ?>
			<code>ffc_&lt;action&gt;_[own_]&lt;domain&gt;[_&lt;qualifier&gt;]</code>.
			<?php esc_html_e( 'The own_ prefix marks a self-scoped end-user capability (the user\'s own data on the front end).', 'ffcertificate' ); ?>
		</p>
	</div>

	<?php if ( class_exists( $ffc_cap_catalog ) && method_exists( $ffc_cap_catalog, 'groups' ) ) : ?>
		<?php
		$ffc_last_level = '';
		foreach ( $ffc_cap_catalog::groups() as $ffc_group ) :
			$ffc_level = isset( $ffc_group['level'] ) ? (string) $ffc_group['level'] : '';
			if ( $ffc_level !== $ffc_last_level ) :
				$ffc_last_level = $ffc_level;
				?>
				<h4 class="ffc-mt-2xl">
					<?php
					echo esc_html(
						'admin' === $ffc_level
							? __( 'Administration capabilities (wp-admin)', 'ffcertificate' )
							: __( 'End-user capabilities (front end)', 'ffcertificate' )
					);
					?>
				</h4>
				<?php
			endif;
			?>
			<div class="ffc-doc-example">
				<h4><?php echo esc_html( isset( $ffc_group['label'] ) ? (string) $ffc_group['label'] : '' ); ?></h4>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Capability', 'ffcertificate' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What it does', 'ffcertificate' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( (array) ( $ffc_group['caps'] ?? array() ) as $ffc_slug => $ffc_cap ) : ?>
							<tr>
								<td>
									<code><?php echo esc_html( (string) $ffc_slug ); ?></code><br>
									<em><?php echo esc_html( isset( $ffc_cap['label'] ) ? (string) $ffc_cap['label'] : '' ); ?></em>
								</td>
								<td><?php echo esc_html( isset( $ffc_cap['description'] ) ? (string) $ffc_cap['description'] : '' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
