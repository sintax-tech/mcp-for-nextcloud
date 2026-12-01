<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\MailObjectScope;
use OCA\Mcp\Modules\Notifications\Integration\MailNotificationScope;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Notifications resolve the Mail-owned scope lazily and never expose arbitrary Mail objects as quotas. */
final class MailNotificationScopeTest extends TestCase {
	/** @return void only the pinned quota subject is allowed to claim the quota object type */
	public function testOnlyQuotaDepletedCanClaimAQuotaObject(): void {
		$port = $this->createMock(MailObjectScope::class);
		$port->expects(self::exactly(3))->method('allows')->willReturnCallback(static fn (string $uid, string $type, string $id): bool => $uid === 'alice' && $type === 'quota' && $id === '11');
		$c = $this->createStub(ContainerInterface::class); $c->method('get')->willReturn($port);
		self::assertTrue(MailNotificationScope::visible($c, 'alice', $this->notification('mail', 'quota_depleted')));
		self::assertFalse(MailNotificationScope::visible($c, 'alice', $this->notification('mail', 'account_delegation')));
		self::assertFalse(MailNotificationScope::visible($c, 'alice', $this->notification('mail', 'future')));
	}

	/** @return void other apps neither resolve the Mail port nor change their native behavior */
	public function testOtherAppsDoNotResolveTheMailPort(): void {
		$c = $this->createMock(ContainerInterface::class); $c->expects(self::never())->method('get');
		foreach (['deck', 'calendar', 'files_sharing', 'Mail', ''] as $app) { self::assertTrue(MailNotificationScope::visible($c, 'alice', $this->notification($app, 'quota_depleted'))); }
	}

	/** @return void missing bindings fail closed rather than silently widening the inbox */
	public function testMissingPortIsUnavailable(): void {
		$c = $this->createMock(ContainerInterface::class); $c->method('get')->willThrowException(new \RuntimeException('Unbound port'));
		$this->expectException(PolicyUnavailable::class);
		MailNotificationScope::visible($c, 'alice', $this->notification('mail', 'quota_depleted'));
	}

	/** @return void a wrong-typed service cannot substitute for the declared policy port */
	public function testWrongPortTypeIsUnavailable(): void {
		$c = $this->createStub(ContainerInterface::class); $c->method('get')->willReturn(new \stdClass());
		$this->expectException(PolicyUnavailable::class);
		MailNotificationScope::visible($c, 'alice', $this->notification('mail', 'quota_depleted'));
	}

	/** @return void policy unavailability propagates to the listing/dismiss adapters unchanged */
	public function testUnavailablePolicyIsNotAnAllowedQuota(): void {
		$port = $this->createStub(MailObjectScope::class); $port->method('allows')->willThrowException(new PolicyUnavailable());
		$c = $this->createStub(ContainerInterface::class); $c->method('get')->willReturn($port);
		$this->expectException(PolicyUnavailable::class);
		MailNotificationScope::visible($c, 'alice', $this->notification('mail', 'quota_depleted'));
	}

	/** @param string $app native app @param string $subject native subject @return INotification opaque synthetic quota */
	private function notification(string $app, string $subject): INotification {
		$n = $this->createStub(INotification::class);
		foreach (['getApp' => $app, 'getSubject' => $subject, 'getObjectType' => 'quota', 'getObjectId' => '11'] as $method => $value) { $n->method($method)->willReturn($value); }
		return $n;
	}
}
