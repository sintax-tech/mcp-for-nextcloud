<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;
use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use OCA\Mcp\Modules\Mail\Presentation\{MailMessages, MailTagMessages};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Checks UID identity on the Mail app's client and keeps that selection for its native tag writer. */
final class MailTagSession {
	/** @param MailServices $services Official Mail client factory. @param MailBodyPreflight $generation Existing UIDVALIDITY reader. */
	public function __construct(private MailServices $services, private MailBodyPreflight $generation = new MailBodyPreflight()) {}

	/** @param string $userId Actor. @param array{account:object,mailbox:object,message:object} $found Admitted objects. @param callable(object):void $write Official native writer on this selection. @return void No writes before all identity checks pass. @throws ToolFailure Before any attempt, for a stale or absent selected message. @throws MailTagWriteFailure When the native write may have taken effect. */
	public function run(string $userId, array $found, callable $write): void {
		$cached = MailCacheGeneration::of($found['mailbox']);
		if ($cached === null) { throw new ToolFailure(MailMessages::messageChanged()); }
		$client = null;
		try {
			$client = $this->services->clientFactory($userId)->getClient($found['account']);
			$name = (string)$found['mailbox']->getName();
			if ($this->generation->uidValidity($client, $name) !== $cached) { throw new ToolFailure(MailMessages::messageChanged()); }
			$client->openMailbox($name, constant('Horde_Imap_Client::OPEN_READWRITE'));
			if ($this->generation->uidValidity($client, $name) !== $cached) { throw new ToolFailure(MailMessages::messageChanged()); }
			$queryClass = 'Horde_Imap_Client_Fetch_Query';
			$idsClass = 'Horde_Imap_Client_Ids';
			$query = new $queryClass();
			$query->envelope();
			$fetch = $client->fetch($name, $query, ['ids' => new $idsClass([(int)$found['message']->getUid()])])->first();
			if ($fetch === null) { throw new ToolFailure(MailMessages::messageNotFound()); }
			if (!MailBodyPreflight::sameMessage((string)$found['message']->getMessageId(), (string)($fetch->getEnvelope()->message_id ?? ''))) { throw new ToolFailure(MailMessages::messageChanged()); }
			$write($client);
		} catch (ToolFailure|MailTagWriteFailure $error) { throw $error; }
		catch (\Throwable $error) { throw new ToolFailure(MailTagMessages::unavailable(), 0, $error); }
		finally {
			try { $client?->logout(); } catch (\Throwable) { /* The native connection may already be closed. */ }
		}
	}
}
