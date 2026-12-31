<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use OCP\AppFramework\Db\DoesNotExistException;

/**
 * What the deletion of a row or view adds to {@see FakeTablesWriteApp}: the services that list tables, views, shares and
 * applications, the native deletions in the order of the pinned sources, and the rows of a view as it filters them.
 */
trait FakeTablesDeletions {
	/** @var array<string, list<array<string, mixed>>> shares by "type:id" */
	private array $shares = [];

	/** @var array<int, array{name:string, users:list<string>, views:list<int>, tables:list<int>}> applications by id */
	private array $applications = [];

	/** @var string 'ok', 'refuse' (fails with nothing done), 'half' (a view keeps existing without its shares) or 'failAfter' */
	public string $deletion = 'ok';

	/** @var bool nothing can be read back once a deletion ran */
	public bool $blindAfterDeletion = false;

	/** @var string|null 'shares', 'applications' or 'members' when Tables cannot say who has something */
	public ?string $unknownAudience = null;

	/** @var int|null table whose row permission cannot be read */
	public ?int $unknownRowsOf = null;

	/** @var bool a read of the row with every column of its table fails */
	public bool $wholeRowFails = false;

	/** @var \Throwable|null what the metadata of a deleted object throws */
	private ?\Throwable $blind = null;

	/** @param string $type 'table' or 'view' @param int $id node @param string $receiverType user, group, circle, link or remote @param string $receiver account or name @param string ...$permissions granted @return self this app */
	public function sharing(string $type, int $id, string $receiverType, string $receiver, string ...$permissions): self {
		$this->shares[$type . ':' . $id][] = ['id' => 100 + count($this->shares, COUNT_RECURSIVE), 'receiverType' => $receiverType, 'receiver' => $receiver,
			'receiverDisplayName' => ucfirst($receiver), 'permissionRead' => in_array('read', $permissions, true), 'permissionManage' => in_array('manage', $permissions, true)];
		return $receiverType === 'user' ? $this->grant($receiver, $type, $id, ...$permissions) : $this;
	}

	/** @param int $id application @param string $name its name @param list<string> $users who opens it @param list<int> $views views it shows @param list<int> $tables tables it shows @return self this app */
	public function withApplication(int $id, string $name, array $users, array $views, array $tables = []): self {
		$this->applications[$id] = ['name' => $name, 'users' => $users, 'views' => $views, 'tables' => $tables];
		return $this;
	}

	/** @param int $id view @return bool whether it still exists */
	public function hasView(int $id): bool {
		return isset($this->views[$id]);
	}

	/** @param string $class native class @param string $userId user @return object its double, as the container would give it */
	public function native(string $class, string $userId): object {
		return $this->resolve($class, $userId);
	}

	/** @param string $kind table, view, column, row or shares @return object the raw metadata reader */
	public function metadata(string $kind): object {
		if ($this->blind !== null) {
			throw $this->blind;
		}
		return match ($kind) {
			'table', 'view', 'column' => $this->native('OCA\\Tables\\Db\\' . ucfirst($kind) . 'Mapper', 'alice'),
			'shares' => new TablesDouble('ShareMapper', ['findViewsSharedWithMe' => fn (string $uid): array => array_map($this->view(...),
				array_values(array_filter(array_keys($this->views), fn (int $id): bool => isset($this->grants[$uid]['view:' . $id]))))], $this->journal),
			'row' => new TablesDouble('RowSleeveMapper', ['find' => function (int $id): TablesDouble {
				foreach ($this->rows as $tableId => $rows) {
					if (isset($rows[$id])) {
						return new TablesDouble('RowSleeve', ['getTableId' => static fn (): int => $tableId], $this->journal);
					}
				}
				throw new DoesNotExistException('no row');
			}], $this->journal),
		};
	}

	/** @param string $class native class @return TablesDouble|null a service only the deletion and the total use */
	private function deletionService(string $class): ?TablesDouble {
		$methods = match ($class) {
			'OCA\\Tables\\Service\\TableService' => [
				'findAll' => fn (): array => array_map($this->table(...), array_keys($this->tables)),
				'find' => fn (int $id): TablesDouble => $this->table($id),
			],
			'OCA\\Tables\\Service\\ViewService' => ['find' => fn (int $id): TablesDouble => $this->view($id), 'delete' => $this->deleteView(...)],
			'OCA\\Tables\\Service\\ColumnService' => [
				'findAllByTable' => fn (int $id): array => $this->native('OCA\\Tables\\Db\\ColumnMapper', '')->findAllByTable($id),
				'findAllByView' => fn (int $id): array => $this->native('OCA\\Tables\\Db\\ColumnMapper', '')->findAll($this->views[$id]['columns']),
			],
			'OCA\\Tables\\Service\\ShareService' => ['findAll' => fn (string $type, int $id): array => $this->unknownAudience === 'shares' && $type === 'table' ? throw new \RuntimeException('shares unreadable') : array_map(
				fn (array $share): TablesDouble => new TablesDouble('Share', ['jsonSerialize' => static fn (): array => $share], $this->journal), $this->shares[$type . ':' . $id] ?? [])],
			'OCA\\Tables\\Service\\ContextService' => ['findAll' => fn (?string $uid): array => array_values(array_map($this->application(...),
				array_keys(array_filter($this->applications, static fn (array $a): bool => in_array($uid, $a['users'], true)))))],
			'OCA\\Tables\\Db\\ContextMapper' => ['findById' => fn (int $id): TablesDouble => $this->unknownAudience === 'members' ? throw new \RuntimeException('members unreadable') : $this->application($id)],
			'OCA\\Tables\\Db\\ContextNodeRelationMapper' => ['findById' => fn (int $id): TablesDouble => new TablesDouble('ContextNodeRelation', ['jsonSerialize' => static fn (): array => ['id' => $id, 'contextId' => $id, 'permissions' => 1]], $this->journal),
				'getRelIdsForNode' => fn (int $id, int $type): array => $this->unknownAudience === 'applications'
				? throw new \RuntimeException('applications unreadable')
				: array_keys(array_filter($this->applications, static fn (array $a): bool => in_array($id, $a[$type === 1 ? 'views' : 'tables'], true)))],
			default => null,
		};
		return $methods === null ? null : new TablesDouble(substr($class, strrpos($class, '\\') + 1), $methods, $this->journal);
	}

	/** @param int $id application @return TablesDouble its context */
	private function application(int $id): TablesDouble {
		$application = $this->applications[$id];
		return new TablesDouble('Context', ['getId' => static fn (): int => $id, 'getName' => static fn (): string => $application['name'],
			'jsonSerialize' => static fn (): array => ['id' => $id, 'owner' => 'alice', 'ownerType' => 0, 'sharing' => array_map(static fn (string $user): array => ['receiver' => $user, 'receiver_type' => 'user'], $application['users'])],
			'getNodes' => static fn (): array => [...array_map(static fn (int $view): array => ['node_type' => 1, 'node_id' => $view], $application['views']),
				...array_map(static fn (int $table): array => ['node_type' => 0, 'node_id' => $table], $application['tables'])]], $this->journal);
	}

	/** @return array<string, \Closure> the permissions the deletion, the lists and the total ask */
	private function deletionPermissions(): array {
		$owns = fn (int $tableId, ?string $uid, string $permission): bool => $this->allows((string)$uid, 'table', $tableId, $permission);
		return [
			'canReadColumnsByTableId' => static fn (int $id, ?string $uid = null): bool => $owns($id, $uid, 'read') || $owns($id, $uid, 'create'),
			'canManageTable' => static fn (object $table, ?string $uid = null): bool => $owns((int)$table->getId(), $uid, 'manage'),
			'canManageTableById' => static fn (int $id, ?string $uid = null): bool => $owns($id, $uid, 'manage'),
			'canAccessView' => fn (object $view, ?string $uid = null): bool => $this->allows((string)$uid, 'view', (int)$view->getId(), 'read'),
			'canManageView' => fn (object $view, ?string $uid = null): bool => $this->allows((string)$uid, 'view', (int)$view->getId(), 'manage'),
			'canDeleteRowsByViewId' => fn (int $id, ?string $uid = null): bool => $this->allows((string)$uid, 'view', $id, 'delete'),
			'canDeleteRowsByTableId' => static fn (?int $id = null, ?string $uid = null): bool => $owns((int)$id, $uid, 'delete'),
		];
	}

	/** RowService::delete(): the row must be in the table or view; the listener runs after the commit. */
	private function deleteRow(int $id, ?int $viewId, string $userId, ?int $tableId = null): TablesDouble {
		$tableId = $viewId === null ? $tableId : $this->views[$viewId]['tableId'];
		$row = $this->rows[$tableId][$id] ?? throw new \RuntimeException('no row');
		if ($this->deletion === 'refuse') {
			throw new \RuntimeException('refused');
		}
		$this->withoutRow($tableId, $id);
		$this->afterDeletion();
		return $this->rowDouble($tableId, $id, $row, []);
	}

	/** ViewService::delete(): the shares and the places in applications go first, then the view. */
	private function deleteView(int $id, ?string $userId = null): TablesDouble {
		$view = $this->view($id);
		if ($this->deletion === 'refuse') {
			throw new \RuntimeException('refused');
		}
		unset($this->shares['view:' . $id]);
		if ($this->deletion === 'half') {
			throw new \RuntimeException('database gone');
		}
		unset($this->views[$id]);
		$this->afterDeletion();
		return $view;
	}

	/** Applies what a test asked to happen once the object is gone. */
	private function afterDeletion(): void {
		if ($this->blindAfterDeletion) {
			$this->blind = new \RuntimeException('database gone');
		}
		if ($this->deletion === 'failAfter') {
			throw new \RuntimeException('listener failed');
		}
	}
}
