<?php
/**
 * AudienceOperatorExportSource
 *
 * The CSV of an event's operator access (#3361).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\FilenameHelper;
use FreeFormCertificate\Core\SyncSourceInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rows the operator page shows, as a file.
 *
 * Synchronous (`.claude/rules/csv-export.md` "CSV export architecture"): the
 * rows are one event's people, which the page has just drawn whole. The file
 * names people and their certificate codes, never an e-mail or a document
 * number. Authorisation is the caller's ({@see AudienceOperatorPage::handle_csv()}),
 * which also writes the `pii_exported` entry.
 *
 * @since 7.10.0
 */
final class AudienceOperatorExportSource implements SyncSourceInterface {

	/**
	 * Constructor.
	 *
	 * @param object                                                        $lead Lead booking.
	 * @param list<array{name: string, days: int, met: bool, code: string}> $rows Rows from {@see AudienceOperatorAccess::roster()}.
	 */
	public function __construct( private object $lead, private array $rows ) {}

	/**
	 * Checked by the caller.
	 *
	 * @return void
	 */
	public function authorize(): void {
	}

	/**
	 * File name.
	 *
	 * @return string
	 */
	public function filename(): string {
		return FilenameHelper::get_export_filename( 'event-' . (int) ( $this->lead->id ?? 0 ) );
	}

	/**
	 * Header row.
	 *
	 * @return array<int, string>
	 */
	public function header(): array {
		return array(
			__( 'Name', 'ffcertificate' ),
			__( 'Days present', 'ffcertificate' ),
			__( 'Attendance rule met', 'ffcertificate' ),
			__( 'Certificate', 'ffcertificate' ),
		);
	}

	/**
	 * Data rows.
	 *
	 * @return iterable<array<int, string>>
	 */
	public function rows(): iterable {
		foreach ( $this->rows as $row ) {
			yield array(
				$row['name'],
				(string) $row['days'],
				$row['met'] ? __( 'Yes', 'ffcertificate' ) : __( 'No', 'ffcertificate' ),
				$row['code'],
			);
		}
	}
}
