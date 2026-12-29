<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Mail\Editing\MailFlagRequest;
use OCA\Mcp\Modules\Mail\Presentation\MailFlagMessages;
use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;

/**
 * One IMAP client of the Mail app with one folder selected read-write, its generation already checked by
 * {@see MailFlagStore::open()}. Every message is looked up on the server right before its own change, on this same
 * selection. Whoever opens it closes it.
 */
final class MailFlagSession {
	/** Horde_Imap_Client_Fetch_Query: the FETCH items. */
	private const FETCH_QUERY_CLASS = 'Horde_Imap_Client_Fetch_Query';
	/** Horde_Imap_Client_Ids: the UID set of a FETCH. */
	private const IDS_CLASS = 'Horde_Imap_Client_Ids';

	/** Horde_Imap_Client: holds the open mode and the FETCH item constants. */
	private const CLIENT_CLASS = 'Horde_Imap_Client';
	/** What OCA\Mail\Model\IMAPMessage::generateMessageId() puts in the Message-ID it makes up for a message without one. */
	private const GENERATED_ID = 'nextcloud-mail-generated';

	/**
	 * @param object $client Horde_Imap_Client_Socket of the Mail app, with the folder selected
	 * @param object $mapper OCA\Mail\IMAP\MessageMapper
	 * @param object $mailbox OCA\Mail\Db\Mailbox selected
	 */
	public function __construct(private object $client, private object $mapper, private object $mailbox) {
	}

	/** @return void when the current selection accepts a change, so Horde's store() uses it and selects nothing else @throws MailFlagRefusal otherwise */
	public function requireWritable(): void {
		if (($this->client->currentMailbox()['mode'] ?? null) !== constant(self::CLIENT_CLASS . '::OPEN_READWRITE')) {
			throw MailFlagRefusal::readOnly();
		}
	}

	/**
	 * Stores only the asked flags that differ from the server's.
	 *
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @param MailFlagRequest $request the asked state
	 * @return array{before:array<string, bool>, changed:array<string, bool>} the state the server had and the flags changed
	 * @throws MailFlagRefusal when nothing was asked to change: the message is gone or another one, the folder is read-only or the server failed
	 * @throws UncertainWriteFailure when the server failed after a change was asked
	 */
	public function change(object $message, MailFlagRequest $request): array {
		$attempted = false;
		try {
			$before = $this->current($message);
			$changed = $request->changes($before);
			foreach ($changed as $flag => $set) {
				$this->requireWritable();
				$attempted = true;
				$set
					? $this->mapper->addFlag($this->client, $this->mailbox, [(int)$message->getUid()], MailFlagRequest::FLAGS[$flag])
					: $this->mapper->removeFlag($this->client, $this->mailbox, [(int)$message->getUid()], MailFlagRequest::FLAGS[$flag]);
			}
			return ['before' => $before, 'changed' => $changed];
		} catch (\Throwable $e) {
			// A server, network or protocol failure of the Mail app: never its message, which can carry mailbox data.
			throw match (true) {
				$attempted => new UncertainWriteFailure(MailFlagMessages::unavailable(), 0, $e),
				$e instanceof ToolFailure => $e,
				default => MailFlagRefusal::server($e),
			};
		}
	}

	/**
	 * The same change, then the whole asked state read back from the server: another client may have undone a flag that
	 * was already as asked, and so was not stored.
	 *
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @param MailFlagRequest $request the asked state
	 * @return array{changed:array<string, bool>, missing:array<string, bool>} the flags asked to change, and every asked flag the server does not hold after it
	 * @throws MailFlagRefusal when nothing was asked to change
	 * @throws UncertainWriteFailure when a change was asked and cannot be read back
	 */
	public function changeAndCheck(object $message, MailFlagRequest $request): array {
		$changed = $this->change($message, $request)['changed'];
		if ($changed === []) {
			return ['changed' => [], 'missing' => []];
		}
		try {
			return ['changed' => $changed, 'missing' => $request->changes($this->current($message))];
		} catch (\Throwable $e) {
			throw new UncertainWriteFailure(MailFlagMessages::unavailable(), 0, $e);
		}
	}

	/** @return void logs out; a connection already gone has nothing to release */
	public function close(): void {
		self::logout($this->client);
	}

	/** @param object|null $client client to log out, null when none was opened @return void */
	public static function logout(?object $client): void {
		try {
			$client?->logout();
		} catch (\Throwable) {
			// The connection may already be gone; nothing to release then.
		}
	}

	/**
	 * The current state of the two flags on the server, after checking the message is the cached one.
	 *
	 * Only the entry of that UID counts: a server may add the flags of other messages to any answer. A UID without an entry is
	 * gone. A Message-ID the Mail app made up for a message that has none says nothing about the server's message, whose UID
	 * identifies it within the generation already checked.
	 *
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @return array<string, bool> state by flag name
	 * @throws MailFlagRefusal when the message is gone, its Message-ID differs or the server sent no flags
	 */
	private function current(object $message): array {
		$queryClass = self::FETCH_QUERY_CLASS;
		$idsClass = self::IDS_CLASS;
		$uid = (int)$message->getUid();
		$query = new $queryClass();
		$query->envelope();
		$query->flags();
		$fetch = $this->client->fetch((string)$this->mailbox->getName(), $query, ['ids' => new $idsClass([$uid])])->offsetGet($uid);
		if ($fetch === null) {
			throw MailFlagRefusal::gone();
		}
		foreach (['FETCH_ENVELOPE', 'FETCH_FLAGS'] as $part) {
			if (!$fetch->exists(constant(self::CLIENT_CLASS . '::' . $part))) {
				throw MailFlagRefusal::server(new \UnexpectedValueException('Incomplete FETCH answer: ' . $part));
			}
		}
		$cached = $message->getMessageId() === null ? null : (string)$message->getMessageId();
		if (!str_contains((string)$cached, self::GENERATED_ID) && !MailBodyPreflight::sameMessage($cached, (string)($fetch->getEnvelope()->message_id ?? ''))) {
			throw MailFlagRefusal::replaced();
		}
		$flags = array_map(static fn (mixed $flag): string => strtolower((string)$flag), (array)$fetch->getFlags());
		return array_map(static fn (string $imap): bool => in_array($imap, $flags, true), MailFlagRequest::FLAGS);
	}
}
