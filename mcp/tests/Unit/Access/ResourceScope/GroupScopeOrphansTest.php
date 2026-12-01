<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeOrphans, GroupScopeSource};
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

/** Orphan summaries expose saved rule identities only and recheck native existence before removal. */
final class GroupScopeOrphansTest extends TestCase {
	/** @var ScopeFixture Real local policy store. */
	private ScopeFixture $fx;
	/** @var GroupResourceScopeMapper Independent GID rules. */
	private GroupResourceScopeMapper $scopes;
	/** @var array<string,list<string>> Current native directory. */
	private array $groups = ['live' => []];
	/** @return GroupScopeOrphans Real admission and storage over the existing test fixture. */
	private function service(): GroupScopeOrphans {
		$this->fx = new ScopeFixture($this);
		GroupScopeTestSchema::install($this, $this->fx->database);
		$this->scopes = new GroupResourceScopeMapper($this->fx->db);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn (): array => $this->groups, 'LDAP')]);
		return new GroupScopeOrphans($this->fx->db, $this->scopes, new GroupScopeSource($groups));
	}

	/** @return void Only absent groups appear; no item IDs, names or member data enter the summary. */
	public function testSummaryContainsOnlyMissingGroupFamilyAndCount(): void {
		$service = $this->service();
		$this->fx->db->beginTransaction();
		$this->scopes->replace('deleted/opaque', 'files', ['41', '42'], '1');
		$this->scopes->replace('live', 'calendar', ['43'], '1');
		$this->fx->db->commit();
		self::assertSame(['items' => [['groupId' => 'deleted/opaque', 'module' => 'files', 'count' => 2]], 'page' => 1, 'hasMore' => false], $service->page(1));
	}

	/** @return void Recreated groups cannot be removed using a stale orphan summary. */
	public function testRemovalAdmissionRejectsARecreatedGroup(): void {
		$service = $this->service();
		$service->requireMissing('deleted');
		$this->groups['deleted'] = [];
		$this->expectException(InvalidArgumentException::class);
		$service->requireMissing('deleted');
	}

	/** @return void Bounded pages retain the distinction between an empty filtered page and the last page. */
	public function testPaginationDoesNotTruncateSavedRules(): void {
		$service = $this->service();
		$this->fx->db->beginTransaction();
		for ($i = 0; $i < 51; $i++) {
			$this->scopes->replace('deleted-' . $i, 'files', [], '1');
		}
		$this->fx->db->commit();
		$first = $service->page(1); $second = $service->page(2);
		self::assertCount(50, $first['items']);
		self::assertTrue($first['hasMore']);
		self::assertCount(1, $second['items']);
		self::assertFalse($second['hasMore']);
		self::assertCount(51, array_unique(array_column([...$first['items'], ...$second['items']], 'groupId')));
	}
}
