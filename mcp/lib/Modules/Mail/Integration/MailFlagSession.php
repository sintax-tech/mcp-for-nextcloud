<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Mail\Editing\MailFlagRequest;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagMessages, MailMessages, MailTagMessages};
use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;

/**
 * One IMAP client of the Mail app with one folder selected read-write, its generation already checked by
 * {@see MailFlagStore::open()}. Every message is looked up on the server right before its own change, on this same
 * selection. Whoever opens it closes it.
 *
 * Horde's fetch() swallows a lost connection and answers with nothing, as if every message were gone, and its next command
 * connects again on its own. It does drop its selection then, so each command here needs the selection of the start, before
 * and after it: without it the session has failed, and it never connects a second time.
 */
final class MailFlagSession {
	/** Horde_Imap_Client_Fetch_Query: the FETCH items. */
	private const FETCH_QUERY_CLASS = 'Horde_Imap_Client_Fetch_Query';
	/** Horde_Imap_Client_Ids: the UID set of a FETCH or a SEARCH. */
	private const IDS_CLASS = 'Horde_Imap_Client_Ids';
	/** Horde_Imap_Client_Search_Query: the UID set of a SEARCH. */
	private const SEARCH_QUERY_CLASS = 'Horde_Imap_Client_Search_Query';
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
		if ($this->selected()['mode'] !== constant(self::CLIENT_CLASS . '::OPEN_READWRITE')) {
			throw MailFlagRefusal::readOnly();
		}
	}

	/** @return array{mailbox:mixed, mode:int} the selection @throws MailFlagRefusal when it is lost, which Horde does when the connection ends */
	private function selected(): array {
		return $this->client->currentMailbox() ?? throw MailFlagRefusal::server(new \RuntimeException('The IMAP session ended'));
	}

	/**
	 * Stores exactly these changes, which the caller has just compared with the approved plan on this selection.
	 *
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @param array<string, bool> $changes flags to set (true) or clear (false)
	 * @return void
	 * @throws MailFlagRefusal when nothing was asked to change: the folder is read-only or the server failed
	 * @throws UncertainWriteFailure when the server failed after a change was asked
	 */
	public function store(object $message, array $changes): void {
		$attempted = false;
		try {
			foreach ($changes as $flag => $set) {
				$this->requireWritable();
				$attempted = true;
				$set
					? $this->mapper->addFlag($this->client, $this->mailbox, [(int)$message->getUid()], MailFlagRequest::FLAGS[$flag])
					: $this->mapper->removeFlag($this->client, $this->mailbox, [(int)$message->getUid()], MailFlagRequest::FLAGS[$flag]);
			}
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
	 * One message of an approved list: its state read again, only the asked flags that differ stored, then the whole asked
	 * state read back: another client may have undone a flag that was already as asked, and so was not stored.
	 *
	 * @param object $message OCA\Mail\Db\Message of the selected folder
	 * @param MailFlagRequest $request the asked state
	 * @param array<string, bool> $approved the changes the user saw; any other refuses the message
	 * @return array{changed:array<string, bool>, missing:array<string, bool>} the flags asked to change, and every asked flag the server does not hold after it
	 * @throws MailFlagRefusal when nothing was asked to change: the message is gone, another one or of unknown state, the folder is read-only or the server failed
	 * @throws UncertainWriteFailure when a change was asked and cannot be read back
	 */
	public function changeAndCheck(object $message, MailFlagRequest $request, array $approved): array {
		$changed = $request->changes($this->current($message));
		if (array_diff_key($changed, $approved) !== []) {
			throw MailFlagRefusal::drifted();
		}
		if ($changed === []) {
			return ['changed' => [], 'missing' => []];
		}
		$this->store($message, $changed);
		try {
			return ['changed' => $changed, 'missing' => $request->changes($this->current($message))];
		} catch (\Throwable $e) {
			throw new UncertainWriteFailure(MailFlagMessages::unavailable(), 0, $e);
		}
	}

	/**
	 * @param object $message Cached message with an actual Message-ID.
	 * @param array<string,bool> $changes Approved tag keywords and their desired state.
	 * @param string $generation UIDVALIDITY admitted when opening the folder.
	 * @return void All requested keywords have been read back in the same selection.
	 */
	public function changeKeywords(object $message, array $changes, string $generation): void {
		$name = (string)$this->mailbox->getName();
		$this->requireKeywordSelection($name, $generation);
		$status = $this->client->status($name, constant(self::CLIENT_CLASS . '::STATUS_PERMFLAGS'));
		$this->requireKeywordSelection($name, $generation);
		if (!in_array('\\*', $status['permflags'] ?? [], true)) {
			throw new ToolFailure(MailTagMessages::keywordsUnavailable());
		}
		$current = $this->keywords($message, $name, $generation);
		$attempted = false;
		try {
			foreach ($changes as $keyword => $set) {
				if (in_array(strtolower($keyword), $current, true) === $set) {
					continue;
				}
				$this->requireKeywordSelection($name, $generation);
				$attempted = true;
				$uids = [(int)$message->getUid()];
				$set ? $this->mapper->addFlag($this->client, $this->mailbox, $uids, $keyword)
					: $this->mapper->removeFlag($this->client, $this->mailbox, $uids, $keyword);
			}
			$observed = $attempted ? $this->keywords($message, $name, $generation) : $current;
			foreach ($changes as $keyword => $set) {
				if (in_array(strtolower($keyword), $observed, true) !== $set) {
					throw new MailTagWriteFailure('IMAP keyword read-back did not match');
				}
			}
		} catch (\Throwable $error) {
			throw $attempted ? new MailTagWriteFailure('IMAP keyword effect is uncertain', 0, $error) : $error;
		}
	}

	/** @param string $name Selected folder. @param string $generation Known UIDVALIDITY. @return void */
	private function requireKeywordSelection(string $name, string $generation): void {
		$this->requireWritableKeywordMailbox($name);
		if ((new MailBodyPreflight())->uidValidity($this->client, $name) !== $generation) {
			throw new ToolFailure(MailMessages::messageChanged());
		}
		$this->requireWritableKeywordMailbox($name);
	}

	/** @param string $name Selected folder. @return void Refuse before any native command can reselect it. */
	private function requireWritableKeywordMailbox(string $name): void {
		$selected = $this->selected();
		if ((string)$selected['mailbox'] !== $name || $selected['mode'] !== constant(self::CLIENT_CLASS . '::OPEN_READWRITE')) {
			throw new ToolFailure(MailMessages::messageChanged());
		}
	}

	/** @param object $message Cached message. @param string $name Selected folder. @param string $generation Known UIDVALIDITY. @return list<string> Verified flags and keywords. */
	private function keywords(object $message, string $name, string $generation): array {
		$this->requireKeywordSelection($name, $generation);
		$queryClass = self::FETCH_QUERY_CLASS;
		$idsClass = self::IDS_CLASS;
		$query = new $queryClass();
		$query->envelope();
		$query->flags();
		$uid = (int)$message->getUid();
		$answer = $this->client->fetch($name, $query, ['ids' => new $idsClass([$uid])]);
		$this->requireKeywordSelection($name, $generation);
		$entry = $answer->offsetGet($uid);
		if ($entry === null || !$entry->exists(constant(self::CLIENT_CLASS . '::FETCH_ENVELOPE'))
			|| !$entry->exists(constant(self::CLIENT_CLASS . '::FETCH_FLAGS'))
			|| !MailBodyPreflight::sameMessage((string)$message->getMessageId(), (string)($entry->getEnvelope()->message_id ?? ''))) {
			throw new ToolFailure(MailMessages::messageChanged());
		}
		return array_map('strtolower', $entry->getFlags());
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

	/** @param object $message OCA\Mail\Db\Message @return array<string, bool> its state by flag name @throws MailFlagRefusal when it is not there, its state is unknown or the server failed */
	public function current(object $message): array {
		$state = $this->states([$message])[0];
		if ($state instanceof MailFlagRefusal) {
			throw $state;
		}
		return $state === MailFlagRequest::UNKNOWN ? throw MailFlagRefusal::unread() : $state;
	}

	/**
	 * The current state of the two flags of some messages on the server, with one FETCH, after checking each is the cached one.
	 *
	 * Only the entry of a message's own UID counts: a server may add the flags of other messages to any answer. Horde swallows
	 * a FETCH the server refused (NO, BAD) as well, so a UID without an entry says nothing by itself: the message is gone only
	 * when a UID SEARCH on the same selection does not find it either, and otherwise its state is unknown. A Message-ID the Mail
	 * app made up for a message that has none says nothing about the server's message, whose UID identifies it within the
	 * generation already checked.
	 *
	 * @param non-empty-list<object> $messages OCA\Mail\Db\Message of the selected folder
	 * @return non-empty-list<array<string, bool|null>|MailFlagRefusal> for each message its state by flag name, {@see MailFlagRequest::UNKNOWN} when the server did not tell it, or why it is not there: gone or replaced
	 * @throws MailFlagRefusal when the server failed or the session ended
	 */
	public function states(array $messages): array {
		$queryClass = self::FETCH_QUERY_CLASS;
		$idsClass = self::IDS_CLASS;
		try {
			$this->selected();
			$query = new $queryClass();
			$query->envelope();
			$query->flags();
			$uids = array_map(static fn (object $message): int => (int)$message->getUid(), $messages);
			$answer = $this->client->fetch((string)$this->mailbox->getName(), $query, ['ids' => new $idsClass($uids)]);
			$this->selected();
			$entries = array_map(static fn (int $uid): ?object => $answer->offsetGet($uid), $uids);
			$silent = array_values(array_filter($uids, static fn (int $index): bool => $entries[$index] === null, ARRAY_FILTER_USE_KEY));
			$gone = $silent === [] ? [] : $this->absent($silent);
			return array_map(static fn (object $message, ?object $entry, int $uid): array|MailFlagRefusal => match (true) {
				$entry !== null => self::state($message, $entry),
				in_array($uid, $gone, true) => MailFlagRefusal::gone(),
				default => MailFlagRequest::UNKNOWN,
			}, $messages, $entries, $uids);
		} catch (\Throwable $e) {
			throw $e instanceof MailFlagRefusal ? $e : MailFlagRefusal::server($e);
		}
	}

	/**
	 * The UIDs the server says are not in the selected folder. Unlike fetch(), Horde's search() reports a refusal, and a
	 * refused search proves nothing.
	 *
	 * @param non-empty-list<int> $uids UIDs without a FETCH entry
	 * @return list<int> those a UID SEARCH does not find, none when it was refused
	 * @throws MailFlagRefusal when the session ended
	 */
	private function absent(array $uids): array {
		$queryClass = self::SEARCH_QUERY_CLASS;
		$idsClass = self::IDS_CLASS;
		$query = new $queryClass();
		$query->ids(new $idsClass($uids));
		try {
			$found = $this->client->search((string)$this->mailbox->getName(), $query)['match']->ids;
		} catch (\Throwable) {
			$found = $uids;
		}
		$this->selected();
		return array_values(array_diff($uids, array_map('intval', $found)));
	}

	/** @param object $message OCA\Mail\Db\Message @param object $entry Horde_Imap_Client_Data_Fetch of its UID @return array<string, bool|null>|MailFlagRefusal its state, unknown when the entry lacks a part of it, or the refusal of another message */
	private static function state(object $message, object $entry): array|MailFlagRefusal {
		foreach (['FETCH_ENVELOPE', 'FETCH_FLAGS'] as $part) {
			if (!$entry->exists(constant(self::CLIENT_CLASS . '::' . $part))) {
				return MailFlagRequest::UNKNOWN;
			}
		}
		$cached = $message->getMessageId() === null ? null : (string)$message->getMessageId();
		if (!str_contains((string)$cached, self::GENERATED_ID) && !MailBodyPreflight::sameMessage($cached, (string)($entry->getEnvelope()->message_id ?? ''))) {
			return MailFlagRefusal::replaced();
		}
		$flags = array_map(static fn (mixed $flag): string => strtolower((string)$flag), (array)$entry->getFlags());
		return array_map(static fn (string $imap): bool => in_array($imap, $flags, true), MailFlagRequest::FLAGS);
	}
}
