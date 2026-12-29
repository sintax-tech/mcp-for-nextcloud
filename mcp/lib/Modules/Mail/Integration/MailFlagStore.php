<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Editing\MailFlagRequest;

use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;
use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * Sets the asked flags of one cached message on the mail server, only when the server still holds that message at the
 * cached UID.
 *
 * MailManager::flagMessage() is not used for the change itself: it opens an IMAP client of its own, where no check made
 * here would hold, so a folder recreated in between could have another message at the cached UID. Everything below runs
 * on one IMAP client of the Mail app, within one selection of the folder, logged out at the end:
 * 1. the UIDVALIDITY of the folder on the server (STATUS) must equal the one of the folder's cache
 *    ({@see MailCacheGeneration}); otherwise nothing is selected;
 * 2. the folder is selected read-write (SELECT), as any flag change needs; the UIDVALIDITY of that selection must still
 *    equal the cache's, and the server must have granted the write: one it opened READ-ONLY would be selected again by
 *    Horde's store(), after these checks, so it is refused here and again right before each STORE;
 * 3. one FETCH reads the envelope and the flags of the UID: the message must exist and keep the cached Message-ID
 *    (complementary, as for a body); its flags give the current state;
 * 4. only the asked flags that differ are stored, with the Mail app's own IMAP MessageMapper::addFlag()/removeFlag()
 *    (STORE +FLAGS / -FLAGS), on that same selection ({@see MailFlagSession}): Horde reopens a folder only for another folder or mode.
 * The client is built without the Horde cache of the Mail app, so an envelope or a flag always comes from the server now,
 * never from an earlier session. Within one selection a UID keeps its message (RFC 3501 §2.3.1.1). The SELECT itself, like any write the Mail app does,
 * takes \Recent away from the messages for later sessions; no message flag changes but the asked ones.
 */
class MailFlagStore {
	/** Horde_Imap_Client: holds the open modes. */
	private const CLIENT_CLASS = 'Horde_Imap_Client';

	/**
	 * Receives the Mail classes and the generation reader.
	 *
	 * @param MailServices $services resolver of the Mail classes
	 * @param MailBodyPreflight $generation reads the UIDVALIDITY of a folder on the server
	 * @return void
	 */
	public function __construct(
		private MailServices $services,
		private MailBodyPreflight $generation = new MailBodyPreflight(),
	) {
	}

	/**
	 * Sets the asked flags of one message, on a client of its own.
	 *
	 * @param string $userId authenticated user UID
	 * @param object $account OCA\Mail\Account the user owns
	 * @param object $mailbox OCA\Mail\Db\Mailbox of that account, as stored now
	 * @param object $message OCA\Mail\Db\Message of that folder
	 * @param MailFlagRequest $request the asked state
	 * @return array{before:array<string, bool>, changed:array<string, bool>} the state the server had and the flags changed
	 * @throws ToolFailure when the cache is of another UID generation, the message changed or is gone, or the server
	 *     refused or failed
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function apply(string $userId, object $account, object $mailbox, object $message, MailFlagRequest $request): array {
		$session = $this->open($userId, $account, $mailbox);
		try {
			return $session->change($message, $request);
		} finally {
			$session->close();
		}
	}

	/**
	 * Opens one client and selects the folder, steps 1 and 2 above; the caller closes the session.
	 *
	 * @param string $userId authenticated user UID
	 * @param object $account OCA\Mail\Account the user owns
	 * @param object $mailbox OCA\Mail\Db\Mailbox of that account, as stored now
	 * @param bool $writable false to read the flags only: the folder is then opened with EXAMINE, which changes nothing on the server
	 * @return MailFlagSession the selected folder, in the UID generation of its cache
	 * @throws MailFlagRefusal when the cache is of another UID generation or the server failed; nothing is left open
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function open(string $userId, object $account, object $mailbox, bool $writable = true): MailFlagSession {
		$mapper = $this->services->imapMessageMapper($userId);
		$factory = $this->services->clientFactory($userId);
		$cached = MailCacheGeneration::of($mailbox);
		if ($cached === null) {
			throw MailFlagRefusal::folder();
		}
		$client = null;
		try {
			$client = $factory->getClient($account, false);
			$name = (string)$mailbox->getName();
			if ($this->uidValidity($client, $name) !== $cached) {
				throw MailFlagRefusal::folder();
			}
			$client->openMailbox($name, constant(self::CLIENT_CLASS . ($writable ? '::OPEN_READWRITE' : '::OPEN_READONLY')));
			if ($this->uidValidity($client, $name) !== $cached) {
				throw MailFlagRefusal::folder();
			}
			$session = new MailFlagSession($client, $mapper, $mailbox);
			if ($writable) {
				$session->requireWritable();
			}
			return $session;
		} catch (\Throwable $e) {
			MailFlagSession::logout($client);
			throw $e instanceof MailFlagRefusal ? $e : MailFlagRefusal::server($e);
		}
	}

	/**
	 * The UIDVALIDITY of the folder, with the flag wording when the server gives none.
	 *
	 * @param object $client Horde_Imap_Client_Socket of the Mail app
	 * @param string $mailbox folder name
	 * @return string the UIDVALIDITY, digits without leading zeros
	 * @throws ToolFailure when the server gives none
	 */
	private function uidValidity(object $client, string $mailbox): string {
		try {
			return $this->generation->uidValidity($client, $mailbox);
		} catch (ToolFailure $e) {
			throw MailFlagRefusal::server($e);
		}
	}
}
