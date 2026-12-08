<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\MailScopeResources;
use OCA\Mcp\Access\ResourceScope\NativeMailAccounts;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Native enumeration is independent of saved MCP scope and exposes only owned collection labels. */
final class MailScopeResourcesTest extends TestCase {
	/** @return void candidate identities, names and missing items retain the standard enumeration shape */
	public function testCandidatesAndSavedNamesUseOnlyTheNativeOwnedAccounts(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->method('accounts')->with('alice')->willReturn([
			['id' => '12', 'name' => 'Work', 'email' => 'alice@example.org'],
			['id' => '2', 'name' => '', 'email' => 'alice@example.com'],
		]);
		$source = new MailScopeResources($native);
		$list = $source->candidates('alice', 'mail', null);
		self::assertNull($list['parent']);
		self::assertSame([
			['id' => 'account:12', 'name' => 'Work · alice@example.org', 'path' => null, 'excluded' => false],
			['id' => 'account:2', 'name' => 'alice@example.com', 'path' => null, 'excluded' => false],
		], $list['items']);
		self::assertSame(['account:12' => $list['items'][0]], $source->named('alice', 'mail', ['account:12', 'account:99']));
		self::assertSame(['account:99'], $source->inaccessible('alice', 'mail', ['account:12', 'account:99']));
	}

	/** @return void a flat account family refuses traversal without reading native data */
	public function testParentIsNotAPathOrATreeOfMailboxes(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->expects($this->never())->method('accounts');
		$this->expectException(InvalidArgumentException::class);
		(new MailScopeResources($native))->candidates('alice', 'mail', 'account:12');
	}

	/** @return void malformed mailbox items never reach native enumeration */
	public function testInvalidItemDoesNotBecomeAnInaccessibleButAcceptedItem(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->expects($this->never())->method('accounts');
		$this->expectException(InvalidArgumentException::class);
		(new MailScopeResources($native))->named('alice', 'mail', ['mailbox:12:09']);
	}

	/** @return void the source cannot serve a different scope module */
	public function testAnUnknownModuleFailsClosedEvenForAnEmptySelection(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->expects($this->never())->method('accounts');
		$this->expectException(InvalidArgumentException::class);
		(new MailScopeResources($native))->inaccessible('alice', 'deck', []);
	}

	/** @return void a native failure remains failure, never an empty successful scope */
	public function testNativeUnavailabilityPropagates(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->method('accounts')->willThrowException(new RuntimeException('native source unavailable'));
		$this->expectException(RuntimeException::class);
		(new MailScopeResources($native))->candidates('alice', 'mail', null);
	}

	/** @return void duplicate native ids cannot silently replace one label with another */
	public function testAmbiguousNativeIdentityIsRejected(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->method('accounts')->willReturn([
			['id' => '2', 'name' => 'A', 'email' => 'a@example.com'],
			['id' => '2', 'name' => 'B', 'email' => 'b@example.com'],
		]);
		$this->expectException(\UnexpectedValueException::class);
		(new MailScopeResources($native))->candidates('alice', 'mail', null);
	}
	/** @return void an exact folder is validated against its real parent and never selected by path or prefix */
	public function testFlatCandidatesAndWriterNamesIncludeExactOwnedMailboxes(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->method('accounts')->willReturn([['id' => '12', 'name' => 'Work', 'email' => 'alice@example.org']]);
		$native->method('folders')->with('alice', '12')->willReturn([
			['id' => '9', 'accountId' => '12', 'name' => 'INBOX'],
			['id' => '10', 'accountId' => '12', 'name' => 'INBOX/Private'],
		]);
		$source = new MailScopeResources($native);
		$list = $source->candidates('alice', 'mail', null);
		self::assertSame(['account:12', 'mailbox:12:9', 'mailbox:12:10'], array_column($list['items'], 'id'));
		self::assertSame('Work · alice@example.org / INBOX', $list['items'][1]['name']);
		self::assertSame(['mailbox:12:9'], array_keys($source->named('alice', 'mail', ['mailbox:12:9'])));
		self::assertSame(['mailbox:99:9'], $source->inaccessible('alice', 'mail', ['mailbox:99:9']));
	}

	/** @return void a malformed native relationship is not silently relabeled under another account */
	public function testMismatchedNativeFolderParentFailsClosed(): void {
		$native = $this->createMock(NativeMailAccounts::class);
		$native->method('accounts')->willReturn([['id' => '12', 'name' => 'Work', 'email' => 'alice@example.org']]);
		$native->method('folders')->willReturn([['id' => '9', 'accountId' => '99', 'name' => 'Private']]);
		$this->expectException(\UnexpectedValueException::class);
		(new MailScopeResources($native))->candidates('alice', 'mail', null);
	}

}
