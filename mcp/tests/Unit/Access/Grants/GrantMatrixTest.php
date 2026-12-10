<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants;

use OCA\Mcp\Tests\Unit\Access\Grants\MatrixFixture;

use OCA\Mcp\Tests\Unit\InMemoryConfig;
use InvalidArgumentException;
use OCA\Mcp\Access\Grants\GrantMatrix;
use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Modules\News\Integration\NewsCapabilities;
use PHPUnit\Framework\TestCase;

final class GrantMatrixTest extends TestCase {
	private MatrixFixture $fx;

	protected function setUp(): void {
		$this->fx = new MatrixFixture($this);
		for ($i = 1; $i <= 120; $i++) {
			$this->fx->addUser(sprintf('u%03d', $i), sprintf('User %03d', $i), sprintf('user%03d@example.com', $i), true, $i % 3 === 0 ? ['sales'] : []);
		}
		$this->fx->addUser('ana', 'Ana Souza', 'ana.souza@corp.example', true, ['sales']);
		$this->fx->addUser('bruno', 'Bruno Lima', 'b.lima@corp.example', false);
	}

	public function testNewsCompatibilityHidesTheCatalogAndPreservesSavedGrants(): void {
		$this->fx->enabledApps[] = 'news';
		$this->fx->config->user['ana']['mcp']['grant_news_read'] = '1';
		$cases = [
			['30.0.0', true, 'news_version', false],
			['29.0.0', false, 'news_api', false],
			['28.6.9', true, null, false],
			['28.7.0', true, null, true],
			['29.0.0', true, null, true],
		];
		foreach ($cases as [$version, $shape, $reason, $available]) {
			$this->fx->appVersions['news'] = $version;
			$apps = $this->createStub(\OCP\App\IAppManager::class);
			$apps->method('getAppVersion')->willReturn($version);
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$probe = new NewsCapabilities($apps, 35, static fn (): bool => $shape);
			$page = $this->fx->matrix($probe)->page('Ana Souza', '', 1);
			self::assertSame($available, $probe->native());
			self::assertSame($reason, $page['newsIncompatibility']);
			self::assertSame($reason === 'news_version' ? $version : null, $page['newsUnsupportedVersion']);
			self::assertSame($available, $page['appsEnabled']['news']);
			self::assertSame($available, $page['users'][0]['appsEnabled']['news']);
			self::assertSame(['read'], $page[$available ? 'catalog' : 'unavailableCatalog']['news']);
			self::assertTrue($page['users'][0]['grants']['news']['read']);
		}
	}

	public function testCalendarCatalogOffersEveryOperationWithoutAnySelftest(): void {
		self::assertSame(['read', 'create', 'edit', 'move', 'delete', 'transfer', 'availability', 'external_guests'], $this->fx->matrix()->page('', '', 1)['catalog']['calendar']);
	}

	public function testCalendarWritesAreDeniedByDefault(): void {
		$grants = $this->fx->matrix()->page('', '', 1)['users'][0]['grants']['calendar'];
		self::assertTrue($grants['read']);
		foreach (['create', 'edit', 'move', 'delete', 'transfer', 'availability', 'external_guests'] as $operation) {
			self::assertFalse($grants[$operation], $operation);
		}
	}

	public function testContactsAndCoreTasksColumnsAreOffByDefault(): void {
		$this->fx->enabledApps[] = 'contacts';
		$this->fx->enabledApps[] = 'dav';
		$page=$this->fx->matrix()->page('', '', 1);
		foreach (['contacts','tasks'] as $module) {
			self::assertSame(['read','create','edit','delete'], $page['catalog'][$module]);
			self::assertTrue($page['users'][0]['grants'][$module]['read']);
			foreach (['create','edit','delete'] as $operation) { self::assertFalse($page['users'][0]['grants'][$module][$operation]); }
		}
	}

	public function testPagesOfFiftyWithOffsetHasMoreAndTotal(): void {
		$first = $this->fx->matrix()->page('', '', 1);
		$this->assertCount(GrantMatrix::PAGE_SIZE, $first['users']);
		$this->assertTrue($first['hasMore']);
		$this->assertSame(122, $first['total']);
		$this->assertSame(['', GrantMatrix::PAGE_SIZE + 1, 0], $this->fx->searches[0]);
		$last = $this->fx->matrix()->page('', '', 3);
		$this->assertCount(22, $last['users']);
		$this->assertFalse($last['hasMore']);
		$this->assertSame(['', GrantMatrix::PAGE_SIZE + 1, 100], $this->fx->searches[1]);
	}

	public function testSearchMatchesEmailButNeverReturnsIt(): void {
		$page = $this->fx->matrix()->page('corp.example', '', 1);
		$this->assertSame(['ana', 'bruno'], array_column($page['users'], 'uid'));
		$this->assertNull($page['total']);
		$this->assertFalse($page['hasMore']);
		$json = json_encode($page);
		$this->assertStringNotContainsString('@', $json);
		$this->assertStringNotContainsString('corp.example', $json);
		$this->assertSame(['uid', 'displayName', 'enabled', 'appsEnabled', 'eligible', 'connected', 'grants', 'origins', 'scope'], array_keys($page['users'][0]));
	}

	public function testGroupFilterUsesGroupMembersAndGroupSize(): void {
		$page = $this->fx->matrix()->page('', 'sales', 1);
		$this->assertSame(41, $page['total']);
		$this->assertCount(41, $page['users']);
		$this->assertContains('ana', array_column($page['users'], 'uid'));
		$filtered = $this->fx->matrix()->page('Ana', 'sales', 1);
		$this->assertSame(['ana'], array_column($filtered['users'], 'uid'));
		$this->assertNull($filtered['total']);
		$this->assertSame([['id' => 'sales', 'displayName' => 'Sales'], ['id' => 'admin', 'displayName' => 'Admin']], $page['groups']);
	}

	public function testDisabledUserIsFlagged(): void {
		$bruno = $this->fx->matrix()->page('bruno', '', 1)['users'][0];
		$this->assertFalse($bruno['enabled']);
		$this->assertTrue($this->fx->matrix()->page('ana', '', 1)['users'][0]['enabled']);
	}

	public function testStateIsLoadedInBatchWithPolicyDefaults(): void {
		$this->fx->policy->setEligible('ana', true);
		$this->fx->policy->setGrant('ana', 'notes', 'edit', true);
		$this->fx->config->batchCalls = 0;
		$page = $this->fx->matrix()->page('', '', 1);
		$this->assertSame(2 + count(GrantCatalog::CATALOG) + array_sum(array_map('count', GrantCatalog::CATALOG)), $this->fx->config->batchCalls);
		$ana = array_column($page['users'], null, 'uid')['ana'];
		$this->assertTrue($ana['eligible']);
		$this->assertTrue($ana['grants']['notes']['edit']);
		$this->assertTrue($ana['grants']['files']['read']);
		$this->assertFalse($ana['grants']['files']['edit']);
		$this->assertFalse($ana['connected']);
	}

	public function testCatalogAppsAndService(): void {
		$page = $this->fx->matrix()->page('', '', 1);
		$this->assertSame(['files' => GrantCatalog::CATALOG['files'], 'notes' => GrantCatalog::CATALOG['notes'], 'calendar' => GrantCatalog::CATALOG['calendar'], 'people' => GrantCatalog::CATALOG['people'], 'logs' => ['read'], 'routines' => ['prepare', 'meeting', 'mailtask']], $page['catalog']);
		$this->assertSame(\OCA\Mcp\Tests\Unit\Tools\Forms\FormsCatalogExpectation::apps(['files' => true, 'notes' => true, 'deck' => false, 'calendar' => true, 'talk' => false, 'contacts' => false, 'tasks' => false, 'people' => true, 'logs' => true, 'mail' => false, 'tables' => false]) + ['polls' => false, 'collectives' => false, 'activity' => false, 'notifications' => false, 'availability' => false, 'status' => false, 'routines' => true, 'news' => false], $page['appsEnabled']);
		$this->assertFalse($page['serviceEnabled']);
	}

	/**
	 * The matrix renders whatever the catalog says, so every new files operation becomes a column with no
	 * template change at all, and each starts denied like every operation but read.
	 */
	public function testTheNewFilesRestoreColumnArrivesWithTheCatalog(): void {
		$page = $this->fx->matrix()->page('', '', 1);
		$this->assertSame(['read', 'edit', 'create', 'move', 'move_across', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites', 'office_edit', 'import_url'], $page['catalog']['files']);
		$this->assertNotSame([], $page['users']);
		foreach ($page['users'] as $user) {
			foreach (['restore', 'create', 'move', 'share', 'link', 'move_across', 'favorites'] as $operation) {
				$this->assertArrayHasKey($operation, $user['grants']['files']);
				$this->assertFalse($user['grants']['files'][$operation], "$operation nasce desligado");
			}
		}
		$this->fx->policy->setGrant($page['users'][0]['uid'], 'files', 'restore', true);
		$this->assertTrue($this->fx->matrix()->page('', '', 1)['users'][0]['grants']['files']['restore']);
	}

	/** Sharing with people and public links are two separate columns, so a link can be granted alone. */
	public function testShareAndLinkColumnsAreIndependent(): void {
		$uid = $this->fx->matrix()->page('', '', 1)['users'][0]['uid'];
		$this->fx->policy->setGrant($uid, 'files', 'share', true);
		$grants = $this->fx->matrix()->page('', '', 1)['users'][0]['grants']['files'];
		$this->assertTrue($grants['share']);
		$this->assertFalse($grants['link'], 'o link público não vem junto com o compartilhamento interno');
	}

	public function testCalendarWriteGrantsAreOfferedAndStoredGrantsRemain(): void {
		$this->fx->policy->setGrant('bruno', 'calendar', 'create', true);

		$page = $this->fx->matrix()->page('Bruno', '', 1);

		$this->assertSame(GrantCatalog::CATALOG['calendar'], $page['catalog']['calendar']);
		$this->assertTrue($page['users'][0]['grants']['calendar']['create']);
	}

	public function testMissingOptionalAppsAreOmittedWhileTheirGrantsRemainStored(): void {
		$this->fx->enabledApps = [];
		$this->fx->policy->setGrant('bruno', 'notes', 'edit', true);

		$page = $this->fx->matrix()->page('Bruno', '', 1);

		// People and logs come with the core, so they stay whatever optional app is missing.
		$this->assertSame(['files' => GrantCatalog::CATALOG['files'], 'people' => GrantCatalog::CATALOG['people'], 'logs' => GrantCatalog::CATALOG['logs'], 'routines' => ['prepare', 'meeting', 'mailtask']], $page['catalog']);
		$this->assertSame(\OCA\Mcp\Tests\Unit\Tools\Forms\FormsCatalogExpectation::apps(['files' => true, 'notes' => false, 'deck' => false, 'calendar' => false, 'talk' => false, 'contacts' => false, 'tasks' => false, 'people' => true, 'logs' => true, 'mail' => false, 'tables' => false]) + ['polls' => false, 'collectives' => false, 'activity' => false, 'notifications' => false, 'availability' => false, 'status' => false, 'routines' => true, 'news' => false], $page['appsEnabled']);
		$this->assertTrue($page['users'][0]['grants']['notes']['edit']);
	}

	/** A Talk older than the supported minimum is a missing app for the matrix: no column, no per-user availability. */
	public function testAnOptionalAppInAnUnsupportedVersionIsOmittedLikeAMissingOne(): void {
		$this->fx->enabledApps = ['spreed', 'deck'];
		$this->fx->appVersions = ['spreed' => '21.0.4', 'deck' => '1.15.10'];
		$this->fx->policy->setGrant('bruno', 'talk', 'reply', true);

		$page = $this->fx->matrix()->page('Bruno', '', 1);

		$this->assertArrayNotHasKey('talk', $page['catalog']);
		$this->assertArrayHasKey('deck', $page['catalog']);
		$this->assertFalse($page['appsEnabled']['talk']);
		$this->assertFalse($page['users'][0]['appsEnabled']['talk']);
		$this->assertTrue($page['users'][0]['appsEnabled']['deck']);
		$this->assertTrue($page['users'][0]['grants']['talk']['reply'], 'the saved permission is kept for when Talk is updated');
	}

	public function testRestrictedAppIsUnavailableForUsersWithoutClearingTheirGrant(): void {
		$this->fx->appUsers['notes'] = ['ana'];
		$this->fx->policy->setGrant('bruno', 'notes', 'edit', true);

		$ana = $this->fx->matrix()->page('Ana', '', 1)['users'][0];
		$bruno = $this->fx->matrix()->page('Bruno', '', 1)['users'][0];

		$this->assertSame('ana', $ana['uid']);
		$this->assertTrue($ana['appsEnabled']['notes'], json_encode($ana['appsEnabled']));
		$this->assertFalse($bruno['appsEnabled']['notes']);
		$this->assertTrue($bruno['grants']['notes']['edit']);
	}

	public function testRejectsBadInput(): void {
		foreach ([['', '', 0], ['', '', GrantMatrix::MAX_PAGE + 1], [str_repeat('a', 101), '', 1], ['', 'ghosts', 1]] as [$search, $group, $page]) {
			try {
				$this->fx->matrix()->page($search, $group, $page);
				$this->fail("accepted $search/$group/$page");
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	/** The eligible/connected filters page over flagged users only, keep search and group, and know the exact total. */
	public function testFiltersPageOverFlaggedUsersOnly(): void {
		foreach (['u003', 'u006', 'u010', 'ana', 'bruno'] as $uid) {
			$this->fx->policy->setEligible($uid, true);
		}
		$this->fx->policy->setConnected('ana', true);
		$this->fx->policy->setConnected('u010', true);
		$eligible = $this->fx->matrix()->page('', '', 1, 'eligible');
		$this->assertSame(['ana', 'bruno', 'u003', 'u006', 'u010'], array_column($eligible['users'], 'uid'));
		$this->assertSame(5, $eligible['total']);
		$this->assertFalse($eligible['hasMore']);
		$this->assertSame([], $this->fx->searches, 'a filtered page never searches the whole user base');
		$this->assertSame(['ana', 'u003', 'u006'], array_column($this->fx->matrix()->page('', 'sales', 1, 'eligible')['users'], 'uid'));
		$this->assertSame(['bruno'], array_column($this->fx->matrix()->page('b.lima', '', 1, 'eligible')['users'], 'uid'));
		$connected = $this->fx->matrix()->page('', '', 1, 'connected');
		$this->assertSame(['ana', 'u010'], array_column($connected['users'], 'uid'));
		$this->assertSame(2, $connected['total']);
		$this->assertSame([], $this->fx->matrix()->page('', '', 2, 'connected')['users']);
	}

	/** The connected filter uses the status card's definition: eligible and connected, so a stray connected flag is not listed. */
	public function testConnectedFilterRequiresEligibility(): void {
		$this->fx->policy->setEligible('ana', true);
		$this->fx->policy->setConnected('ana', true);
		$this->fx->policy->setConnected('bruno', true);
		$connected = $this->fx->matrix()->page('', '', 1, 'connected');
		$this->assertSame(['ana'], array_column($connected['users'], 'uid'));
		$this->assertSame(1, $connected['total']);
	}

	/**
	 * T10: a user eligible only through a group is in the eligible filter and its total before any page, an individual
	 * Deny removes them, a member of two granting groups counts once; the row shows the group as the origin.
	 */
	public function testGroupEligibilityIsInTheFiltersAndTotalsBeforeAnyPage(): void {
		$this->fx->groups['team'] = ['ana', 'bruno', 'u004'];
		$this->fx->groups['staff'] = ['ana', 'u005'];
		$this->fx->config->groupBackends = [$this->fx->backend()];
		InMemoryConfig::groupPolicy($this->fx->policyConfig, 'team', ['_system' => ['eligible']]);
		InMemoryConfig::groupPolicy($this->fx->policyConfig, 'staff', ['_system' => ['eligible']]);
		$this->fx->policy->setEligible('bruno', false);
		$this->fx->policy->setEligible('u003', true);
		$this->fx->policy->setConnected('u004', true);
		$this->fx->policy->setConnected('bruno', true);
		$eligible = $this->fx->matrix()->page('', '', 1, 'eligible');
		$this->assertSame(['ana', 'u003', 'u004', 'u005'], array_column($eligible['users'], 'uid'));
		$this->assertSame(4, $eligible['total']);
		$this->assertSame(['ana', 'u003'], array_column($this->fx->matrix()->page('', 'sales', 1, 'eligible')['users'], 'uid'));
		$connected = $this->fx->matrix()->page('', '', 1, 'connected');
		$this->assertSame(['u004'], array_column($connected['users'], 'uid'), 'bruno switched it on, but his Deny wins');
		$this->assertSame(1, $connected['total']);
		$rows = array_column($eligible['users'], null, 'uid');
		$this->assertTrue($rows['ana']['eligible']);
		$this->assertSame(['source' => 'group', 'groupIds' => ['staff', 'team']], $rows['ana']['origins']['eligible']);
		$this->assertSame(['source' => 'individual_allow', 'groupIds' => []], $rows['u003']['origins']['eligible']);
	}

	public function testFilterPagesOfFifty(): void {
		for ($i = 1; $i <= 60; $i++) {
			$this->fx->policy->setEligible(sprintf('u%03d', $i), true);
		}
		$first = $this->fx->matrix()->page('', '', 1, 'eligible');
		$this->assertCount(GrantMatrix::PAGE_SIZE, $first['users']);
		$this->assertTrue($first['hasMore']);
		$this->assertSame(60, $first['total']);
		$second = $this->fx->matrix()->page('', '', 2, 'eligible');
		$this->assertSame(['u051', 'u052', 'u053', 'u054', 'u055', 'u056', 'u057', 'u058', 'u059', 'u060'], array_column($second['users'], 'uid'));
		$this->assertFalse($second['hasMore']);
	}

	public function testRejectsUnknownFilterAndGroup(): void {
		foreach ([['', 'nope'], ['ghosts', 'eligible'], ['', 'disabled']] as [$group, $filter]) {
			try {
				$this->fx->matrix()->page('', $group, 1, $filter);
				$this->fail("accepted $group/$filter");
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	/**
	 * The logs column is offered for the users who pass the role gate only: an administrator or a member of a listed
	 * group gets a checkbox that starts off, everybody else a locked cell, and the saved grant is kept either way.
	 */
	public function testTheLogsColumnIsOpenOnlyToUsersWhoPassTheRoleGate(): void {
		$this->fx->groups['admin'][] = 'ana';
		$this->fx->addUser('tina', 'Tina TI', 'tina@corp.example', true, ['ti']);
		$this->fx->policy->setGrant('u001', 'logs', 'read', true);
		$rows = array_column($this->fx->matrix()->page('', '', 1)['users'], null, 'uid');
		$this->assertTrue($rows['ana']['appsEnabled']['logs']);
		$this->assertFalse($rows['ana']['grants']['logs']['read']);
		$this->assertFalse($rows['tina']['appsEnabled']['logs']);
		$this->assertFalse($rows['u001']['appsEnabled']['logs']);
		$this->assertTrue($rows['u001']['grants']['logs']['read']);

		$this->fx->logsAccess()->setGroups(['ti']);
		$rows = array_column($this->fx->matrix()->page('', '', 1)['users'], null, 'uid');
		$this->assertTrue($rows['tina']['appsEnabled']['logs']);
		$this->assertFalse($rows['u002']['appsEnabled']['logs']);
	}

	/** With the log in syslog, errorlog or systemd there is nothing to read: the column goes away, the grants stay. */
	public function testWithoutAFileLogTheLogsColumnIsOmitted(): void {
		$this->fx->config->system['log_type'] = 'syslog';
		$this->fx->groups['admin'][] = 'ana';
		$page = $this->fx->matrix()->page('', '', 1);
		$this->assertArrayNotHasKey('logs', $page['catalog']);
		$this->assertFalse($page['appsEnabled']['logs']);
		$this->assertFalse(array_column($page['users'], null, 'uid')['ana']['appsEnabled']['logs']);
	}
}
