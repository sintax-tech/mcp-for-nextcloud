<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Modules\Tables\Checking\{TableScope, ViewCandidates};

/** Restricted discovery avoids the native shared-view enhancement before filtering by parent. */
final class ScopedViewsDiscovery extends ViewsDiscovery {
	/** @param ViewsDiscovery $inner Unrestricted behavior. @param ViewCandidates $candidates Metadata-only native ACL candidates. @param TableScope $scope Current policy. */
	public function __construct(private ViewsDiscovery $inner, private ViewCandidates $candidates, private TableScope $scope) {}
	/** @param string $userId Actor. @param list<array{table:object,manages:bool}> $tables Admitted tables. @return list<array{view:object,via:list<string>}> Views whose actual parent is admitted. */
	public function views(string $userId, array $tables): array {
		if (!$this->scope->restricted($userId)) return $this->inner->views($userId, $tables);
		return $this->scope->filter($userId, $this->candidates->views($userId, $tables), static fn (array $entry): int => $entry['view']->getTableId());
	}
}
