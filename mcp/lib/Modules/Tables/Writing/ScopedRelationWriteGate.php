<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Integration\TableQueryScope;

/**
 * Checks both relation endpoints, including view rules and label references, before the native parser reads rows.
 *
 * A target outside the scope, a missing one and one without access give the same answer, text and error alike. The work is
 * not the same: the scope refuses before any native read, on purpose, so the time of the answer is not promised to be equal.
 */
final class ScopedRelationWriteGate extends RelationWriteGate {
	/** @param RelationWriteGate $inner Native ACL/domain check. @param TableReferences $references Scope. @param TableQueryScope $queries Rules metadata guard. */
	public function __construct(private RelationWriteGate $inner, private TableReferences $references, private TableQueryScope $queries) {}
	/** @param array<string,mixed> $column Written relation column. @param string $userId Actor. @param string $version Native version. @return array<string,mixed> Existing relation preflight state. */
	public function check(array $column, string $userId, string $version): array {
		$this->references->requireColumn($userId, $column);
		if ($this->references->restricted($userId)) {
			$settings = (array)($column['customSettings'] ?? []);
			if (($settings['relationType'] ?? null) === 'view') $this->queries->view($userId, (int)$settings['targetId']);
		}
		$result = $this->inner->check($column, $userId, $version);
		$this->references->requireColumn($userId, $result['label']);
		return $result;
	}
}
