<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Integration\TableQueryScope;

/** Scope checks stay outside the existing saved-rule/helper exception translation. */
final class ScopedViewDefaultsGate extends ViewDefaultsGate {
	/** @param ViewDefaultsGate $inner Existing default validation. @param TableReferences $references Scope. @param TableQueryScope $queries Rule references. */
	public function __construct(private ViewDefaultsGate $inner, private TableReferences $references, private TableQueryScope $queries) {}
	/** @param RowWriteTarget $target Native write target. @param list<int> $cellColumns Written IDs. @param string $userId Actor. @return array<string,mixed> Existing validated defaults. */
	public function resolve(RowWriteTarget $target, array $cellColumns, string $userId): array {
		$this->admit($target, $userId);
		return $this->inner->resolve($target, $cellColumns, $userId);
	}
	/** @param RowWriteTarget $target Native target. @param string $userId Actor. @return list<array<string,mixed>> Existing rule state. */
	public function referenced(RowWriteTarget $target, string $userId): array {
		$this->admit($target, $userId);
		return $this->inner->referenced($target, $userId);
	}
	/** @param RowWriteTarget $target Native target. @param string $uid Actor. @return void */
	private function admit(RowWriteTarget $target, string $uid): void {
		$this->references->require($uid, 'table', $target->tableId);
		if ($target->type === 'view') $this->queries->view($uid, $target->id);
	}
}
