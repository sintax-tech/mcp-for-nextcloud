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
 * its views. The deletion check returns only yes or no, so a view outside scope counts without being described.
 * The direct share directory separately uses the caller-filtered application ACLs.
 */
final class NodeAudience {
	/** @param SchemaServices $services tables, views, shares and applications */
	public function __construct(private SchemaServices $services) {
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

	/**
	 * Tells one audience from another while {@see self::of()} only says that there is one. Never shown: it covers shares and
	 * applications the scope hides, and the ones of a table of somebody else.
	 *
	 * @param int $tableId table the user may add rows to
	 * @param string $userId authenticated user UID
	 * @return string|null digest of every share of the table and its views and of the applications they are in, with the owner and the members of each, null when any of it could not be read; null is never the same audience as another null
	 */
	public function recipients(int $tableId, string $userId): ?string {
		try {
			$found = [];
			$views = array_values(SchemaNativeCalls::run(fn (): array => (array)$this->services->get('viewMapper', $userId)->findAll($tableId)));
			foreach ([['table', $tableId], ...array_map(static fn (object $view): array => ['view', (int)$view->getId()], $views)] as [$type, $id]) {
				foreach (SchemaNativeCalls::run(fn (): array => array_map(static fn (object $share): array => (array)$share->jsonSerialize(), $this->directShares($type, $id, $userId))) as $share) {
					$found[] = [$type, $id, 'share', ...array_map(static fn (string $field): string => (string)($share[$field] ?? ''), ['id', 'receiverType', 'receiver', 'permissionRead'])];
				}
				$nodeType = SchemaNativeCalls::run(fn (): int => $this->services->nodeType($type, $userId));
				foreach (SchemaNativeCalls::run(fn (): array => $this->services->get('contextNodeMapper', $userId)->getRelIdsForNode($id, $nodeType)) as $place) {
					$found[] = [$type, $id, 'application', (int)$place, ...$this->members((int)$place, $userId)];
				}
			}
			sort($found);
			return hash('sha256', json_encode($found, JSON_THROW_ON_ERROR));
		} catch (ToolFailure) {
			return null;
		}
	}

	/** @param int $place a node of an application @param string $userId authenticated user UID @return list<mixed> what the application lets people do with it, its owner, and the people and groups that have it */
	private function members(int $place, string $userId): array {
		return SchemaNativeCalls::run(function () use ($place, $userId): array {
			$relation = $this->services->get('contextNodeMapper', $userId)->findById($place)->jsonSerialize();
			// Without a user the mapper does not narrow the application to what one person sees.
			$context = $this->services->get('contextMapper', $userId)->findById((int)$relation['contextId'])->jsonSerialize();
			$members = array_map(static fn (array $share): array => [(string)$share['receiver_type'], (string)$share['receiver']], array_values((array)$context['sharing']));
			sort($members);
			return [(int)$relation['contextId'], (int)$relation['permissions'], (int)$context['ownerType'], (string)$context['owner'], $members];
		});
	}

	/** @param int $tableId table @param list<int> $views views of it @param string $userId authenticated user UID @return bool whether one of them has a share of any kind */
	private function hasShare(int $tableId, array $views, string $userId): bool {
		foreach ([['table', $tableId], ...array_map(static fn (int $id): array => ['view', $id], $views)] as [$type, $id]) {
			if ($this->directShares($type, $id, $userId) !== []) {
				return true;
			}
		}
		return false;
	}

	/** @param string $type Table or view. @param int $id Node ID. @param string $uid Authenticated actor.
	 * @return list<object> Internal native shares. Callers must authorize the node and filter the audience before displaying anything. */
	public function directShares(string $type, int $id, string $uid): array {
		return array_values(SchemaNativeCalls::run(fn (): array => $this->services->get('shares', $uid)->findAll($type, $id, $uid)));
	}

	/** @param string $type Table or view. @param int $id Node ID. @param string $uid Authenticated actor.
	 * @return list<array{id:int,name:string}> Applications admitted by native context ACLs and referencing exactly this node. */
	public function visibleApplications(string $type, int $id, string $uid): array {
		$nodeType = SchemaNativeCalls::run(fn (): int => $this->services->nodeType($type, $uid));
		$contexts = SchemaNativeCalls::run(fn (): array => $this->services->get('contexts', $uid)->findAll($uid));
		$found = [];
		foreach ($contexts as $context) {
			if (self::includes($context, $id, $nodeType)) {
				$found[(int)$context->getId()] = ['id' => (int)$context->getId(), 'name' => (string)$context->getName()];
			}
		}
		ksort($found, SORT_NUMERIC);
		return array_values($found);
	}

	/** @param int $tableId table @param list<int> $views views of it @param string $userId authenticated user UID @return bool whether any application, seen by the user or not, has one of them; only the places of these nodes are read */
	private function inApplication(int $tableId, array $views, string $userId): bool {
		foreach (['table' => [$tableId], 'view' => $views] as $type => $ids) {
			$nodeType = SchemaNativeCalls::run(fn (): int => $this->services->nodeType($type, $userId));
			foreach ($ids as $id) {
				if (SchemaNativeCalls::run(fn (): array => $this->services->get('contextNodeMapper', $userId)->getRelIdsForNode($id, $nodeType)) !== []) {
					return true;
				}
			}
		}
		return false;
	}

	/** @param object $context Native application. @param int $id Node ID. @param int $type Native discriminator.
	 * @return bool Whether the application references the exact node. */
	private static function includes(object $context, int $id, int $type): bool {
		foreach ((array)$context->getNodes() as $node) {
			if (is_array($node) && (int)($node['node_type'] ?? -1) === $type && (int)($node['node_id'] ?? 0) === $id) {
				return true;
			}
		}
		return false;
	}
}
