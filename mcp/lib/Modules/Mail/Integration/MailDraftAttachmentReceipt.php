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
		$client = $this->services->clientFactory($userId)->getClient($account);
		try { return $this->boundary($client, (string)$mailbox->getName()); } finally { $client->logout(); }
	}
	/**
	 * @param string $userId Actor.
	 * @param object $account Native account.
	 * @param object $mailbox Native Drafts mailbox.
	 * @param array{next:int,validity:string} $before Before-save boundary.
	 * @param list<array<string,mixed>> $files Expected copy metadata and digests.
	 * @param string $body Approved draft body, used only to bound the native MIME read.
	 * @return bool Exact attachment set read back; false includes concurrency and missing content.
	 */
	public function verify(string $userId, object $account, object $mailbox, array $before, array $files, string $body = ''): bool {
		$client = $this->services->clientFactory($userId)->getClient($account);
		try {
			$name = (string)$mailbox->getName();
			$after = $this->boundary($client, $name);
			if ($after['validity'] !== $before['validity'] || $after['next'] !== $before['next'] + 1) { return false; }
			$queryClass = 'Horde_Imap_Client_Fetch_Query';
			$idsClass = 'Horde_Imap_Client_Ids';
			$query = new $queryClass();
			$query->size();
			$query->structure();
			$fetch = $client->fetch($name, $query, ['ids' => new $idsClass([$before['next']])])->first();
			$size = $fetch?->getSize();
			// Reject unexpected whole-message growth before the native body/attachment decoder reads it.
			$maximum = min(128 * 1024 * 1024, 4 * array_sum(array_column($files, 'size')) + 8 * strlen($body) + 1024 * 1024);
			if (!is_int($size) || $size <= 0 || $size > $maximum) { return false; }
			$structure = $fetch->getStructure();
			$count = 0;
			if (!is_object($structure) || !$this->bounded($structure, 1, $count)) { return false; }
			$imap = $this->services->mailManager($userId)->getImapMessage($client, $account, $mailbox, $before['next'], true);
			$attachments = $imap->getAttachments();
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
			return $remaining === [] && $this->boundary($client, $name) === $after;
		} finally { $client->logout(); }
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
