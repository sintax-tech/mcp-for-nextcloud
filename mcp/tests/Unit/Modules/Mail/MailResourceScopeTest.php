<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use PHPUnit\Framework\TestCase;

/** Every operation asks the live policy snapshot before it can inspect a native Mail resource. */
final class MailResourceScopeTest extends TestCase {
	/** @return void an unreadable scope stops before any resource-dependent decision */
	public function testAnUnreadablePolicyNeverLooksLikeAnUnrestrictedAccount(): void {
		$reader = $this->createMock(ScopeReader::class);
		$reader->expects($this->once())->method('assertReadable')->with('alice', 'mail')->willThrowException(new PolicyUnavailable());
		$reader->expects($this->never())->method('inScope');
		$this->expectException(PolicyUnavailable::class);
		(new MailResourceScope($reader))->allowsAccount('alice', 12);
	}

	/** @return void exact account identity is re-read on each call; no decision survives a revocation */
	public function testARevocationIsVisibleToTheNextOperation(): void {
		$allowed = true;
		$reader = $this->createMock(ScopeReader::class);
		$reader->expects($this->exactly(2))->method('assertReadable')->with('alice', 'mail');
		$reader->expects($this->exactly(2))->method('inScope')->with('alice', 'mail', 'account:12')
			->willReturnCallback(static function () use (&$allowed): bool { return $allowed; });
		$scope = new MailResourceScope($reader);
		self::assertTrue($scope->allowsAccount('alice', 12));
		$allowed = false;
		self::assertFalse($scope->allowsAccount('alice', 12));
	}
}
