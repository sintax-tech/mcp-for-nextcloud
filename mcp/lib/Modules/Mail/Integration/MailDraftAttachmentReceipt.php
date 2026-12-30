<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Integration;

/** Read-back of the one new native draft; concurrent appends or a changed UID generation make the receipt uncertain. */
final class MailDraftAttachmentReceipt {
	/** @param MailServices $services Native Mail clients and decoders. */
	public function __construct(private MailServices $services) {}
	/** @param string $userId Actor. @param object $account Native account. @param object $mailbox Native Drafts mailbox. @return array{next:int,validity:string} Before-save IMAP boundary, not a guessed draft UID. */
	public function before(string $userId, object $account, object $mailbox): array {
		$profiled = $this->services->versionProfile()->forImap($account);
		$factory = $this->services->clientFactory($userId);
		$client = $profiled ? $factory->getClient($account, false) : $factory->getClient($account);
		try { return $this->boundary($client, (string)$mailbox->getName()); } finally { $client->logout(); }
	}
	/**
	 * @param string $userId Actor.
	 * @param object $account Native account.
	 * @param object $mailbox Native Drafts mailbox.
	 * @param array{next:int,validity:string} $before Before-save boundary.
	 * @param list<array<string,mixed>> $files Expected copy metadata and digests.
	 * @param string $body Approved draft body, used only to bound the native MIME read.
	 * @param string|null $subject Approved subject to check on Mail 6.
	 * @param string|null $parent Approved parent to verify in both thread headers.
	 * @return bool Exact attachment set read back; false includes concurrency and missing content.
	 */
	public function verify(string $userId, object $account, object $mailbox, array $before, array $files, string $body = '', ?string $subject = null, ?string $parent = null): bool {
		$profiled = $this->services->versionProfile()->forImap($account);
		$factory = $this->services->clientFactory($userId);
		$client = $profiled ? $factory->getClient($account, false) : $factory->getClient($account);
		try {
			$name = (string)$mailbox->getName();
			$after = $this->boundary($client, $name);
			if ($after['validity'] !== $before['validity'] || $after['next'] !== $before['next'] + 1) { return false; }
			$queryClass = 'Horde_Imap_Client_Fetch_Query';
			$idsClass = 'Horde_Imap_Client_Ids';
			$query = new $queryClass();
			$query->size();
			$query->structure();
			if ($profiled) {
				$client->openMailbox($name, constant('Horde_Imap_Client::OPEN_READONLY'));
			}
			$results = $client->fetch($name, $query, ['ids' => new $idsClass([$before['next']])]);
			$fetch = $profiled ? $results->offsetGet($before['next']) : $results->first();
			$size = $fetch?->getSize();
			// Reject unexpected whole-message growth before the native body/attachment decoder reads it.
			$maximum = min(128 * 1024 * 1024, 4 * array_sum(array_column($files, 'size')) + 8 * strlen($body) + 1024 * 1024);
			if (!is_int($size) || $size <= 0 || $size > $maximum) { return false; }
			$structure = $fetch->getStructure();
			$count = 0;
			if (!is_object($structure) || !$this->bounded($structure, 1, $count)) { return false; }
			$imap = $profiled
				? $this->services->imapMessageMapper($userId)->find($client, $name, $before['next'], $userId, $files !== [])
				: $this->services->mailManager($userId)->getImapMessage($client, $account, $mailbox, $before['next'], true);
			if ($profiled && (($imap->getFlags()['draft'] ?? false) !== true || self::subject($imap->getSubject()) !== self::subject($subject ?? ''))) { return false; }
			if ($parent !== null) {
				$raw = $this->services->imapMessageMapper($userId)->getFullText($client, $name, $before['next'], $userId, false);
				if (!is_string($raw) || strlen($raw) > $size || MailDraftMime::parent(preg_split('/\r?\n\r?\n/', $raw, 2)[0], $profiled) !== $parent) {
					return false;
				}
			}
			$attachments = $files === [] && $profiled ? [] : $imap->getAttachments();
			if (!is_array($attachments) || count($attachments) !== count($files)) { return false; }
			$remaining = $files;
			foreach ($attachments as $part) {
				$id = $part['id'] ?? null;
				if (!is_string($id) || preg_match('/^[1-9][0-9]*(\.[1-9][0-9]*)*$/D', $id) !== 1) { return false; }
				$content = $this->services->imapMessageMapper($userId)->getAttachment($client, $name, $before['next'], $id, $userId);
				$bytes = $content->getContent();
				if (!is_string($bytes)) { return false; }
				$matched = false;
				foreach ($remaining as $index => $expected) {
					if ($content->getName() === $expected['name'] && $content->getType() === $expected['mime']
						&& strlen($bytes) === $expected['size'] && hash_equals($expected['sha256'], hash('sha256', $bytes))) {
						unset($remaining[$index]); $matched = true; break;
					}
				}
				if (!$matched) { return false; }
			}
			return $remaining === [] && (!$profiled || $client->currentMailbox() !== null) && $this->boundary($client, $name) === $after;
		} finally { $client->logout(); }
	}
	/** @param string $subject Approved or read-back subject. @return string Canonical IMAP subject. */
	private static function subject(string $subject): string {
		$words = '/=\?[^?\s]+\?[bq]\?[^?\s]*\?=(?:[ \t]*=\?[^?\s]+\?[bq]\?[^?\s]*\?=)*/i';
		$decoded = preg_replace_callback($words, static function (array $match): string {
			$value = iconv_mime_decode($match[0], ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
			return $value === false ? $match[0] : $value;
		}, $subject);
		return trim($decoded ?? $subject);
	}

	/** @param object $client Native IMAP client. @param string $name Folder name. @return array{next:int,validity:string} Valid native generation and next UID. */
	private function boundary(object $client, string $name): array {
		$status = $client->status($name, constant('Horde_Imap_Client::STATUS_UIDNEXT') | constant('Horde_Imap_Client::STATUS_UIDVALIDITY'));
		$next = $status['uidnext'] ?? null;
		$validity = (string)($status['uidvalidity'] ?? '');
		if (!is_int($next) || $next <= 0 || !ctype_digit($validity) || ltrim($validity, '0') === '') { throw new \RuntimeException('Invalid IMAP draft boundary'); }
		return ['next' => $next, 'validity' => ltrim($validity, '0')];
	}
	/** @param object $part Native MIME metadata. @param int $depth Current depth. @param int $count Total nodes. @return bool Small, bounded metadata before the native fetcher runs. */
	private function bounded(object $part, int $depth, int &$count): bool {
		if (++$count > 512 || $depth > 16) { return false; }
		foreach ($part->getParts() as $child) { if (!$this->bounded($child, $depth + 1, $count)) { return false; } }
		return true;
	}
}
