<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Whether other people have the table of a deletion: it belongs to somebody else, or its owner shared it or one of its views. */
final class NodeAudience {
	/**
	 * @param SchemaTargetReader $targets shares of a table or view the user manages
	 * @param SchemaServices $services tables and views
	 */
	public function __construct(private SchemaTargetReader $targets, private SchemaServices $services) {
	}

	/**
	 * @param int $tableId table
	 * @param string $userId authenticated user UID
	 * @return array{title:string, owned:bool} its title and whether it is the user's own
	 * @throws ToolFailure when it cannot be read
	 */
	public function table(int $tableId, string $userId): array {
		$table = SchemaNativeCalls::run(fn (): object => $this->services->get('tableMapper', $userId)->find($tableId));
		return ['title' => (string)$table->getTitle(), 'owned' => (string)$table->getOwnership() === $userId];
	}

	/**
	 * @param int $tableId table the user owns
	 * @param string $userId authenticated user UID
	 * @return bool whether the table or one of its views is shared, with an account, a group, a team or a link
	 * @throws ToolFailure when the shares cannot be read
	 */
	public function shared(int $tableId, string $userId): bool {
		if ($this->targets->shares('table', $tableId, $userId) !== []) {
			return true;
		}
		foreach (SchemaNativeCalls::run(fn (): array => (array)$this->services->get('viewMapper', $userId)->findAll($tableId)) as $view) {
			if ($this->targets->shares('view', (int)$view->getId(), $userId) !== []) {
				return true;
			}
		}
		return false;
	}
}
