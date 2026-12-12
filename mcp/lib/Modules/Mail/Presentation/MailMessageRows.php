<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Mail\MailLinks;
use OCA\Mcp\Platform\Text\VisibleText;

/**
 * Shapes the message rows of the message tools from the cache of the Mail app. Subjects, names, addresses and the
 * cached preview are written by whoever sent the message: they go through {@see MailRows::text()} and travel as
 * values inside an answer that says they are untrusted, never as text the server speaks in.
 */
final class MailMessageRows {
	/** Most addresses listed per address field; the count says how many there were. */
	public const MAX_ADDRESSES = 50;

	/**
	 * Receives the time zone dates are shown in and the Mail app links.
	 *
	 * @param DateTimeZone $zone time zone of the user
	 * @param MailLinks $links direct links into the Mail app
	 * @return void
	 */
	public function __construct(
		private DateTimeZone $zone,
		private MailLinks $links,
	) {
	}

	/**
	 * The link that opens a folder in the Mail app.
	 *
	 * @param int $mailboxId folder id
	 * @return string absolute URL
	 */
	public function mailboxUrl(int $mailboxId): string {
		return $this->links->mailbox($mailboxId);
	}

	/**
	 * A message row as the listing, the search and the thread answer with: no body, only what the cache holds.
	 *
	 * @param object $message OCA\Mail\Db\Message
	 * @param int $accountId account of the message's folder
	 * @return array<string, mixed> the row
	 */
	public function summary(object $message, int $accountId): array {
		return self::legacySummary($this->rawSummary($message, $accountId));
	}

	/**
	 * @param object $message admitted cached Mail message
	 * @param int $accountId account of the message's folder
	 * @param bool $detail whether the card includes recipients and a message action
	 * @return array{array<string,mixed>,array<string,mixed>} legacy row and card rendered from one set of headers
	 */
	public function summaryAndCard(object $message, int $accountId, bool $detail = false): array {
		$raw = $this->rawSummary($message, $accountId);
		return [self::legacySummary($raw), MailView::summary($raw, $detail)];
	}

	/**
	 * @param list<array{message:object,accountId:int}> $items admitted cached messages in result order
	 * @param bool $chatApps whether to include the card projections
	 * @return array{list<array<string,mixed>>,list<array<string,mixed>>} legacy rows and optional card rows
	 */
	public function page(array $items, bool $chatApps): array {
		$rows = $cards = [];
		foreach ($items as ['message' => $message, 'accountId' => $accountId]) {
			if ($chatApps) {
				[$rows[], $cards[]] = $this->summaryAndCard($message, $accountId);
			} else {
				$rows[] = $this->summary($message, $accountId);
			}
		}
		return [$rows, $cards];
	}

	/**
	 * @param object $message admitted cached Mail message
	 * @param int $accountId account of the message's folder
	 * @return array<string,mixed> internal row, before either presentation cleans the text
	 */
	private function rawSummary(object $message, int $accountId): array {
		$preview = $message->getPreviewText();
		return [
			'id' => (int)$message->getId(),
			'accountId' => $accountId,
			'mailboxId' => (int)$message->getMailboxId(),
			'subject' => (string)$message->getSubject(),
			'from' => self::rawAddresses($message->getFrom()),
			'to' => self::rawAddresses($message->getTo()),
			'cc' => self::rawAddresses($message->getCc()),
			'date' => $this->date((int)$message->getSentAt()),
			'unread' => $message->getFlagSeen() === null ? null : !$message->getFlagSeen(),
			'flagged' => $message->getFlagFlagged(),
			'answered' => $message->getFlagAnswered(),
			'hasAttachments' => $message->getFlagAttachments(),
			'preview' => $preview === null || $preview === '' ? null : (string)$preview,
			'url' => $this->links->message($message),
		];
	}

	/**
	 * @param array<string,mixed> $row internal summary
	 * @return array<string,mixed> original text-tool row with its unchanged cleanup and field order
	 */
	private static function legacySummary(array $row): array {
		$row['subject'] = MailRows::text($row['subject']);
		$row['preview'] = $row['preview'] === null ? null : MailRows::text($row['preview']);
		foreach (['from', 'to', 'cc'] as $field) {
			$row[$field] = self::legacyAddresses($row[$field]);
		}
		return $row;
	}

	/** @return array{sender:string, subject:string, date:string, sentAt:int} Cached display fields for My Day. */
	public function myDaySummary(object $message): array {
		$sender = '';
		foreach ($message->getFrom()->iterate() as $address) {
			$label = (string)$address->getLabel();
			$sender = $label !== '' ? $label : (string)$address->getEmail();
			break;
		}
		$sentAt = (int)$message->getSentAt();
		return ['sender' => VisibleText::markControls($sender), 'subject' => VisibleText::markControls((string)$message->getSubject()),
			'date' => $this->date($sentAt), 'sentAt' => $sentAt];
	}

	/**
	 * A date in the user's time zone, ISO 8601 with its offset.
	 *
	 * @param int $timestamp Unix time
	 * @return string the date
	 */
	public function date(int $timestamp): string {
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone($this->zone)->format(DATE_ATOM);
	}

	/**
	 * The addresses of one field, cleaned and bounded.
	 *
	 * @param object $list OCA\Mail\AddressList
	 * @return array{count:int, addresses:list<array{name:string|null, email:string|null}>} the field
	 */
	public function addresses(object $list): array {
		return self::legacyAddresses(self::rawAddresses($list));
	}

	/**
	 * @param object $list admitted Mail address list
	 * @return array{count:int, addresses:list<array{name:?string, email:?string}>} bounded internal addresses
	 */
	private static function rawAddresses(object $list): array {
		$out = [];
		$count = 0;
		foreach ($list->iterate() as $address) {
			$count++;
			if (count($out) < self::MAX_ADDRESSES) {
				$label = $address->getLabel();
				$email = $address->getEmail();
				$out[] = [
					'name' => $label === null || $label === '' ? null : $label,
					'email' => $email === null || $email === '' ? null : $email,
				];
			}
		}
		return ['count' => $count, 'addresses' => $out];
	}

	/**
	 * @param array{count:int, addresses:list<array{name:?string, email:?string}>} $field internal addresses
	 * @return array{count:int, addresses:list<array{name:?string, email:?string}>} original text-tool addresses
	 */
	private static function legacyAddresses(array $field): array {
		$field['addresses'] = array_map(static fn (array $address): array => [
			'name' => $address['name'] === null ? null : MailRows::text($address['name']),
			'email' => $address['email'] === null ? null : MailRows::text($address['email']),
		], $field['addresses']);
		return $field;
	}
}
