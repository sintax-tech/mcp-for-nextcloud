<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * Whether other people may have what a deletion changes: a share or an application gives access to the table or to one of
 * its views. Only yes or no leaves this class, never which view, whom or which application, so a view outside the scope of
 * the account counts without being described.
 */
final class NodeAudience {
	/** @param SchemaServices $services tables, views, shares and applications @param TablesServices $tables node type of a view in an application */
	public function __construct(private SchemaServices $services, private TablesServices $tables) {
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
	 * Call it only after the row or the view was authorized. It never refuses: what cannot be read counts as shared.
	 *
	 * @param int $tableId table the user owns
	 * @param int|null $viewId the only view that matters, null for every view of the table
	 * @param string $userId authenticated user UID
	 * @return array{shared:bool, complete:bool} whether others may have it, and false for complete when that could not be read
	 */
	public function of(int $tableId, ?int $viewId, string $userId): array {
		try {
			$views = $viewId !== null ? [$viewId] : array_map(static fn (object $view): int => (int)$view->getId(),
				array_values(SchemaNativeCalls::run(fn (): array => (array)$this->services->get('viewMapper', $userId)->findAll($tableId))));
			return ['shared' => $this->hasShare($tableId, $views, $userId) || $this->inApplication($tableId, $views, $userId), 'complete' => true];
		} catch (ToolFailure) {
			return ['shared' => true, 'complete' => false];
		}
	}

	/** @param int $tableId table @param list<int> $views views of it @param string $userId authenticated user UID @return bool whether one of them has a share of any kind */
	private function hasShare(int $tableId, array $views, string $userId): bool {
		foreach ([['table', $tableId], ...array_map(static fn (int $id): array => ['view', $id], $views)] as [$type, $id]) {
			if (SchemaNativeCalls::run(fn (): array => (array)$this->services->get('shares', $userId)->findAll($type, $id, $userId)) !== []) {
				return true;
			}
		}
		return false;
	}

	/** @param int $tableId table @param list<int> $views views of it @param string $userId authenticated user UID @return bool whether any application, seen by the user or not, shows one of them */
	private function inApplication(int $tableId, array $views, string $userId): bool {
		$viewType = SchemaNativeCalls::run(fn (): int => $this->tables->viewNodeType($userId));
		foreach (SchemaNativeCalls::run(fn (): array => (array)$this->services->get('contextMapper', $userId)->findAll(null)) as $context) {
			foreach ((array)$context->getNodes() as $node) {
				$id = (int)($node['node_id'] ?? 0);
				if ((int)($node['node_type'] ?? -1) === $viewType ? in_array($id, $views, true) : $id === $tableId) {
					return true;
				}
			}
		}
		return false;
	}
}
