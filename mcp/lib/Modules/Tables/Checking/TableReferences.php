<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Checking;

use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;

/** A table, its children and a relation's destination must all satisfy the same selection. */
final class TableReferences {
	/** @param TableScope $scope Current operation's policy. @param TableParents $parents Native metadata adapter. */
	public function __construct(private TableScope $scope, private TableParents $parents) {}
	/** @param string $uid Actor. @return bool Whether scope restricts the operation, or throws if unreadable. */
	public function restricted(string $uid): bool { return $this->scope->restricted($uid); }
	/** @param string $uid Actor. @param string $kind table/view/column/row. @param int $id Native ID. @return bool Whether admitted. */
	public function allows(string $uid, string $kind, int $id): bool {
		if (!$this->scope->restricted($uid)) return true;
		if ($id < 1 || !in_array($kind, ['table', 'view', 'column', 'row'], true)) return false;
		$table = $kind === 'table' ? $id : $this->parents->tableOf($uid, $kind, $id);
		return $table !== null && $this->scope->allows($uid, $table);
	}
	/** @param string $uid Actor. @param string $kind Object kind. @param int $id Native ID. @return void @throws TableScopeRefusal Before any effect. */
	public function require(string $uid, string $kind, int $id): void {
		if (!$this->allows($uid, $kind, $id)) throw new TableScopeRefusal();
	}
	/** @param string $uid Actor. @param array<string,mixed> $column Native serialized column. @return bool Whether both its source and relation destination are admitted. */
	public function allowsColumn(string $uid, array $column): bool {
		if (!$this->scope->restricted($uid)) return true;
		$table = self::id($column['tableId'] ?? null);
		if ($table === null || !$this->scope->allows($uid, $table)) return false;
		if (($column['type'] ?? '') !== 'relation') return true;
		$settings = $column['customSettings'] ?? [];
		$settings = $settings instanceof \stdClass ? (array)$settings : $settings;
		if (!is_array($settings)) return false;
		$kind = $settings['relationType'] ?? null;
		$id = self::id($settings['targetId'] ?? null);
		if (!in_array($kind, ['table', 'view'], true) || $id === null || !$this->allows($uid, $kind, $id)) return false;
		$label = self::id($settings['labelColumn'] ?? null);
		if ($label === null) return false;
		$destination = $kind === 'table' ? $id : $this->parents->tableOf($uid, 'view', $id);
		return $destination !== null && $this->parents->tableOf($uid, 'column', $label) === $destination;
	}
	/** @param string $uid Actor. @param array<string,mixed> $column Native serialized column. @return void @throws TableScopeRefusal Without revealing foreign IDs. */
	public function requireColumn(string $uid, array $column): void {
		if (!$this->allowsColumn($uid, $column)) throw new TableScopeRefusal();
	}
	/** @param mixed $value Native integer or canonical decimal. @return int|null Positive representable ID. */
	private static function id(mixed $value): ?int {
		if (is_int($value)) return $value > 0 ? $value : null;
		if (!is_string($value) || !(new DecimalIdentity())->accepts($value) || strlen($value) > strlen((string)PHP_INT_MAX)
			|| (strlen($value) === strlen((string)PHP_INT_MAX) && strcmp($value, (string)PHP_INT_MAX) > 0)) return null;
		return (int)$value;
	}
}
