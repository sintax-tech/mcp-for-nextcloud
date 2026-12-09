<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Settings;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyOperationContext;
use OCA\Mcp\Access\Policy\PolicyResolver;
use OCA\Mcp\Access\ResourceScope\ScopeGuard;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Settings\Integration\AppReadAvailability;
use OCA\Mcp\Settings\ReadActivationNotices;
use OCA\Mcp\Settings\ReadActivationRecipients;
use OCA\Mcp\Tests\Unit\Access\Grants\MatrixFixture;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Compares a previously observed app audience with its new native group restriction. */
final class ReadActivationNoticesTest extends TestCase {
	/** The first visit establishes a baseline. Expansion names only the newly admitted default reader. */
	public function testOnlyNewDefaultReadersAreReportedAndTheNoticeReopensAfterANewExpansion(): void {
		$fixture = new MatrixFixture($this);
		foreach (['existing', 'new', 'denied', 'explicit', 'disconnected', 'guest'] as $uid) {
			$fixture->addUser($uid, ucfirst($uid));
		}
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('connectedUsers')->willReturn(array_keys($fixture->users));
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getUserGroupIds')->willReturnCallback(static fn (IUser $user): array => [$user->getUID() === 'existing' ? 'old' : 'added']);
		$guests = $this->createMock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturnCallback(static fn (string $uid): bool => $uid !== 'guest');

		$audience = ['old'];
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturnCallback(static fn (string $app): bool => $app === 'notes');
		$apps->method('getAppRestriction')->willReturnCallback(static function () use (&$audience): array {
			return $audience;
		});
		$writer = $fixture->writer();
		$scope = ScopeGuard::read($this->createMock(ResourceScopeMapper::class), null);
		$resolver = $this->createMock(PolicyResolver::class);
		$beforeRead = null;
		$resolver->method('beginMany')->willReturnCallback(static function (array $uids, bool $observe) use (&$audience, &$beforeRead, $writer, $scope): array {
			self::assertFalse($observe);
			$interleaved = $beforeRead;
			$beforeRead = null;
			$interleaved?->__invoke();
			$contexts = [];
			foreach ($uids as $uid) {
				$raw = ['eligible' => ['present' => true, 'value' => '1']];
				if ($uid !== 'disconnected') {
					$raw['connected'] = ['present' => true, 'value' => '1'];
				}
				if ($uid === 'denied') {
					$raw['deny_module_notes'] = ['present' => true, 'value' => '0'];
				}
				if ($uid === 'explicit') {
					$raw['grant_notes_read'] = ['present' => true, 'value' => '1'];
				}
				$enabled = in_array($uid === 'existing' ? 'old' : 'added', $audience, true);
				$contexts[$uid] = new PolicyOperationContext('0', $writer, $raw, [], true, true, ['notes' => $enabled], false, false, $scope);
			}
			return $contexts;
		});
		$config = $fixture->appConfig->worker($this);
		$store = new ReviewNoticeStore($config, $writer);
		$tracker = new ReadActivationNotices($config, new AppReadAvailability($apps),
			new ReadActivationRecipients($policy, $resolver, $fixture->userManager(), $groups, $guests), $store, $writer, new NullLogger());
		$tracker->refresh();
		self::assertNull($store->get(ReadActivationNotices::NOTICE));

		$audience = ['old', 'added'];
		$beforeRead = static fn () => $tracker->observe('notes', enabled: true);
		$tracker->refresh();
		$notice = ['items' => [['uid' => 'new', 'name' => 'New', 'module' => 'notes', 'app' => 'notes']], 'total' => 1];
		self::assertSame($notice, $store->get(ReadActivationNotices::NOTICE));
		$tracker->observe('notes', enabled: true);
		self::assertSame($notice, $store->get(ReadActivationNotices::NOTICE));
		$store->dismiss(ReadActivationNotices::NOTICE);
		$tracker->refresh();
		self::assertNull($store->get(ReadActivationNotices::NOTICE));

		$audience = ['old'];
		$tracker->observe('notes', enabled: true);
		self::assertNull($store->get(ReadActivationNotices::NOTICE));
		$audience = ['old', 'added'];
		$tracker->observe('notes', enabled: true);
		self::assertSame($notice, $store->get(ReadActivationNotices::NOTICE));
	}
}
