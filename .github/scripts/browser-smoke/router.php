<?php
/**
 * Router for PHP's built-in server, so the browser smoke's throwaway
 * WordPress answers its pretty permalinks the way Apache's rewrite would: a
 * file that exists is served as it is, and anything else goes to WordPress.
 *
 * Usage: php -S 127.0.0.1:8890 -t /path/to/wp router.php
 *
 * @package FreeFormCertificate
 */

// phpcs:ignoreFile -- Developer tooling that never ships (.distignore drops .github/); it runs under PHP's built-in server only.

$ffc_smoke_path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/' !== $ffc_smoke_path && is_file( $_SERVER['DOCUMENT_ROOT'] . $ffc_smoke_path ) ) {
	return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
