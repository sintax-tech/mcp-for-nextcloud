<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Sharing;

use OCA\Mcp\Modules\Tables\Integration\UpdateShareAction;
use OCA\Mcp\Modules\Tables\Writing\SchemaFlow;

/** Update an existing direct Tables share through the common confirmation flow. */
final class UpdateSharePreview {
	/** @param SchemaFlow $flow Common confirmation protocol. @param UpdateShareAction $action Exact share patch. */
	public function __construct(private SchemaFlow $flow, private UpdateShareAction $action) {}

	/** @param array<string,mixed> $args Tool arguments. @param string $uid Authenticated actor. @return array<string,mixed> Plan or receipt. */
	public function preview(array $args, string $uid): array {
		return $this->flow->preview($this->action, $args, $uid);
	}
}
