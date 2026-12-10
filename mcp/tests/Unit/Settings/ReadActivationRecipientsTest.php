<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Settings;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\{GroupSourceClassifier, OptionalAppDefaultReads};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeReader, GroupScopeSource};
use OCA\Mcp\Db\{GroupGrantsMapper, GroupLifeMapper, GroupResourceScopeMapper, ResourceScopeMapper};
use OCA\Mcp\Settings\ReadActivationRecipients;
use OCA\Mcp\Tests\Unit\Access\Grants\MatrixFixture;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

final class ReadActivationRecipientsTest extends TestCase {
	public function testOneAppWith509Users(): void {
		$fixture = new MatrixFixture($this);
		for ($i = 0; $i < 509; $i++) {
			$fixture->addUser('user' . $i, 'Reader ' . $i, groups: ['g2']);
		}
		$fixture->config->app[GrantPolicy::APP][GrantPolicy::SERVICE_KEY] = '1';
		$fixture->groups['g1'] = [];
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('globalEnabled')->willReturn(true);
		$policy->method('connectedUsers')->willReturnCallback(fn (): array => array_keys($fixture->users));
		$groups = $this->createMock(IGroupManager::class);
		$groupReads = 0;
		$backend = new ArrayGroupBackend(fn (): array => $fixture->groups, onExists: static function () use (&$groupReads): void {
			++$groupReads;
		});
		$groups->method('getBackends')->willReturn([$backend]);
		$groups->expects(self::never())->method('getUserGroupIds');
		$guests = $this->createMock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturnCallback(static fn (string $uid, string $app): bool => $uid !== 'guest' && $app === 'notes');
		$database = new SqliteDatabase($this, [
			new \OCA\Mcp\Migration\Version001100Date20261014000000(),
			new \OCA\Mcp\Migration\Version001100Date20261015010000(),
			new \OCA\Mcp\Migration\Version001100Date20261015020000(),
			new \OCA\Mcp\Migration\Version001500Date20261201000000(),
		]);
		$db = $database->connection();
		$life = new GroupLifeMapper($db);
		$users = $fixture->userManager();
		$grants = new GroupGrantsMapper($db);
		$personal = new ResourceScopeMapper($db);
		$groupScopes = new GroupResourceScopeMapper($db);
		$classifier = new GroupSourceClassifier($groups);
		$reads = new OptionalAppDefaultReads($fixture->policyConfig, new GrantFoldGate($fixture->policyConfig),
			$grants, $life, $classifier, $personal, new GroupScopeReader($groupScopes, new GroupScopeSource($groups)));
		$read = new ReadActivationRecipients($policy, $reads, $users, $classifier, $guests);
		self::assertCount(509, $read->affected('notes', ['g1'], ['g1', 'g2']));
		self::assertSame(4, $fixture->config->batchCalls);
		self::assertSame(2, $groupReads);
		self::assertSame(4, $database->queryCount);

		$fixture->addUser('whole-deny', 'Whole denial', groups: ['g2']);
		$fixture->addUser('explicit', 'Explicit allow', groups: ['g2']);
		$fixture->addUser('group-grant', 'Group grant', groups: ['g2', 'readers']);
		$fixture->addUser('outside-scope', 'Outside intersected scopes', groups: ['g2', 'restricted']);
		$fixture->addUser('inside-scope', 'In both scopes', groups: ['g2', 'restricted']);
		$fixture->addUser('empty-scope', 'Empty personal scope', groups: ['g2']);
		$fixture->addUser('formerly-enabled', 'Formerly enabled', groups: ['g1', 'g2']);
		$fixture->addUser('guest', 'Guest', groups: ['g2']);
		$fixture->addUser('disabled', 'Disabled', enabled: false, groups: ['g2']);
		$fixture->config->user['whole-deny'][GrantPolicy::APP]['deny_module_notes'] = 'unexpected';
		$fixture->config->user['explicit'][GrantPolicy::APP]['grant_notes_read'] = '1';
		$db->beginTransaction();
		$life->put('readers', GroupLifeMapper::ACTIVE, str_repeat('a', 32), '1');
		$grants->replaceGroup('readers', ['notes' => ['read']]);
		$groupScopes->replace('restricted', 'notes', ['2'], '1');
		$personal->replace('outside-scope', 'notes', ['1'], '1');
		$personal->replace('inside-scope', 'notes', ['1', '2'], '1');
		$personal->replace('empty-scope', 'notes', [], '1');
		$db->commit();
		$reported = array_column($read->affected('notes', ['g1'], ['g1', 'g2']), 'uid');
		self::assertCount(510, $reported);
		self::assertContains('inside-scope', $reported);
	}
}
