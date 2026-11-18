<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * MailReplyPathReader refuses a release instead of recording a weaker fact. The sources here are written for the test:
 * each method that decides a fact is in the accepted form (the handler, the lookup, the Outbox send and getReplyTo() are
 * the exact forms of MailReplyForms), and each mutation is one change a Mail release could make. Every mutation must
 * stop the reader, so the generator never writes a fixture from it.
 */
final class MailReplyPathReaderTest extends TestCase {
	/**
	 * @return array<string, string> sources the reader accepts, by key of MailReplyPathReader::FILES
	 */
	private static function sources(): array {
		$recipients = '$to, $cc, $bcc';
		return [
			'controller' => '<?php class OutboxController { public function create(int $accountId, array $to = [], array $cc = [], array $bcc = [], '
				. 'array $attachments = [], ?string $inReplyToMessageId = null, ) { $message = new LocalMessage(); '
				. '$message->setInReplyToMessageId($inReplyToMessageId); $this->service->saveMessage($account, $message, ' . $recipients . ', $attachments); } }',
			'local' => "<?php\n/**\n * @method void setInReplyToMessageId(?string \$id)\n */\nclass LocalMessage {\n\tprotected \$inReplyToMessageId;\n}\n",
			'outbox' => '<?php class OutboxService { ' . MailReplyForms::OUTBOX_SAVE . ' ' . MailReplyForms::OUTBOX_SEND . ' }',
			'transmission' => '<?php class MailTransmission { public function sendMessage(Account $account, LocalMessage $localMessage): void { '
				. '$fccHeaders = new Horde_Mime_Headers(); if (($inReplyTo = $localMessage->getInReplyToMessageId()) !== null) { '
				. '$fccHeaders->addHeader(\'References\', $inReplyTo); $fccHeaders->addHeader(\'In-Reply-To\', $inReplyTo); } '
				. '$sendHeaders = clone $fccHeaders; $mime->send(); } '
				. 'public function saveDraft(NewMessageData $message, ?Message $previousDraft = null): array { return []; } }',
			'mapper' => '<?php class MessageMapper { ' . MailReplyForms::FINDER . ' }',
			'handler' => '<?php class FlagRepliedMessageHandler { ' . MailReplyForms::handler('chain', 'message') . ' }',
			'message' => '<?php class Message { public function jsonSerialize(): array { return [ \'messageId\' => $this->getMessageId(), ]; } }',
			'fetcher' => '<?php class ImapMessageFetcher { public function fetchMessage(): IMAPMessage { return new IMAPMessage($this->uid, $id, [], '
				. 'AddressList::fromHorde($envelope->from), AddressList::fromHorde($envelope->to), AddressList::fromHorde($envelope->cc), '
				. 'AddressList::fromHorde($envelope->bcc), AddressList::fromHorde($envelope->reply_to), $this->decodeSubject($envelope)); } }',
			'imap' => '<?php class IMAPMessage { public function __construct(private int $messageId, private string $realMessageId, private array $flags, '
				. 'private AddressList $from, private AddressList $to, private AddressList $cc, private AddressList $bcc, private AddressList $replyTo, '
				. 'private string $subject) { } ' . MailReplyForms::REPLY_TO . ' }',
		];
	}

	/**
	 * The accepted sources give the recorded reply path, with the client of the handler form they use.
	 *
	 * @return void
	 */
	public function testTheAcceptedSourcesGiveTheRecordedPath(): void {
		$path = MailReplyPathReader::read(self::sources(), implode("\n", MailReplyPathReader::UI));
		self::assertSame(['References', 'In-Reply-To'], $path['thread']['headers']);
		self::assertSame(['explicit', 'explicit', false], [$path['limits']['recipients'], $path['limits']['attachments'], $path['limits']['quote']]);
		self::assertSame('IMAPMessage::getReplyTo()', $path['replyTo']['read']);
		self::assertSame('chain', $path['flagReplied']['client']);
		$own = self::sources();
		$own['handler'] = '<?php class FlagRepliedMessageHandler { ' . MailReplyForms::handler('own', 'exception') . ' }';
		self::assertSame('own', MailReplyPathReader::read($own, implode("\n", MailReplyPathReader::UI))['flagReplied']['client']);
	}

	/**
	 * @return array<string, array{string, string, string}> source key, text replaced and its replacement
	 */
	public static function mutations(): array {
		return [
			'handler without the read-only continue' => ['handler', "'w' ) ) { continue ; }", "'w' ) ) { }"],
			'handler without the Sent/Drafts continue' => ['handler', "'drafts' ) ) { continue ; }", "'drafts' ) ) { }"],
			'handler skipping one more folder' => ['handler', "\$mailbox -> isSpecialUse ( 'drafts' )", "\$mailbox -> isSpecialUse ( 'drafts' ) || \$mailbox -> isSpecialUse ( 'junk' )"],
			'handler before the copy to Sent' => ['handler', '!== LocalMessage :: STATUS_PROCESSED', '!== LocalMessage :: STATUS_RAW'],
			'handler with another flag' => ['handler', 'FLAG_ANSWERED', 'FLAG_SEEN'],
			'lookup narrowed to one folder' => ['mapper', ', IQueryBuilder :: PARAM_STR ) ) ;', ', IQueryBuilder :: PARAM_STR ) ) -> andWhere ( $qb -> expr ( ) -> eq ( \'messages.mailbox_id\' , 99 ) ) ;'],
			'Outbox send doing more than the chain' => ['outbox', 'return $this -> sendChain', '$this -> log ( ) ; return $this -> sendChain'],
			'Outbox save touching the reply' => ['outbox', '$message -> setAttachments ( [ ] ) ;', '$message -> setAttachments ( [ ] ) ; $message -> setInReplyToMessageId ( null ) ;'],
			'Outbox save dropping the attachments' => ['outbox', 'if ( $attachments === [ ] )', '$attachments = [ ] ; if ( $attachments === [ ] )'],
			'a third header from the reply' => ['transmission', "\$fccHeaders->addHeader('In-Reply-To', \$inReplyTo);", "\$fccHeaders->addHeader('In-Reply-To', \$inReplyTo); \$fccHeaders->addHeader('X-Thread', \$inReplyTo);"],
			'an unknown statement in the reply block' => ['transmission', "\$fccHeaders->addHeader('References', \$inReplyTo);", "\$inReplyTo = trim(\$inReplyTo); \$fccHeaders->addHeader('References', \$inReplyTo);"],
			'a nested condition in the reply block' => ['transmission', "\$fccHeaders->addHeader('References', \$inReplyTo);", "if (\$x) { \$fccHeaders->addHeader('References', \$inReplyTo); }"],
			'the reply read twice by the send' => ['transmission', '$mime->send();', '$quote = $localMessage->getInReplyToMessageId(); $mime->send();'],
			'A: the Message-ID set again after the answered one' => ['controller', '$message->setInReplyToMessageId($inReplyToMessageId);',
				'$message->setInReplyToMessageId($inReplyToMessageId); $message->setInReplyToMessageId(null);'],
			'B: the recipients emptied before the save' => ['controller', '$this->service->saveMessage', '$to = []; $cc = []; $bcc = []; $this->service->saveMessage'],
			'C: the attachments emptied before the save' => ['controller', '$this->service->saveMessage', '$attachments = []; $this->service->saveMessage'],
			'D: References overwritten after the thread block' => ['transmission', '} $sendHeaders = clone', "} \$fccHeaders->addHeader('References', '<other@example.test>'); \$sendHeaders = clone"],
			'the header container rebuilt after the thread block' => ['transmission', '} $sendHeaders = clone', '} $fccHeaders = new Horde_Mime_Headers(); $sendHeaders = clone'],
			'the header container never handed to the send' => ['transmission', '$sendHeaders = clone $fccHeaders;', '$sendHeaders = new Horde_Mime_Headers();'],
			'1: the Message-ID set only under a dead condition' => ['controller', '$message->setInReplyToMessageId($inReplyToMessageId);',
				'if (false) { $message->setInReplyToMessageId($inReplyToMessageId); }'],
			'2: the whole thread block under a dead condition' => ['transmission', "if ((\$inReplyTo = \$localMessage->getInReplyToMessageId()) !== null) { \$fccHeaders->addHeader('References', \$inReplyTo); \$fccHeaders->addHeader('In-Reply-To', \$inReplyTo); }", "if (false) { if ((\$inReplyTo = \$localMessage->getInReplyToMessageId()) !== null) { \$fccHeaders->addHeader('References', \$inReplyTo); \$fccHeaders->addHeader('In-Reply-To', \$inReplyTo); } }"],
			'the header container built inside a block' => ['transmission', '$fccHeaders = new Horde_Mime_Headers();', 'try { $fccHeaders = new Horde_Mime_Headers(); } finally { }'],
			'the header container handed to the send under a condition' => ['transmission', '$sendHeaders = clone $fccHeaders;', 'if ($x) { $sendHeaders = clone $fccHeaders; }'],
			'a legacy draft that threads' => ['transmission', 'return []; }', '$message->getInReplyTo(); return []; }'],
			'create choosing recipients from the reply' => ['controller', '$this->service->saveMessage', '$to = [$inReplyToMessageId]; $this->service->saveMessage'],
			'create without the attachments' => ['controller', '$bcc, $attachments);', '$bcc, []);'],
			'create without the column' => ['controller', '$message->setInReplyToMessageId($inReplyToMessageId);', ''],
			'a column that is not nullable' => ['local', '?string', 'string'],
			'Reply-To at another position' => ['fetcher', 'AddressList::fromHorde($envelope->bcc), AddressList::fromHorde($envelope->reply_to)', 'AddressList::fromHorde($envelope->reply_to), AddressList::fromHorde($envelope->bcc)'],
			'Reply-To no longer from the envelope' => ['fetcher', '$envelope->reply_to', '$envelope->from'],
			'getReplyTo() answering something else' => ['imap', 'return $this -> replyTo ;', 'return $this -> from ;'],
			'a cached Reply-To' => ['message', 'public function jsonSerialize', 'public function getReplyTo(): array { return []; } public function jsonSerialize'],
			'no messageId in the envelope' => ['message', "'messageId' => \$this->getMessageId(),", "'id' => \$this->getId(),"],
		];
	}

	/**
	 * One change of a release stops the reader.
	 *
	 * @param string $key the source changed
	 * @param string $from text replaced
	 * @param string $to its replacement
	 * @return void
	 */
	#[DataProvider('mutations')]
	public function testAChangedReleaseIsRefused(string $key, string $from, string $to): void {
		$sources = self::sources();
		self::assertSame(1, substr_count($sources[$key], $from), 'the mutation applies once');
		$sources[$key] = str_replace($from, $to, $sources[$key]);
		$this->expectException(UnexpectedValueException::class);
		MailReplyPathReader::read($sources, implode("\n", MailReplyPathReader::UI));
	}

	/**
	 * An interface that no longer sends the answered message's id or the explicit recipients, or a missing source,
	 * stops the reader too.
	 *
	 * @return void
	 */
	public function testAMissingInterfaceFragmentOrSourceIsRefused(): void {
		foreach (MailReplyPathReader::UI as $index => $fragment) {
			$interface = MailReplyPathReader::UI;
			unset($interface[$index]);
			try {
				MailReplyPathReader::read(self::sources(), implode("\n", $interface));
				self::fail('accepted an interface without ' . $fragment);
			} catch (UnexpectedValueException) {
				self::addToAssertionCount(1);
			}
		}
		$sources = self::sources();
		unset($sources['handler']);
		$this->expectException(UnexpectedValueException::class);
		MailReplyPathReader::read($sources, implode("\n", MailReplyPathReader::UI));
	}
}
