<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Integration\MailScopeAccounts;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailApp;
use PHPUnit\Framework\TestCase;

/** Scope management enumerates native ownership without grants, message queries, IMAP or synchronization. */
final class MailScopeAccountsTest extends TestCase {
	/** @return void enumeration neither returns another user's account nor reads any folder or message */
	public function testEnumerationUsesOnlyTheOwnedNativeAccountList(): void {
		$app = (new FakeMailApp())->withAccount(11, 'alice', 'Personal', 'alice@example.com')
			->withAccount(22, 'bob', 'Other', 'bob@example.com');
		self::assertSame([['id' => '11', 'name' => 'Personal', 'email' => 'alice@example.com']], (new MailScopeAccounts($app))->accounts('alice'));
		self::assertSame(['AccountService::findByUserId'], $app->serviceCalls());
	}

	/** @return void native app unavailability is not shown as an empty successful account list */
	public function testDisabledMailStaysUnavailable(): void {
		$app = new FakeMailApp();
		$app->enabled = false;
		$this->expectException(MailUnavailableException::class);
		(new MailScopeAccounts($app))->accounts('alice');
	}
	/** @return void admin folder candidates use only cached native folders of the actual owner, without IMAP */
	public function testFolderEnumerationVerifiesTheAccountOwner(): void {
		$app = (new FakeMailApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')
			->withAccount(22, 'bob', 'Other', 'bob@example.com')
			->withMailbox(11, ['id' => 9, 'name' => 'INBOX'])->withMailbox(22, ['id' => 10, 'name' => 'Foreign']);
		$source = new MailScopeAccounts($app);
		self::assertSame([['id' => '9', 'accountId' => '11', 'name' => 'INBOX']], $source->folders('alice', '11'));
		self::assertSame([], $source->folders('alice', '22'));
		foreach ($app->serviceCalls() as $call) { self::assertStringNotContainsString('imap', strtolower($call)); }
	}

}
