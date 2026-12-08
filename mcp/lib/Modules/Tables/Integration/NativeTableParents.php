<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Checking\TableParents;
use OCA\Mcp\Modules\Tables\TablesUnavailableException;

/** Resolves only the current parent; RowSleeve reads no cell values and never parses a relation. */
final class NativeTableParents implements TableParents {
	/** @param TableMetadataServices $native Fresh metadata readers. */
	public function __construct(private TableMetadataServices $native) {}
	/** {@inheritDoc} */
	public function tableOf(string $uid, string $kind, int $id): ?int {
		if ($id < 1 || !in_array($kind, ['table', 'view', 'column', 'row'], true)) return null;
		try {
			$node = $this->native->get($kind, $uid)->find($id);
			$parent = $kind === 'table' ? $node->getId() : $node->getTableId();
			return is_int($parent) && $parent > 0 ? $parent : null;
		} catch (TablesUnavailableException $e) {
			throw $e;
		} catch (\Throwable $e) {
			if (TablesCalls::isNotFound($e)) return null;
			throw new PolicyUnavailable('The Tables resource origin cannot be read.', false, $e);
		}
	}
}
