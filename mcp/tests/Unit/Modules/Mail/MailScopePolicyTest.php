<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Policy\{ScopeInactive, ScopeItemsInaccessible};
use OCA\Mcp\Access\ResourceScope\ScopeActivation;
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailScopeAccounts, ScopedMailGateway};
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailApp;
use PHPUnit\Framework\TestCase;

/** The real policy writer and operation snapshot narrow native accounts with no migration of existing families. */
final class MailScopePolicyTest extends TestCase {
	/** @return void a closed family refuses a save without changing the policy */
	public function testTheClosedBarrierDoesNotAcceptAScope(): void {
		$fx = new ScopeFixture($this);
		$before = $fx->snapshot();
		try {
			$fx->writer(false)->setResourceScope($fx->revision(), 'root', 'alice', 'mail', ['account:11']);
			self::fail('Closed Mail scope was accepted');
		} catch (ScopeInactive) { self::assertSame($before, $fx->snapshot()); }
	}

	/** @return void scope changes apply on the next operation; empty denies all, null restores native ownership */
	public function testTypedScopeUsesTheRealWriterAndAnOperationSnapshot(): void {
		$fx = new ScopeFixture($this);
		$app = (new FakeMailApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')
			->withAccount(22, 'alice', 'Home', 'home@example.com')->withAccount(33, 'bob', 'Other', 'bob@example.com');
		$writer = $fx->writer(true, $fx->enumerator(new MailScopeAccounts($app)), new ScopeActivation(['files' => true, 'calendar' => true, 'tasks' => true, 'deck' => true, 'mail' => true]));
		$policy = $fx->policy($writer);
		$accounts = new ScopedMailGateway(new MailGateway($app), new MailResourceScope($policy));
		$seen = fn (): array => array_column($accounts->accounts('alice'), 'id');
		self::assertSame([11, 22], $policy->within('alice', $seen));
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'files', [$fx->projects]);
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'calendar', ['11']);
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'tasks', []);
		$before = $fx->scopes->forUser('alice');
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', ['account:11']);
		self::assertSame([11], $policy->within('alice', $seen));
		self::assertSame(['account:11'], $fx->scopes->forUser('alice')['mail']['items']);
		$after = $fx->scopes->forUser('alice'); unset($after['mail']);
		self::assertSame($before, $after, 'Files, Calendar and Tasks rows remain byte-identical');
		$policy->within('alice', function () use ($seen, $writer, $fx): void {
			self::assertSame([11], $seen());
			$writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', []);
			self::assertSame([11], $seen(), 'one operation never mixes scope revisions');
		});
		self::assertSame([], $policy->within('alice', $seen));
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', null);
		self::assertSame([11, 22], $policy->within('alice', $seen));
		$before = $fx->snapshot();
		try {
			$writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', ['account:33']);
			self::fail('Foreign account was accepted');
		} catch (ScopeItemsInaccessible) { self::assertSame($before, $fx->snapshot()); }
		$receipt = $writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', ['account:22']);
		self::assertSame([22], $policy->within('alice', $seen));
		$writer->restoreReceipt((string)$receipt['receiptId'], $receipt['revision'], 'root');
		self::assertSame([11, 22], $policy->within('alice', $seen));
	}
	/** @return void writer and Undo validate exact native pairs and preserve the account as context only */
	public function testTheRealWriterAndUndoRetainAnExactFolderSelection(): void {
		$fx = new ScopeFixture($this);
		$app = (new FakeMailApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')
			->withMailbox(11, ['id' => 9, 'name' => 'INBOX'])->withMailbox(11, ['id' => 10, 'name' => 'INBOX/Private']);
		$writer = $fx->writer(true, $fx->enumerator(new MailScopeAccounts($app)), new ScopeActivation());
		$policy = $fx->policy($writer);
		$accounts = new ScopedMailGateway(new MailGateway($app), new MailResourceScope($policy));
		$seen = fn (): array => array_column($accounts->mailboxes('alice', $accounts->ownedAccount('alice', 11)), 'id');
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', ['mailbox:11:9']);
		self::assertSame([9], $policy->within('alice', $seen));
		$receipt = $writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', ['account:11']);
		self::assertSame([9, 10], $policy->within('alice', $seen));
		$writer->restoreReceipt((string)$receipt['receiptId'], $receipt['revision'], 'root');
		self::assertSame([9], $policy->within('alice', $seen));
		$before = $fx->snapshot();
		try { $writer->setResourceScope($fx->revision(), 'root', 'alice', 'mail', ['mailbox:99:9']); self::fail('Forged parent was accepted'); }
		catch (ScopeItemsInaccessible) { self::assertSame($before, $fx->snapshot()); }
	}

}
