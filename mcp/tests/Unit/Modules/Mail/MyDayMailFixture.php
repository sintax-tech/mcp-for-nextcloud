<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailLinks;
use OCA\Mcp\Modules\Mail\MailMyDay;
use OCA\Mcp\Modules\Mail\Reading\MailMessageSearch;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use stdClass;

/** Cached Mail service fixtures exercising the Mail adapter and its search paging. */
trait MyDayMailFixture {
	private int $mailQueries = 0;
	private int $mailRows = 0;

	private function fullMailFixture(ToolAccess $access, ITimeFactory $clock): MailMyDay {
		$inboxes = [];
		$messages = [];
		foreach (range(1, 8) as $id) {
			$inboxes[$id] = new class ($id) {
				public function __construct(private int $id) {}
				public function getId(): int { return $this->id; }
				public function getAccountId(): int { return $this->id; }
				public function getName(): string { return 'INBOX'; }
				public function getSpecialUse(): string { return '[]'; }
				public function getUnseen(): int { return 24; }
				public function getSelectable(): bool { return true; }
				public function isCached(): bool { return true; }
				public function hasLocks(int $now): bool { return false; }
			};
			foreach (range(1, 24) as $offset) {
				$key = $id * 100 + $offset;
				$messages[$id][$key] = $this->message($key, $id, "\u{FEFF}S\u{202E}ender", 'sender@example.invalid', "Subject \u{E0041}" . $key, 1797076800 + $key);
			}
		}
		$gateway = $this->createMock(MailGateway::class);
		$gateway->method('accounts')->willReturn(array_map(static fn (int $id): array => ['id' => $id], array_keys($inboxes)));
		$gateway->method('ownedAccount')->willReturnCallback(static fn (string $user, int $id) => $inboxes[$id]);
		$cache = $this->createMock(MailMessageGateway::class);
		$cache->method('mailboxes')->willReturnCallback(static fn (string $user, object $account): array => [$inboxes[$account->getId()]]);
		$cache->method('mailbox')->willReturnCallback(static fn (string $user, int $id) => $inboxes[$id]);
		$cache->method('messageIds')->willReturnCallback(function (string $actor, object $mailbox, object $query, int $limit) use ($messages): array {
			$this->mailQueries++;
			return array_slice(array_reverse(array_keys($messages[$mailbox->getId()])), 0, $limit);
		});
		$cache->method('messages')->willReturnCallback(function (string $actor, array $ids) use ($messages): array {
			$this->mailRows += count($ids);
			return array_map(static fn (int $id): object => $messages[intdiv($id, 100)][$id], $ids);
		});
		$services = $this->createMock(MailServices::class);
		$services->expects($this->never())->method('clientFactory');
		$services->method('newSearchQuery')->willReturn(new class () {
			public function addFlag(object $flag): void {}
			public function setThreaded(bool $threaded): void {}
		});
		$services->method('flag')->willReturn(new stdClass());
		return new MailMyDay($access, $gateway, $cache, new MailMessageSearch($services, $cache),
			new MailLinks($this->createMock(IURLGenerator::class)), $clock);
	}

	private function addressList(array $items): object {
		return new class ($items) {
			public function __construct(private array $items) {}
			public function iterate(): array { return $this->items; }
		};
	}

	private function message(int $id, int $mailboxId, string $senderName, string $senderEmail, string $subject, int $sentAt): object {
		$sender = new class ($senderName, $senderEmail) {
			public function __construct(private string $label, private string $email) {}
			public function getLabel(): ?string { return $this->label === '' ? null : $this->label; }
			public function getEmail(): ?string { return $this->email; }
		};
		$from = $this->addressList([$sender]);
		$empty = $this->addressList([]);
		return new class ($id, $mailboxId, $from, $empty, $subject, $sentAt) {
			public function __construct(
				private int $id,
				private int $mailboxId,
				private object $from,
				private object $empty,
				private string $subject,
				private int $sentAt,
			) {}
			public function getId(): int { return $this->id; }
			public function getMailboxId(): int { return $this->mailboxId; }
			public function getUid(): int { return $this->id; }
			public function getThreadId(): ?int { return null; }
			public function getThreadRootId(): ?string { return null; }
			public function getSubject(): string { return $this->subject; }
			public function getPreviewText(): ?string { return null; }
			public function getSentAt(): int { return $this->sentAt; }
			public function getFlagSeen(): ?bool { return false; }
			public function getFlagFlagged(): ?bool { return false; }
			public function getFlagAnswered(): ?bool { return false; }
			public function getFlagAttachments(): ?bool { return false; }
			public function getFrom(): object { return $this->from; }
			public function getTo(): object { return $this->empty; }
			public function getCc(): object { return $this->empty; }
		};
	}
}
