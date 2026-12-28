<?php
/**
 * PHPStan stubs for plugin constants.
 *
 * Constants are sourced from ffcertificate.php (the single source of truth)
 * via static parsing, so PHPStan and runtime can never drift apart.
 *
 * @package FreeFormCertificate
 */

$ffc_stub_loader = static function (): void {
	$plugin_file = __DIR__ . '/ffcertificate.php';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local read at PHPStan analysis time, not at runtime.
	$source = is_readable( $plugin_file ) ? (string) file_get_contents( $plugin_file ) : '';

	preg_match_all(
		"/define\\(\\s*'([A-Z0-9_]+)'\\s*,\\s*'([^']*)'\\s*\\)\\s*;/",
		$source,
		$matches,
		PREG_SET_ORDER
	);

	foreach ( $matches as $match ) {
		if ( ! defined( $match[1] ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- define() with a variable name: the constant name is parsed out of the plugin's own ffcertificate.php define() statements above.
			define( $match[1], $match[2] );
		}
	}
};
$ffc_stub_loader();
unset( $ffc_stub_loader );

// Constants computed at runtime in ffcertificate.php — stub them statically.
if ( ! defined( 'FFC_PLUGIN_DIR' ) ) {
	define( 'FFC_PLUGIN_DIR', __DIR__ . '/' );
}
if ( ! defined( 'FFC_PLUGIN_URL' ) ) {
	define( 'FFC_PLUGIN_URL', 'https://example.com/wp-content/plugins/ffcertificate/' );
}

// WordPress DB constant.
if ( ! defined( 'DB_NAME' ) ) {
	define( 'DB_NAME', 'wordpress' );
}
