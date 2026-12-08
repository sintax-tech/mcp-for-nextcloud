<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailObjectAccounts};
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailApp;
use PHPUnit\Framework\TestCase;

/** Mail notification objects never turn a restricted account scope into an ownership or delegation bypass. */
final class MailObjectAccountsTest extends TestCase {
	/** @var list<string>|null scope of the current operation */
	private ?array $items = ['account:11'];
	/** Whether policy can be read before native lookup. */
	private bool $available = true;
	/** Native owned-account boundary, recording all calls. */
	private FakeMailApp $app;
	/** Object port using the same operation policy as the account gate. */
	private MailObjectAccounts $objects;

	/** @return void two own accounts and a foreign account deliberately named in a malformed policy fixture */
	protected function setUp(): void {
		$this->app = (new FakeMailApp())->withAccount(11, 'alice', 'Selected', 'alice@example.com')
			->withAccount(12, 'alice', 'Hidden', 'hidden@example.com')->withAccount(13, 'bob', 'Foreign', 'bob@example.com');
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('assertReadable')->willReturnCallback(function (): void { if (!$this->available) { throw new PolicyUnavailable(); } });
		$policy->method('scopeItems')->willReturnCallback(function (): ?array { if (!$this->available) { throw new PolicyUnavailable(); } return $this->items; });
		$policy->method('inScope')->willReturnCallback(fn (string $uid, string $module, string $id): bool => $this->items === null || in_array($id, $this->items, true));
		$this->objects = new MailObjectAccounts(new MailResourceScope($policy), $policy, new MailGateway($this->app));
	}

	/** @return void native ownership narrows the selected canonical account and other shapes cannot be repaired */
	public function testRestrictedQuotaRequiresAnAdmittedAndNativeOwnedAccount(): void {
		self::assertTrue($this->objects->allows('alice', 'quota', '11'));
		foreach (['12', '13', '99', '011', '+11', '11 ', '0', '9223372036854775808'] as $id) { self::assertFalse($this->objects->allows('alice', 'quota', $id), $id); }
		$this->items = ['account:13'];
		self::assertFalse($this->objects->allows('alice', 'quota', '13'), 'a selected foreign account still has no native ownership');
	}

	/** @return void delegation and unknown objects are absent under restriction; unrestricted behavior needs no Mail lookup */
	public function testUnknownObjectsAndEmptySelectionStayClosedUntilUnrestricted(): void {
		foreach (['account_delegation', 'account', 'Quota', '', 'future'] as $type) { self::assertFalse($this->objects->allows('alice', $type, '11')); }
		$this->items = [];
		self::assertFalse($this->objects->allows('alice', 'quota', '11'));
		$this->app->journal->exchangeArray([]);
		$this->items = null;
		self::assertTrue($this->objects->allows('alice', 'account_delegation', 'foreign'));
		self::assertTrue($this->objects->allows('alice', 'quota', 'invalid'));
		self::assertSame([], $this->app->journal->getArrayCopy());
	}

	/** @return void an unreadable policy is never interpreted as an unrestricted object */
	public function testUnavailablePolicyStopsBeforeAnyNativeExistenceLookup(): void {
		$this->available = false;
		$this->expectException(PolicyUnavailable::class);
		try { $this->objects->allows('alice', 'quota', '11'); }
		finally { self::assertSame([], $this->app->journal->getArrayCopy()); }
	}

	/** @return void failure to read native ownership is unavailable rather than an absent or visible quota */
	public function testNativeOwnershipFailureIsUnavailable(): void {
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn(['account:11']);
		$policy->method('inScope')->willReturn(true);
		$accounts = $this->createStub(MailGateway::class);
		$accounts->method('ownedAccount')->willThrowException(new \RuntimeException('Native storage unavailable'));
		$this->expectException(PolicyUnavailable::class);
		(new MailObjectAccounts(new MailResourceScope($policy), $policy, $accounts))->allows('alice', 'quota', '11');
	}

	/** @return void a stale quota for disabled or unsupported Mail is absent without making the inbox unavailable */
	public function testDisabledMailMakesItsQuotaAbsent(): void {
		$this->app->enabled = false;
		self::assertFalse($this->objects->allows('alice', 'quota', '11'));
		self::assertSame([], $this->app->journal->getArrayCopy());
	}
}
