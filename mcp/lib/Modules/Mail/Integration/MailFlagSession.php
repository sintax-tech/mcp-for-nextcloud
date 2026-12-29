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

	/**
	 * @param object $client Horde_Imap_Client_Socket of the Mail app, with the folder selected
	 * @param object $mapper OCA\Mail\IMAP\MessageMapper
	 * @param object $mailbox OCA\Mail\Db\Mailbox selected
	 */
	public function __construct(private object $client, private object $mapper, private object $mailbox) {
	}

	/**
	 * Stores only the asked flags that differ from the server's.
	 *
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @param MailFlagRequest $request the asked state
	 * @return array{before:array<string, bool>, changed:array<string, bool>} the state the server had and the flags changed
	 * @throws MailFlagRefusal when nothing was asked to change: the message is gone or another one, or the server failed
	 * @throws UncertainWriteFailure when the server failed after a change was asked
	 */
	public function change(object $message, MailFlagRequest $request): array {
		$attempted = false;
		try {
			$before = $this->current($message);
			$changed = $request->changes($before);
			foreach ($changed as $flag => $set) {
				$attempted = true;
				$set
					? $this->mapper->addFlag($this->client, $this->mailbox, [(int)$message->getUid()], MailFlagRequest::FLAGS[$flag])
					: $this->mapper->removeFlag($this->client, $this->mailbox, [(int)$message->getUid()], MailFlagRequest::FLAGS[$flag]);
			}
			return ['before' => $before, 'changed' => $changed];
		} catch (ToolFailure $e) {
			throw $e;
		} catch (\Throwable $e) {
			// A server, network or protocol failure of the Mail app: never its message, which can carry mailbox data.
			throw $attempted ? new UncertainWriteFailure(MailFlagMessages::unavailable(), 0, $e) : MailFlagRefusal::server($e);
		}
	}

	/**
	 * The same change, read back from the server.
	 *
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @param MailFlagRequest $request the asked state
	 * @return array{changed:array<string, bool>, missing:array<string, bool>} the flags asked to change and those of them the server does not hold
	 * @throws MailFlagRefusal when nothing was asked to change
	 * @throws UncertainWriteFailure when a change was asked and cannot be read back
	 */
	public function changeAndCheck(object $message, MailFlagRequest $request): array {
		$changed = $this->change($message, $request)['changed'];
		if ($changed === []) {
			return ['changed' => [], 'missing' => []];
		}
		try {
			return ['changed' => $changed, 'missing' => array_intersect_key($request->changes($this->current($message)), $changed)];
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
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @return array<string, bool> state by flag name
	 * @throws MailFlagRefusal when the message is gone or its Message-ID differs
	 */
	private function current(object $message): array {
		$queryClass = self::FETCH_QUERY_CLASS;
		$idsClass = self::IDS_CLASS;
		$query = new $queryClass();
		$query->envelope();
		$query->flags();
		$fetch = $this->client->fetch((string)$this->mailbox->getName(), $query, ['ids' => new $idsClass([(int)$message->getUid()])])->first();
		if ($fetch === null) {
			throw MailFlagRefusal::gone();
		}
		$cached = (string)$message->getMessageId();
		$current = (string)($fetch->getEnvelope()->message_id ?? '');
		if ($cached !== '' && $current === '') {
			// A Message-ID never leaves a message: with the cache of the Mail app, Horde answers a UID that is gone with an empty entry.
			throw MailFlagRefusal::gone();
		}
		if (!MailBodyPreflight::sameMessage($cached === '' ? null : $cached, $current)) {
			throw MailFlagRefusal::replaced();
		}
		$flags = array_map(static fn (mixed $flag): string => strtolower((string)$flag), (array)$fetch->getFlags());
		return array_map(static fn (string $imap): bool => in_array($imap, $flags, true), MailFlagRequest::FLAGS);
	}
}
