<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Deletion\OccurrenceCancellationPolicy;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/** A saved Full level is a set of earlier grants; adding occurrence cancellation must never expand it on upgrade. */
final class OccurrenceCancelGrantTest extends TestCase {
	/** Every Calendar operation available before occurrence cancellation, including the independent recurrence/subscription grants. */
	private const EARLIER = ['read', 'create', 'edit', 'move', 'delete', 'transfer', 'availability', 'recurrence', 'subscriptions', 'occurrence.edit'];

	/** @return void The new literal operation is cataloged and a fresh installation leaves it denied without writing policy. */
	public function testOccurrenceCancellationIsCatalogedAndStartsDenied(): void {
		self::assertSame('occurrence.delete', OccurrenceCancellationPolicy::OPERATION);
		self::assertSame([...self::EARLIER, 'occurrence.delete', 'series.split', 'external_guests'], GrantCatalog::CATALOG['calendar']);
		self::assertFalse(GrantPolicy::defaultGranted('calendar', 'occurrence.delete'));
		$data = new InMemoryConfig();
		$policy = InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore());
		self::assertFalse($policy->granted('alice', 'calendar', 'occurrence.delete'));
		self::assertSame([], $data->user);
	}

	/** @return void Users and groups with all earlier grants keep them, gain no occurrence cancellation grant and are not rewritten by reads. */
	public function testSavedFullUserAndGroupDoNotAcquireOccurrenceCancellation(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (self::EARLIER as $operation) { $policy->setGrant('alice', 'calendar', $operation, true); }
		InMemoryConfig::groupPolicy($config, 'team', ['calendar' => self::EARLIER]);
		$db = InMemoryConfig::groupDatabase($config)->dbal;
		$rows = $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation');
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		$state = $policy->forUsers(['alice', 'bob']);
		foreach (['alice', 'bob'] as $uid) {
			foreach (self::EARLIER as $operation) { self::assertTrue($policy->granted($uid, 'calendar', $operation), $uid . ' ' . $operation); }
			self::assertArrayHasKey('occurrence.delete', $state[$uid]['grants']['calendar']);
			self::assertFalse($state[$uid]['grants']['calendar']['occurrence.delete']);
			self::assertFalse($policy->granted($uid, 'calendar', 'occurrence.delete'));
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
	}

	/** @return void An explicit occurrence cancellation grant does not imply the delete or recurrence permissions that the operation also requires. */
	public function testExplicitOccurrenceGrantDoesNotImplyItsPrerequisites(): void {
		$data = new InMemoryConfig();
		$policy = InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'calendar', 'occurrence.delete', true);
		self::assertTrue($policy->granted('alice', 'calendar', 'occurrence.delete'));
		self::assertFalse($policy->granted('alice', 'calendar', 'delete'));
		self::assertFalse($policy->granted('alice', 'calendar', 'recurrence'));
		self::assertFalse($policy->granted('bob', 'calendar', 'occurrence.delete'));
		$policy->setGrant('alice', 'calendar', 'occurrence.delete', false);
		self::assertFalse($policy->granted('alice', 'calendar', 'occurrence.delete'));
	}

	/** @return void An explicit group grant reaches only members and an individual deny still overrides it. */
	public function testExplicitGroupGrantKeepsMembershipAndDenySemantics(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		InMemoryConfig::groupPolicy($config, 'team', ['calendar' => ['occurrence.delete']]);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		self::assertTrue($policy->granted('bob', 'calendar', 'occurrence.delete'));
		self::assertFalse($policy->granted('alice', 'calendar', 'occurrence.delete'));
		$policy->setGrant('bob', 'calendar', 'occurrence.delete', false);
		self::assertFalse($policy->granted('bob', 'calendar', 'occurrence.delete'));
	}

	/** @return void Future explicit selection of Full offers the new operation; lower levels keep their existing scope. */
	public function testOnlyFutureFullSelectionOffersOccurrenceCancellation(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/admin/access/levels/calendar.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.calendar = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['read'], $tiers[0]);
		self::assertNotContains('occurrence.delete', $tiers[1]);
		self::assertContains('occurrence.delete', $tiers[2]);
	}
}
