<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mail\Exception\ClientException;
use OCA\Mcp\Modules\Mail\Integration\MailVersionProfile;
use OCP\AppFramework\Db\DoesNotExistException;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Exception/ClientException.php';
require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';

/**
 * A Mail app with folders, messages and an IMAP server in memory, behind the same MailServices the message tools use.
 *
 * Every service is a strict {@see RecordingDouble}, so a sync, a flag change or any write is an error. The message
 * mapper filters like the Mail mapper (grouping by thread unless told not to, as SearchQuery does since Mail 5.5) and
 * orders by the stored date only, returning messages of the same date in an order
 * opposite to the tools' own and limited to the page, as the real query may: a pager that ended a page inside a date
 * would lose messages here. The IMAP side records every command (`imap:status`, `imap:fetch:<items>`, `imap:uidsearch`, `imap:body`,
 * `imap:attachment:<part>`, `imap:select`, `imap:store:<+|-><flag>`, `imap:move:<destination>`, `imap:logout`); only a
 * STORE of the IMAP message mapper changes the server flags it keeps per message (`serverFlags`), only a MOVE takes a
 * message off the server's source folder (`onServer`, recorded in `moved` with its new UID), and a STORE or MOVE on a
 * client that did not select the folder read-write is recorded with `(not selected)`. An attachment read on another client than the
 * last one handed out is recorded as `imap:attachment:<part>(other client)`.
 */
final class FakeMailMessageApp extends FakeMailApp {
	public ?MailVersionProfile $profile = null;
	public bool $loseSelectionAfterBody = false;
	public bool $cacheWriteFails = false;
	public bool $permanentKeywords = true;
	public bool $dropSelectionAfterStore = false;
	public bool $omitMoveUid = false;
	public bool $loseMoveReply = false;

	/** {@inheritDoc} */
	public function versionProfile(): MailVersionProfile {
		return $this->profile ?? parent::versionProfile();
	}

	/** Native tag fixture, initialized lazily. */
	private ?FakeMailTags $tagStore = null;
	/** @return FakeMailTags Native tag associations and attempts. */
	public function tags(): FakeMailTags { return $this->tagStore ??= new FakeMailTags($this->journal); }
	/** @param string $userId Actor. @return object Native tag mapper. */
	public function tagMapper(string $userId): object { $this->assertOn(); return $this->tags()->mapper($userId); }

	/** @var array<int, array<string, mixed>> folders by id */
	public array $folders = [];

	/** @var array<int, array<string, mixed>> messages by id */
	public array $messages = [];

	/** @var array<string, string> UIDVALIDITY of each folder on the server, by folder name (default 7) */
	public array $uidValidity = [];

	/**
	 * @var array<string, string> UIDVALIDITY a folder has once a client opens it, by folder name, when it was recreated
	 *     between a STATUS and the first SELECT/EXAMINE (default: the one of $uidValidity)
	 */
	public array $uidValidityOnOpen = [];

	/** @var array<string, string> Changed selection generation reported after a metadata FETCH, by folder name. */
	public array $uidValidityAfterFetch = [];

	/** Whether the next getImapMessage() throws a server error. */
	public bool $serverFails = false;

	/** Search query handed out instead of a new FakeSearchQuery, to stand for another Mail release. */
	public ?object $searchQuery = null;

	/** Whether the next getAttachment() throws a server error. */
	public bool $attachmentFails = false;

	/** Whether the next STORE throws a server error. */
	public bool $storeFails = false;

	/** @var \Closure(int, string): bool|null what the server does with a STORE of this UID and signed flag: false ignores it, a throw loses the connection */
	public ?\Closure $onStore = null;

	/**
	 * @var \Closure(int, int): mixed|null runs before the server answers a FETCH, for each UID asked, with how many were asked at once;
	 *     a throw is a failure Horde lets through, false a connection lost the way Horde hides it: an empty answer, and no selection left;
	 *     'refused' the NO or BAD it hides as well: no entry for that UID, and the selection stays
	 */
	public ?\Closure $onFetch = null;

	/** @var \Closure(): mixed|null runs before the server answers a UID SEARCH; a throw is a refusal, false a connection lost, which Horde reports */
	public ?\Closure $onSearch = null;

	/** Whether a read-write SELECT throws a server error. */
	public bool $selectFails = false;
	/** The first server STATUS fails while authenticating. */
	public bool $loginFails = false;

	/** Mode Horde reports of the selection: OPEN_READWRITE, or OPEN_READONLY (1) when the server answered READ-ONLY. */
	public int $openMode = 2;

	/** @var list<bool> whether each IMAP client was asked with the Horde cache of the Mail app */
	public array $cachedClients = [];

	/** @var list<int> FETCH items the server leaves out of its answer */
	public array $omittedItems = [];

	/** Whether the next MOVE throws a server error. */
	public bool $moveFails = false;

	/**
	 * Whether the next MOVE copies the message to the destination, keeps the original and then throws, as a UID COPY
	 * that succeeded before the UID EXPUNGE of the fallback, or its answer, was lost.
	 */
	public bool $copyThenFails = false;

	/** @var list<string> capabilities the IMAP server reports (Horde's `capability`) */
	public array $capabilities = ['MOVE', 'UIDPLUS'];

	/** Whether reading the capabilities throws. */
	public bool $capabilityFails = false;

	/** @var list<array{id:int, mailbox:string}> messages the server copied while keeping the original */
	public array $copied = [];

	/**
	 * How the next draft save fails: null (it works), 'refused' (ClientException before any write) or 'after' (the draft
	 * is appended, then the save throws).
	 */
	public ?string $draftFails = null;

	/**
	 * What the next Outbox send records: the status and whether the message was built (a Message-ID header), or 'save' /
	 * 'send' for a save or a send that throws.
	 *
	 * @var array{status:int|null, built:bool}|string
	 */
	public array|string $sendOutcome = ['status' => 12, 'built' => true];

	/** @var list<array{id:int, type:int, accountId:int, subject:string, body:string, sendAt:int|null, to:list<array{email:string, label:string}>, cc:list<array{email:string, label:string}>, bcc:list<array{email:string, label:string}>, attachments:array<mixed>}> messages saved to the Outbox */
	public array $outbox = [];

	/** @var array<int,FakeLocalMessage> records available for native Outbox read-back */
	private array $staged = [];

	/** UID the next draft save returns instead of the one it gives the draft; null keeps the real one. */
	public ?int $draftUidAnswer = null;

	/** @var list<array{mailbox:string, to:string, cc:string, bcc:string, subject:string, body:string, attachments:array<mixed>, html:bool, previous:mixed, uid:int}> drafts the server holds */
	public array $drafts = [];

	/** Class name the services give for the Mail delete event. */
	public string $deleteEvent = 'OCA\\Mail\\Events\\MessageDeletedEvent';

	/** @var list<array{id:int, mailbox:string, uid:int}> messages the server moved, where they went */
	public array $moved = [];

	/** Class name the services give for the Mail flag event. */
	public string $flagEvent = 'OCA\\Mail\\Events\\MessageFlaggedEvent';

	/** The client the factory handed out last. */
	private ?object $lastClient = null;

	/** @var list<object> clients that selected a folder read-write */
	private array $selectingClients = [];

	/**
	 * Stores a cached folder of an account.
	 *
	 * @param int $accountId Mail account id
	 * @param array<string, mixed> $fields id, name, delimiter, unseen, messages, specialUse, cached, locked, selectable, and the three sync tokens
	 *     newToken/changedToken/vanishedToken (default: Horde tokens of UIDVALIDITY 7, as after a sync)
	 * @return self this app
	 */
	public function withFolder(int $accountId, array $fields): self {
		$token = self::syncToken('7');
		$this->folders[(int)$fields['id']] = $fields + ['accountId' => $accountId, 'specialUse' => '[]', 'cached' => true, 'locked' => false, 'selectable' => true,
			'delimiter' => '.', 'unseen' => 0, 'messages' => 0, 'newToken' => $token, 'changedToken' => $token, 'vanishedToken' => $token];
		return $this;
	}

	/**
	 * A sync token as Horde_Imap_Client_Base::getSyncToken() writes it.
	 *
	 * @param string $uidValidity UIDVALIDITY of the token
	 * @return string the token
	 */
	public static function syncToken(string $uidValidity): string {
		return base64_encode('U12,V' . $uidValidity . ',H34');
	}

	/**
	 * Stores a cached message with what the IMAP server holds for it.
	 *
	 * @param int $mailboxId folder id
	 * @param array<string, mixed> $fields id, uid, subject, sentAt, from, to, cc, seen, flagged, attachments,
	 *     messageId, threadRootId, preview, body, html (sanitized), rawHtml (the original, null if unavailable),
	 *     plainBody (when both parts exist), size (RFC822.SIZE), serverMessageId,
	 *     replyTo (the Reply-To of the envelope, label and email pairs; default none),
	 *     structure (the BODYSTRUCTURE, a FakeMimePart), attachmentContents (decoded content by part number) and
	 *     serverFlags (the IMAP flags on the server, lower case; default: from seen and flagged)
	 * @return self this app
	 */
	public function withMessage(int $mailboxId, array $fields): self {
		$id = (int)$fields['id'];
		$fields['serverFlags'] ??= array_values(array_filter([($fields['seen'] ?? false) ? '\\seen' : null, ($fields['flagged'] ?? false) ? '\\flagged' : null]));
		$this->messages[$id] = $fields + [
			'mailboxId' => $mailboxId, 'uid' => $id, 'subject' => 'Subject ' . $id, 'sentAt' => 1_790_000_000, 'from' => [['Sender', 'sender@example.com']],
			'to' => [['Alice', 'alice@example.com']], 'cc' => [], 'bcc' => [], 'seen' => false, 'flagged' => false, 'answered' => false,
			'attachments' => false, 'messageId' => '<m' . $id . '@example.com>', 'inReplyTo' => null, 'threadRootId' => null, 'preview' => null,
			'body' => 'Body of ' . $id, 'html' => null, 'size' => 2000, 'attachmentList' => [], 'structure' => null, 'attachmentContents' => [],
		];
		return $this;
	}

	/**
	 * The mailbox mapper, answering only findAll() for the folders of this app.
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\Db\MailboxMapper
	 */
	public function mailboxMapper(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('MailboxMapper', [
			'findAll' => fn (object $account): array => array_map($this->folder(...),
				array_values(array_filter($this->folders, static fn (array $f): bool => $f['accountId'] === $account->getId()))),
		], $this->journal);
	}

	/**
	 * The message mapper, answering only findIdsByQuery() and findByIds().
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\Db\MessageMapper
	 */
	public function messageMapper(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('MessageMapper', [
			'update' => function (FakeMailCachedMessage $message): void {
				if ($this->cacheWriteFails) {
					throw new \RuntimeException('Cache write failed');
				}
				$this->persistCacheFields($message);
			},
			'updateBulk' => function (object $account, bool $permflagsEnabled, FakeMailCachedMessage ...$messages): array {
				foreach ($messages as $message) {
					if ($this->cacheWriteFails) {
						throw new \RuntimeException('Cache write failed');
					}
					if ($permflagsEnabled) {
						$id = $account->getUserId() . ':' . $message->getMessageId();
						$this->tags()->links[$id] = array_map(static fn (object $tag): int => $tag->getId(), $message->tags);
					} else {
						$this->persistCacheFields($message);
					}
				}
				return $messages;
			},
			'findIdsByQuery' => fn (object $mailbox, FakeSearchQuery $query, string $sort, ?int $limit, ?array $uids = null): array => $this->ids($mailbox->getId(), $query, $sort, $limit, $uids),
			'findByIds' => fn (string $uid, array $ids, string $sort): array => array_values(array_map($this->message(...),
				array_filter($this->messages, static fn (array $m): bool => in_array($m['id'], $ids, true)))),
		], $this->journal);
	}

	/** @param FakeMailCachedMessage $message Native message to persist. @return void */
	private function persistCacheFields(FakeMailCachedMessage $message): void {
		$this->messages[$message->id()] = $message->cacheFields() + $this->messages[$message->id()];
	}

	/**
	 * The mail manager, answering only getMessage(), getMailbox(), getThread() and getImapMessage().
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\Service\MailManager
	 */
	public function mailManager(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('MailManager', [
			'isPermflagsEnabled' => static fn (): bool => true,
			'findMessages' => $this->bodySearch(...),
			'tagMessage' => $this->tags()->apply(...),
			'tagMessagesWithClient' => function (object $client, object $account, object $mailbox, array $messages, object $tag, bool $add): void { foreach ($messages as $message) { $this->tags()->apply($account, $mailbox->getName(), $message, $tag, $add); } },
			'getMessage' => function (string $uid, int $id): object {
				$row = $this->messages[$id] ?? null;
				if ($row === null || $this->ownerOfFolder($row['mailboxId']) !== $uid) {
					throw new DoesNotExistException('missing');
				}
				return $this->message($row);
			},
			'getMailbox' => function (string $uid, int $id): object {
				if (!isset($this->folders[$id]) || $this->ownerOfFolder($id) !== $uid) {
					throw new ClientException('missing');
				}
				return $this->folder($this->folders[$id]);
			},
			'getThread' => fn (object $account, string $root): array => array_values(array_map($this->message(...), array_filter($this->messages,
				fn (array $m): bool => $m['threadRootId'] === $root && $this->folders[$m['mailboxId']]['accountId'] === $account->getId()))),
			'getImapMessage' => function (object $client, object $account, object $mailbox, int $uid, bool $loadBody = false): object {
				$this->journal[] = $loadBody ? 'imap:body' : 'imap:envelope';
				if ($this->serverFails) {
					throw new \RuntimeException('IMAP said: secret mailbox detail');
				}
				foreach ($this->messages as $row) {
					if ($row['mailboxId'] === $mailbox->getId() && $row['uid'] === $uid) {
						return $this->imapMessage($row);
					}
				}
				throw new \RuntimeException('gone');
			},
		], $this->journal);
	}

	/**
	 * The body search provider of the Mail app: matching UIDs of one folder, recorded as an IMAP SEARCH.
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\IMAP\Search\Provider
	 */
	public function searchProvider(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('Provider', [
			'findMatches' => $this->bodySearch(...),
		], $this->journal);
	}

	/** @param object $account Owned account. @param object $mailbox Selected folder. @param FakeSearchQuery $query Body filters. @return list<int> Native matches. */
	private function bodySearch(object $account, object $mailbox, FakeSearchQuery $query): array {
		$this->journal[] = 'imap:search';
		$uids = [];
		foreach ($this->messages as $row) {
			if ($row['mailboxId'] === $mailbox->getId() && array_filter($query->bodies, static fn (string $b): bool => stripos($row['body'], $b) !== false) !== []) {
				$uids[] = $row['uid'];
			}
		}
		return $uids;
	}

	/**
	 * The IMAP client factory of the Mail app: one recording client per call.
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\IMAP\IMAPClientFactory
	 */
	public function clientFactory(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('IMAPClientFactory', [
			'getClient' => function (object $account, bool $useCache = true): object {
				$this->cachedClients[] = $useCache;
				return $this->lastClient = $this->client();
			},
		], $this->journal);
	}

	/**
	 * The IMAP message mapper of the Mail app, answering only getAttachment(): the decoded content of a part, read on
	 * the client it is given, recorded with the part number.
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\IMAP\MessageMapper
	 */
	public function imapMessageMapper(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('ImapMessageMapper', [
			'getAttachment' => function (object $client, string $mailbox, int $uid, string $id, string $owner): object {
				$this->journal[] = 'imap:attachment:' . $id . ($client === $this->lastClient ? '' : '(other client)');
				if ($this->attachmentFails) {
					throw new \RuntimeException('IMAP said: secret mailbox detail');
				}
				foreach ($this->messages as $row) {
					if ($this->folders[$row['mailboxId']]['name'] === $mailbox && $row['uid'] === $uid && isset($row['attachmentContents'][$id])) {
						return new RecordingDouble('Attachment', ['getContent' => static fn (): string => $row['attachmentContents'][$id]], $this->journal);
					}
				}
				throw new DoesNotExistException('Unable to load the attachment.');
			},
			'move' => function (object $client, string $source, array|int $uid, string $destination): array|int {
				if ($this->profile !== null && !is_array($uid)) {
					throw new \TypeError('Mail 6 expects a list of UIDs');
				}
				if (is_int($uid)) {
					return $this->moveOnServer($client, $source, $uid, $destination);
				}
				$newUid = $this->moveOnServer($client, $source, $uid[0], $destination);
				return $this->omitMoveUid ? [] : [$uid[0] => $newUid];
			},
			'find' => function (object $client, string $mailbox, int $uid, string $owner, bool $loadBody): object {
				if ($client !== $this->lastClient || $client->currentMailbox()['mailbox'] !== $mailbox) {
					throw new \RuntimeException('Unexpected IMAP session');
				}
				$this->journal[] = $loadBody ? 'imap:body' : 'imap:envelope';
				if ($this->loseSelectionAfterBody) {
					$client->dropSelection();
				}
				foreach ($this->messages as $row) {
					if ($this->folders[$row['mailboxId']]['name'] === $mailbox && $row['uid'] === $uid) {
						return $this->imapMessage($row);
					}
				}
				throw new \RuntimeException('gone');
			},
			'addFlag' => fn (object $client, object $mailbox, array $uids, string $flag) => $this->store($client, $mailbox, $uids, '+', $flag),
			'removeFlag' => fn (object $client, object $mailbox, array $uids, string $flag) => $this->store($client, $mailbox, $uids, '-', $flag),
		], $this->journal);
	}

	/**
	 * The Mail app's draft save, answering only saveDraft(): it appends to the Drafts folder the account settings name, on
	 * a client of its own (as MailTransmission does), and returns the account, the folder and the new UID.
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\Service\MailTransmission
	 */
	public function transmission(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('MailTransmission', [
			'saveDraft' => function (object $data, mixed $previous): array {
				if ($this->draftFails === 'refused') {
					throw new ClientException('No drafts mailbox configured');
				}
				$account = $data->account;
				$mailboxId = $account->getMailAccount()->getDraftsMailboxId();
				$name = $this->folders[$mailboxId]['name'];
				$this->journal[] = 'imap:append:' . $name;
				$uid = 500 + count($this->drafts);
				$this->drafts[] = ['mailbox' => $name, 'to' => $data->to, 'cc' => $data->cc, 'bcc' => $data->bcc, 'subject' => $data->subject,
					'body' => $data->body, 'attachments' => $data->attachments, 'html' => $data->html, 'previous' => $previous, 'uid' => $uid];
				if ($this->draftFails === 'after') {
					throw new \RuntimeException('IMAP said: secret mailbox detail');
				}
				return [$account, $this->folder($this->folders[$mailboxId]), $this->draftUidAnswer ?? $uid];
			},
		], $this->journal);
	}

	/**
	 * The Mail app's Outbox, answering only saveMessage() and sendMessage(), each recorded (`outbox:save`, `outbox:send`).
	 *
	 * @param string $userId authenticated user UID
	 * @return object strict double of OCA\Mail\Service\OutboxService
	 */
	public function outboxService(string $userId): object {
		$this->assertOn();
		return new RecordingDouble('OutboxService', [
			'saveMessage' => function (object $account, FakeLocalMessage $message, array $to, array $cc, array $bcc, array $attachments): FakeLocalMessage {
				$this->journal[] = 'outbox:save';
				if ($this->sendOutcome === 'save') {
					throw new \RuntimeException('DB said: secret detail');
				}
				$message->id = 700 + count($this->outbox);
				$message->status = 0;
				$this->outbox[] = ['id' => $message->id, 'type' => $message->type, 'accountId' => $message->accountId, 'subject' => $message->subject,
					'body' => $message->body, 'sendAt' => $message->sendAt, 'to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'attachments' => $attachments]
					+ ($message->inReplyToMessageId === null ? [] : ['inReplyToMessageId' => $message->inReplyToMessageId]);
				$this->staged[$message->id] = $message;
				return $message;
			},
			'getMessage' => function (int $id, string $userId): FakeLocalMessage {
				$this->journal[] = 'outbox:read';
				return $this->staged[$id];
			},
			'handleDraft' => function (object $account, int $id): void {
				$this->journal[] = 'outbox:consume-draft';
				$this->messages[$id]['onServer'] = false;
			},
			'sendMessage' => function (FakeLocalMessage $message, object $account): FakeLocalMessage {
				$this->journal[] = 'outbox:send';
				if ($this->sendOutcome === 'send') {
					throw new \RuntimeException('SMTP said: secret detail');
				}
				$message->status = $this->sendOutcome['status'];
				$message->raw = $this->sendOutcome['built'] ? "Message-ID: <sent-{$message->id}@example.com>\r\nSubject: {$message->subject}\r\n\r\n{$message->body}" : null;
				return $message;
			},
		], $this->journal);
	}

	/**
	 * A new outgoing local message.
	 *
	 * @param string $userId authenticated user UID
	 * @param int $accountId the account it is sent from
	 * @param string $subject subject
	 * @param string $body plain text
	 * @param string|null $inReplyToMessageId the Message-ID a reply answers
	 * @return object the message
	 */
	public function newOutgoingMessage(string $userId, int $accountId, string $subject, string $body, ?string $inReplyToMessageId = null): object {
		$this->assertOn();
		$message = new FakeLocalMessage(0, $accountId, $subject, $body, null);
		$message->inReplyToMessageId = $inReplyToMessageId;
		return $message;
	}

	/**
	 * The status values of the pinned Mail releases (mail-send-path.json).
	 *
	 * @param string $userId authenticated user UID
	 * @param list<string> $names constant names
	 * @return array<string, int> value by name
	 */
	public function localMessageStatuses(string $userId, array $names): array {
		$this->assertOn();
		$all = ['STATUS_RAW' => 0, 'STATUS_NO_SENT_MAILBOX' => 1, 'STATUS_SMPT_SEND_FAIL' => 10, 'STATUS_IMAP_SENT_MAILBOX_FAIL' => 11, 'STATUS_PROCESSED' => 12, 'STATUS_ERROR' => 13];
		return array_intersect_key($all, array_flip($names));
	}

	/**
	 * The message a draft save takes, with the recipient lists as the comma separated strings the Mail app would parse.
	 *
	 * @param string $userId authenticated user UID
	 * @param object $account the account
	 * @param string $to recipients
	 * @param string $cc copy recipients
	 * @param string $bcc blind copy recipients
	 * @param string $subject subject
	 * @param string $body plain text
	 * @return object a record of what OCA\Mail\Model\NewMessageData would hold
	 */
	public function newMessageData(string $userId, object $account, string $to, string $cc, string $bcc, string $subject, string $body, bool $html = false): object {
		$this->assertOn();
		return (object)['account' => $account, 'to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'subject' => $subject, 'body' => $body, 'attachments' => [], 'html' => $html];
	}

	/**
	 * The class name of the Mail delete event, as MailServices gives it.
	 *
	 * @param string $userId authenticated user UID
	 * @return string the class name
	 */
	public function deleteEventClass(string $userId): string {
		$this->assertOn();
		return $this->deleteEvent;
	}

	/**
	 * A MOVE of the IMAP message mapper: the server takes the message out of the source folder and gives it a new UID in
	 * the destination; the cache keeps its row until the Mail app is told (the delete event of the test).
	 *
	 * @param object $client the client it runs on
	 * @param string $source source folder name
	 * @param int $uid UID in the source
	 * @param string $destination destination folder name
	 * @return int the new UID
	 */
	private function moveOnServer(object $client, string $source, int $uid, string $destination): int {
		$this->journal[] = 'imap:move:' . $destination . (in_array($client, $this->selectingClients, true) ? '' : '(not selected)');
		if ($this->moveFails) {
			throw new \RuntimeException('IMAP said: secret mailbox detail');
		}
		foreach ($this->messages as $id => $row) {
			if ($this->folders[$row['mailboxId']]['name'] === $source && $row['uid'] === $uid && ($row['onServer'] ?? true) && $this->copyThenFails) {
				$this->copied[] = ['id' => $id, 'mailbox' => $destination];
				throw new \RuntimeException('IMAP said: connection lost after COPY');
			}
			if ($this->folders[$row['mailboxId']]['name'] === $source && $row['uid'] === $uid && ($row['onServer'] ?? true)) {
				$this->messages[$id]['onServer'] = false;
				$newUid = 1000 + count($this->moved);
				$this->moved[] = ['id' => $id, 'mailbox' => $destination, 'uid' => $newUid];
				if ($this->loseMoveReply) {
					throw new \RuntimeException('IMAP connection lost after MOVE');
				}
				return $newUid;
			}
		}
		throw new \RuntimeException('gone');
	}

	/**
	 * The class name of the Mail flag event, as MailServices gives it.
	 *
	 * @param string $userId authenticated user UID
	 * @return string the class name
	 */
	public function flagEventClass(string $userId): string {
		$this->assertOn();
		return $this->flagEvent;
	}

	/**
	 * A STORE of the IMAP message mapper: adds or removes one flag of the messages at those UIDs of the folder.
	 *
	 * @param object $client the client it runs on
	 * @param object $mailbox OCA\Mail\Db\Mailbox
	 * @param list<int> $uids UIDs
	 * @param string $sign + or -
	 * @param string $flag IMAP flag
	 * @return void
	 */
	private function store(object $client, object $mailbox, array $uids, string $sign, string $flag): void {
		$this->journal[] = 'imap:store:' . $sign . $flag . (in_array($client, $this->selectingClients, true) ? '' : '(not selected)');
		if ($this->storeFails) {
			throw new \RuntimeException('IMAP said: secret mailbox detail');
		}
		if ($this->onStore !== null && !($this->onStore)($uids[0], $sign . $flag)) {
			return;
		}
		foreach ($this->messages as $id => $row) {
			if ($row['mailboxId'] === $mailbox->getId() && in_array($row['uid'], $uids, true)) {
				$flags = array_values(array_diff($row['serverFlags'], [$flag]));
				$this->messages[$id]['serverFlags'] = $sign === '+' ? [...$flags, $flag] : $flags;
			}
		}
		if ($this->dropSelectionAfterStore) {
			$client->dropSelection();
		}
	}

	/**
	 * A new search query.
	 *
	 * @param string $userId authenticated user UID
	 * @return object FakeSearchQuery
	 */
	public function newSearchQuery(string $userId): object {
		$this->assertOn();
		return $this->searchQuery ?? new FakeSearchQuery();
	}

	/**
	 * A flag condition, as an array the fake mapper reads.
	 *
	 * @param string $userId authenticated user UID
	 * @param string $constant SEEN, FLAGGED or DELETED
	 * @param bool $isSet whether the flag must be set
	 * @return object never returned: arrays stand for flags here
	 */
	public function flag(string $userId, string $constant, bool $isSet): object {
		return new \ArrayObject(['flag' => $constant, 'set' => $isSet]);
	}

	/**
	 * Every IMAP command recorded.
	 *
	 * @return list<string> imap:* entries in order
	 */
	public function imapCommands(): array {
		return array_values(array_filter($this->journal->getArrayCopy(), static fn (string $call): bool => str_starts_with($call, 'imap:')));
	}

	/**
	 * Throws like MailServices when Mail is off.
	 *
	 * @return void
	 */
	private function assertOn(): void {
		if (!$this->enabled) {
			throw new \OCA\Mcp\Modules\Mail\MailUnavailableException();
		}
	}

	/**
	 * The owner of the account of a folder.
	 *
	 * @param int $mailboxId folder id
	 * @return string|null owner UID
	 */
	private function ownerOfFolder(int $mailboxId): ?string {
		$accountId = $this->folders[$mailboxId]['accountId'] ?? null;
		foreach ($this->accounts as $row) {
			if ($row['id'] === $accountId) {
				return $row['owner'];
			}
		}
		return null;
	}

	/**
	 * Ids matching a query in one folder: send date descending, same dates in ascending id order, page-limited.
	 *
	 * @param int $mailboxId folder id
	 * @param FakeSearchQuery $query filters
	 * @param string $sort DESC
	 * @param int|null $limit page size
	 * @param list<int>|null $uids UIDs of the body search
	 * @return list<int> ids
	 */
	private function ids(int $mailboxId, FakeSearchQuery $query, string $sort, ?int $limit, ?array $uids): array {
		// As findIdsByChunkedParameter() of the Mail mapper: a UID list is applied chunk by chunk, so an empty one runs
		// no query and finds nothing, whatever the other filters.
		if ($uids === []) {
			$this->journal[] = 'MessageMapper:no-query';
			return [];
		}
		$rows = array_values(array_filter($this->messages, function (array $m) use ($mailboxId, $query, $uids): bool {
			if ($m['mailboxId'] !== $mailboxId) {
				return false;
			}
			// As recipientsMatch() of the Mail mapper: within one field any fragment matches (label or address); fields AND.
			if ($query->tags !== []) {
				$matchesTag = false;
				foreach ($this->tags()->links as $key => $ids) {
					// Native Mail joins tag ids by Message-ID, without an owner predicate.
					if (str_ends_with($key, ':' . $m['messageId']) && array_intersect($query->tags, $ids) !== []) { $matchesTag = true; }
				}
				if (!$matchesTag) { return false; }
			}
			foreach (['from' => $query->from, 'to' => $query->to, 'cc' => $query->cc] as $field => $fragments) {
				if ($fragments !== [] && array_filter($m[$field], static fn (array $a): bool => array_filter($fragments,
					static fn (string $fragment): bool => stripos((string)$a[0], $fragment) !== false || stripos((string)$a[1], $fragment) !== false) !== []) === []) {
					return false;
				}
			}
			// As the Mail mapper: with both a subject and a body search, either one matches.
			$subject = array_filter($query->subjects, static fn (string $s): bool => stripos($m['subject'], $s) !== false) !== [];
			$body = $uids !== null && in_array($m['uid'], $uids, true);
			$text = match (true) {
				$uids !== null && $query->subjects !== [] => $subject || $body,
				$uids !== null => $body,
				$query->subjects !== [] => $subject,
				default => true,
			};
			if (!$text) {
				return false;
			}
			if ($query->start !== null && $m['sentAt'] < (int)$query->start || $query->end !== null && $m['sentAt'] > (int)$query->end) {
				return false;
			}
			if ($query->cursor !== null && $m['sentAt'] >= $query->cursor || $query->hasAttachments && !$m['attachments']) {
				return false;
			}
			foreach ($query->flags as $flag) {
				$value = ['SEEN' => $m['seen'], 'FLAGGED' => $m['flagged'], 'DELETED' => $m['deleted'] ?? false][$flag['flag']];
				if ($value !== $flag['set']) {
					return false;
				}
			}
			return true;
		}));
		if ($query->threaded) {
			// As the self-join of MessageMapper::findIdsByQuery(): only the newest message of each thread of the folder.
			$rows = array_values(array_filter($rows, static fn (array $m): bool => $m['threadRootId'] === null || array_filter($rows,
				static fn (array $o): bool => $o['threadRootId'] === $m['threadRootId'] && [$o['sentAt'], $o['messageId']] > [$m['sentAt'], $m['messageId']]) === []));
		}
		usort($rows, static fn (array $a, array $b): int => [$b['sentAt'], $a['id']] <=> [$a['sentAt'], $b['id']]);
		return array_map(static fn (array $m): int => $m['id'], $limit === null ? $rows : array_slice($rows, 0, $limit));
	}

	/**
	 * A strict double of OCA\Mail\Db\Mailbox.
	 *
	 * @param array<string, mixed> $row stored folder
	 * @return object the double
	 */
	private function folder(array $row): object {
		return new RecordingDouble('Mailbox', [
			'getId' => static fn (): int => $row['id'],
			'getName' => static fn (): string => $row['name'],
			'getDelimiter' => static fn (): ?string => $row['delimiter'],
			'getUnseen' => static fn (): ?int => $row['unseen'],
			'getMessages' => static fn (): ?int => $row['messages'],
			'getAccountId' => static fn (): int => $row['accountId'],
			'getSpecialUse' => static fn (): string => $row['specialUse'],
			'getSelectable' => static fn (): ?bool => $row['selectable'],
			'isCached' => static fn (): bool => $row['cached'],
			'hasLocks' => static fn (int $now): bool => $row['locked'],
			'getSyncNewToken' => static fn (): ?string => $row['newToken'],
			'getSyncChangedToken' => static fn (): ?string => $row['changedToken'],
			'getSyncVanishedToken' => static fn (): ?string => $row['vanishedToken'],
		], $this->journal);
	}

	/**
	 * A strict double of OCA\Mail\Db\Message.
	 *
	 * @param array<string, mixed> $row stored message
	 * @return object the double
	 */
	private function message(array $row): object {
		$list = fn (array $addresses): object => $this->addressList($addresses);
		$readers = new RecordingDouble('Message', [
			'getId' => static fn (): int => $row['id'],
			'getSubject' => static fn (): string => $row['subject'],
			'getSentAt' => static fn (): int => $row['sentAt'],
			'getFlagAttachments' => static fn (): bool => $row['attachments'],
			'getPreviewText' => static fn (): ?string => $row['preview'],
			'getMessageId' => static fn (): ?string => $row['messageId'],
			'getInReplyTo' => static fn (): ?string => $row['inReplyTo'],
			'getThreadRootId' => static fn (): ?string => $row['threadRootId'],
			'getFrom' => static fn (): object => $list($row['from']),
			'getTo' => static fn (): object => $list($row['to']),
			'getCc' => static fn (): object => $list($row['cc']),
			'getBcc' => static fn (): object => $list($row['bcc']),
		], $this->journal);
		return new FakeMailCachedMessage($row['id'], array_intersect_key($row, array_flip(['uid', 'mailboxId', 'seen', 'flagged', 'answered'])), $readers, $this->journal);
	}

	/**
	 * A double of OCA\Mail\AddressList.
	 *
	 * @param list<array{0:string|null, 1:string|null}> $addresses label and email pairs
	 * @return object the double
	 */
	private function addressList(array $addresses): object {
		return new RecordingDouble('AddressList', [
			'iterate' => fn (): \Generator => (function () use ($addresses): \Generator {
				foreach ($addresses as [$label, $email]) {
					yield new RecordingDouble('Address', ['getLabel' => static fn (): ?string => $label, 'getEmail' => static fn (): ?string => $email], $this->journal);
				}
			})(),
		], $this->journal);
	}

	/**
	 * A double of OCA\Mail\Model\IMAPMessage, as the Mail fetcher builds it with the body.
	 *
	 * @param array<string, mixed> $row stored message
	 * @return object the double
	 */
	private function imapMessage(array $row): object {
		$raw = array_key_exists('rawHtml', $row) ? $row['rawHtml'] : $row['html'];
		$hasHtml = $row['html'] !== null || is_string($raw);
		$methods = new RecordingDouble('IMAPMessage', [
			'getPlainBody' => static fn (): string => $row['plainBody'] ?? ($hasHtml ? '' : $row['body']),
			'getHtmlBody' => static fn (int $id): string => (string)$row['html'],
			'jsonSerialize' => static fn (): array => ['hasHtmlBody' => $hasHtml],
			'getAttachments' => static fn (): array => $row['attachmentList'],
			'getReplyTo' => fn (): object => $this->addressList($row['replyTo'] ?? []),
			'getMessageId' => static fn (): string => $row['serverMessageId'] ?? (string)$row['messageId'],
			'isEncrypted' => static fn (): bool => false,
			'isSigned' => static fn (): bool => false,
		], $this->journal);
		return new class($methods, $raw) {
			/** A public typed field like the native IMAP message; uninitialized if the raw part cannot be read. */
			public string $htmlMessage;

			/** @param RecordingDouble $methods native method double @param string|null $raw original MIME HTML */
			public function __construct(private RecordingDouble $methods, ?string $raw) {
				if ($raw !== null) {
					$this->htmlMessage = $raw;
				}
			}

			/** @param string $name native method @param list<mixed> $arguments method arguments @return mixed native result */
			public function __call(string $name, array $arguments): mixed {
				return $this->methods->$name(...$arguments);
			}
		};
	}

	/**
	 * A recording Horde IMAP client of the Mail app.
	 *
	 * @return object the double
	 */
	private function client(): object {
		// Like the Horde client: a FETCH opens the folder (EXAMINE), whose UIDVALIDITY is then the one of the selection,
		// and a later STATUS of the selected folder answers from that state without a command to the server.
		$selected = [];
		$examined = false;
		$dropped = false;
		$double = null;
		return $double = new RecordingDouble('Client', [
			'status' => function (string $mailbox, int $item) use (&$selected): array {
				if ($this->loginFails) { throw new \RuntimeException('private authentication error'); }
				if ($item === \Horde_Imap_Client::STATUS_PERMFLAGS) {
					$this->journal[] = 'imap:permflags';
					return ['permflags' => isset($selected[$mailbox]) && $this->permanentKeywords ? ['\\*'] : []];
				}
				if (isset($selected[$mailbox])) {
					$this->journal[] = 'imap:status(selected)';
					return ['uidvalidity' => (int)$selected[$mailbox]];
				}
				$this->journal[] = 'imap:status';
				return ['uidvalidity' => (int)($this->uidValidity[$mailbox] ?? '7')];
			},
			'fetch' => function (string $mailbox, \Horde_Imap_Client_Fetch_Query $query, array $options) use (&$selected, &$dropped): object {
				if ($dropped) {
					$this->journal[] = 'imap:reconnect';
				}
				$selected[$mailbox] ??= $this->uidValidityOnOpen[$mailbox] ?? $this->uidValidity[$mailbox] ?? '7';
				$this->journal[] = 'imap:fetch:' . implode(',', $query->items);
				$uids = $options['ids']->ids;
				$entries = [];
				foreach ($uids as $uid) {
					$answer = $this->onFetch === null ? null : ($this->onFetch)($uid, count($uids));
					if ($answer === 'refused') {
						continue;
					}
					if ($answer === false) {
						$selected = [];
						$dropped = true;
						return new RecordingDouble('FetchResults', ['first' => static fn (): ?object => null, 'offsetGet' => static fn (int $asked): ?object => null], $this->journal);
					}
					foreach ($this->messages as $row) {
						if ($this->folders[$row['mailboxId']]['name'] === $mailbox && $row['uid'] === $uid && ($row['onServer'] ?? true)) {
							$entries[$uid] = $row;
						}
					}
				}
				$selected[$mailbox] = $this->uidValidityAfterFetch[$mailbox] ?? $selected[$mailbox];
				$entry = fn (?int $uid): ?object => $uid !== null && isset($entries[$uid]) ? $this->fetchData($entries[$uid]) : null;
				return new RecordingDouble('FetchResults', ['first' => fn (): ?object => $entry(array_key_first($entries)), 'offsetGet' => $entry], $this->journal);
			},
			'search' => function (string $mailbox, \Horde_Imap_Client_Search_Query $query) use (&$selected, &$dropped): array {
				$this->journal[] = $dropped ? 'imap:reconnect' : 'imap:uidsearch';
				if ($this->onSearch !== null && ($this->onSearch)() === false) {
					$selected = [];
					$dropped = true;
					throw new \RuntimeException('IMAP said: secret mailbox detail');
				}
				$there = array_column(array_filter($this->messages, fn (array $row): bool => $this->folders[$row['mailboxId']]['name'] === $mailbox && ($row['onServer'] ?? true)), 'uid');
				return ['match' => new \Horde_Imap_Client_Ids(array_values(array_intersect($query->uids, $there)))];
			},
			'dropSelection' => static function () use (&$selected): void { $selected = []; },
			'currentMailbox' => function () use (&$selected, &$examined): ?array {
				return $selected === [] ? null : ['mailbox' => array_key_last($selected), 'mode' => $examined ? \Horde_Imap_Client::OPEN_READONLY : $this->openMode];
			},
			'openMailbox' => function (string $mailbox, int $mode) use (&$selected, &$examined, &$double): void {
				$examined = $mode === \Horde_Imap_Client::OPEN_READONLY;
				$this->journal[] = $examined ? 'imap:examine' : 'imap:select';
				if ($this->selectFails) {
					throw new \RuntimeException('IMAP said: secret mailbox detail');
				}
				$this->selectingClients[] = $double;
				$selected[$mailbox] = $this->uidValidityOnOpen[$mailbox] ?? $this->uidValidity[$mailbox] ?? '7';
			},
			'logout' => function (): void {
				$this->journal[] = 'imap:logout';
			},
		], $this->journal, [
			// Horde_Imap_Client_Base::$capability: what the server reported at login, no command of its own here.
			'capability' => function (): object {
				if ($this->capabilityFails) {
					throw new \RuntimeException('IMAP said: secret capability detail');
				}
				return new RecordingDouble('Capability', [
					'query' => fn (string $capability): bool => in_array(strtoupper($capability), $this->capabilities, true),
				], $this->journal);
			},
		]);
	}

	/**
	 * The metadata of one message, as Horde_Imap_Client_Data_Fetch carries it.
	 *
	 * @param array<string, mixed> $row stored message
	 * @return object the double
	 */
	private function fetchData(array $row): object {
		return new RecordingDouble('FetchData', [
			'getSize' => static fn (): mixed => $row['size'],
			'getEnvelope' => static fn (): object => (object)['message_id' => $row['serverMessageId'] ?? (string)$row['messageId']],
			'getStructure' => static fn (): ?object => $row['structure'],
			'getFlags' => fn (): array => in_array(\Horde_Imap_Client::FETCH_FLAGS, $this->omittedItems, true) ? [] : $row['serverFlags'],
			'exists' => fn (int $item): bool => !in_array($item, $this->omittedItems, true),
		], $this->journal);
	}
}
