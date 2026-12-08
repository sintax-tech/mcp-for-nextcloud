<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeReader;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeSource;
use OCA\Mcp\Access\ResourceScope\ScopeGuard;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCA\Mcp\Migration\Version001500Date20261201000000;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\DB\ISchemaWrapper;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A whole account and an exact child intersect semantically inside each independent user/group predicate. */
final class MailMailboxGroupScopeTest extends TestCase {
	/** @return iterable<string,array{?array,array,array}> Explicit empty denies; an absent predicate is neutral. */
	public static function selections(): iterable {
		yield 'user account, group folder' => [['account:11'], [['mailbox:11:1']], ['mailbox:11:1']];
		yield 'user folder, group account' => [['mailbox:11:1'], [['account:11']], ['mailbox:11:1']];
		yield 'different accounts' => [['account:11'], [['mailbox:22:1']], []];
		yield 'empty group' => [['account:11'], [[]], []];
		yield 'absent user, two groups' => [null, [['account:11'], ['mailbox:11:1']], ['mailbox:11:1']];
		yield 'single predicate redundant child' => [['account:11', 'mailbox:11:1'], [], ['account:11']];
		yield 'absent groups' => [['mailbox:11:1'], [], ['mailbox:11:1']];
	}
	/** @param list<string>|null $user @param list<list<string>> $groups @param list<string> $expected @return void Native group scope remains inactive for writes; latent persisted predicates are still read safely. */
	#[DataProvider('selections')]
	public function testEveryPredicateAdmitsTheSameCandidateChain(?array $user, array $groups, array $expected): void {
		$fx = new ScopeFixture($this);
		$schema = new Schema();
		$wrapper = $this->createMock(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturnCallback($schema->hasTable(...));
		$wrapper->method('createTable')->willReturnCallback($schema->createTable(...));
		(new Version001500Date20261201000000())->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);
		foreach ($schema->toSql(new SQLitePlatform()) as $sql) { $fx->database->dbal->executeStatement($sql); }
		$store = new GroupResourceScopeMapper($fx->db);
		$members = [];
		$fx->db->beginTransaction();
		foreach ($groups as $index => $items) {
			$gid = 'team' . $index;
			$members[$gid] = ['alice'];
			$store->replace($gid, 'mail', $items, '1');
		}
		$fx->scopes->replace('alice', 'mail', $user, '1');
		$fx->db->commit();
		$manager = $this->createStub(IGroupManager::class);
		$manager->method('getBackends')->willReturn([new ArrayGroupBackend(static fn (): array => $members, 'LDAP')]);
		$scope = ScopeGuard::read($fx->scopes, 'alice', new GroupScopeReader($store, new GroupScopeSource($manager)), array_keys($members));
		self::assertSame($expected, $scope->resolution('mail')->items);
		self::assertSame(count($expected), $scope->resolution('mail')->count());
		self::assertSame($expected !== [], $scope->allows('mail', ['mailbox:11:1']));
		self::assertSame(in_array('account:11', $expected, true), $scope->allows('mail', ['mailbox:11:2']));
		self::assertSame(in_array('account:11', $expected, true), $scope->allows('mail', ['account:11']));
		self::assertFalse($scope->allows('mail', ['mailbox:22:1']));
		if ($expected === []) { self::assertFalse($scope->allows('mail', ['mailbox:11:1', 'mailbox:22:1']), 'different candidates cannot satisfy different groups'); }
	}
}
