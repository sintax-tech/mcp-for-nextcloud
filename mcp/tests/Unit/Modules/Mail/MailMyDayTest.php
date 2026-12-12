<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailLinks;
use OCA\Mcp\Modules\Mail\MailMyDay;
use OCA\Mcp\Modules\Mail\Reading\MailMessageSearch;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use stdClass;

/**
 * MailMyDay reads strictly from the Mail app cache: never contacts IMAP, never reads bodies, never changes flags.
 */
final class MailMyDayTest extends TestCase {
	use MyDayMailFixture;

	public function testCacheOnlyUnreadSummaryNeverTouchesImapOrFlags(): void {
		$account = new class () {
			public function getId(): int { return 10; }
		};
		$inbox = new class () {
			public ?int $unseen = 12;
			public function getId(): int { return 100; }
			public function getAccountId(): int { return 10; }
			public function getName(): string { return 'INBOX'; }
			public function getSpecialUse(): string { return '["\\\\Inbox"]'; }
			public function getUnseen(): ?int { return $this->unseen; }
			public function getSelectable(): bool { return true; }
			public function isCached(): bool { return true; }
			public function hasLocks(int $now): bool { return false; }
		};
		$sent = new class () {
			public function getId(): int { return 101; }
			public function getAccountId(): int { return 10; }
			public function getName(): string { return 'Sent'; }
			public function getSpecialUse(): string { return '["\\\\Sent"]'; }
			public function getUnseen(): int { return 99; }
		};

		$msg1 = $this->message(1, 100, "\u{FEFF}Alice\u{202E} Sender", 'alice@example.invalid', "Older\u{E0041} unread", 1700000100);
		$msg2 = $this->message(2, 100, '', 'bob@example.invalid', 'Newest unread', 1700000500);

		$gateway = $this->createMock(MailGateway::class);
		$gateway->method('accounts')->with('alice')->willReturn([['id' => 10]]);
		$gateway->method('ownedAccount')->with('alice', 10)->willReturn($account);

		$messages = $this->createMock(MailMessageGateway::class);
		$messages->expects($this->never())->method('bodyMatches');
		$messages->expects($this->never())->method('thread');
		$messages->method('mailboxes')->with('alice', $account)->willReturn([$inbox, $sent]);
		$messages->method('mailbox')->with('alice', 100)->willReturn($inbox);
		$cacheFails = false;
		$messages->method('messageIds')->willReturnCallback(static function () use (&$cacheFails): array {
			if ($cacheFails) {
				throw new ToolFailure('cache unavailable');
			}
			return [2, 1];
		});
		$messages->method('messages')->willReturn([$msg2, $msg1]);

		$services = $this->createMock(MailServices::class);
		$services->expects($this->never())->method('clientFactory');
		$services->expects($this->never())->method('imapMessageMapper');
		$services->expects($this->never())->method('searchProvider');
		$services->expects($this->never())->method('flagEventClass');
		$services->expects($this->never())->method('deleteEventClass');
		$services->expects($this->never())->method('transmission');
		$services->expects($this->never())->method('outboxService');
		$services->method('newSearchQuery')->willReturn(new class () {
			/** @var list<object> */
			public array $flags = [];
			public function addFlag(object $flag): void { $this->flags[] = $flag; }
			public function setThreaded(bool $threaded): void {}
		});
		$services->method('flag')->willReturn(new stdClass());

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1700001000);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/mail');

		$reader = new MailMyDay(
			$this->access(granted: true, guestAllowed: true),
			$gateway,
			$messages,
			new MailMessageSearch($services, $messages),
			new MailLinks($urls),
			$time,
		);

		$out = $reader->unread('alice', new DateTimeZone('UTC'), 3);
		self::assertNotNull($out);
		self::assertSame(12, $out['unreadCount']);
		self::assertTrue($out['countExact']);
		self::assertTrue($out['truncated']);
		self::assertCount(2, $out['messages']);
		self::assertSame('bob@example.invalid', $out['messages'][0]['sender']);
		self::assertSame('Newest unread', $out['messages'][0]['subject']);
		self::assertSame("\u{FEFF}Alice\u{FFFD} Sender", $out['messages'][1]['sender']);
		self::assertSame("Older\u{FFFD} unread", $out['messages'][1]['subject']);

		$cacheFails = true;
		$partial = $reader->unread('alice', new DateTimeZone('UTC'), 3);
		self::assertSame(12, $partial['unreadCount']);
		self::assertTrue($partial['countExact']);
		self::assertTrue($partial['messagesPartial']);
		self::assertSame([], $partial['messages']);

		$inbox->unseen = null;
		$unknown = $reader->unread('alice', new DateTimeZone('UTC'), 3);
		self::assertNull($unknown['unreadCount']);
		self::assertFalse($unknown['countExact']);
		self::assertTrue($unknown['truncated']);
	}

	public function testDeniedGrantOrBlockedGuestNeverTouchesMailGateway(): void {
		foreach ([[false, true], [true, false]] as [$granted, $guestAllowed]) {
			$gateway = $this->createMock(MailGateway::class);
			$gateway->expects($this->never())->method('accounts');
			$messages = $this->createMock(MailMessageGateway::class);
			$messages->expects($this->never())->method('mailboxes');
			$services = $this->createMock(MailServices::class);
			$time = $this->createMock(ITimeFactory::class);
			$urls = $this->createMock(IURLGenerator::class);

			$reader = new MailMyDay(
				$this->access($granted, $guestAllowed),
				$gateway,
				$messages,
				new MailMessageSearch($services, $messages),
				new MailLinks($urls),
				$time,
			);
			self::assertNull($reader->unread('alice', new DateTimeZone('UTC'), 3));
		}
	}

	private function access(bool $granted, bool $guestAllowed): ToolAccess {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturn($granted);
		$policy->method('grantedAny')->willReturn($granted);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$guests = $this->createMock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturn($guestAllowed);
		return new ToolAccess($policy, $apps, $users, $guests, new CapabilityRegistry([], new NullLogger()));
	}

}
