<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Guide\ToolGuideNote;

/** The behavior notes published alongside the Tables tools. */
final class TablesGuideNotes {
	/** Prevents construction of the static guide. */
	private function __construct() {
	}

	/** @return list<string|ToolGuideNote> the module notes, in published order */
	public static function notes(): array {
		return [...TablesMessages::GUIDE_NOTES, RowsMessages::GUIDE_NOTE, RowWriteMessages::GUIDE_NOTE,
			new ToolGuideNote(['tables_create_rows'], RowBatchMessages::GUIDE_NOTE),
			new ToolGuideNote(['tables_delete_row', 'tables_delete_view'], DeletionMessages::GUIDE_NOTE),
			'Tables 2.5.0 supports schema, sharing and deletion tools. For an unsupported Tables version, the admin access inspector lists the versions supported on this server.',
		];
	}
}
