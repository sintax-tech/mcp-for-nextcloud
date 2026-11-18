<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use UnexpectedValueException;

/**
 * The exact canonical forms ({@see PhpCanon}) of the Mail methods a reply depends on, as the SHA256-pinned releases of
 * mail-reply-path.json write them. A method is accepted only when it is one of these forms token for token: a removed
 * `continue`, an extra condition or an extra query clause is a different method and stops the generator.
 *
 * FlagRepliedMessageHandler::process() has two accepted forms, which differ only in where the IMAP client comes from
 * (opened and closed by the handler up to 5.0.x, handed in by the send chain later) and in what the warning logs.
 */
final class MailReplyForms {
	/** Db\MessageMapper::findByMessageId(): every cached message of the account with that Message-ID, in any folder. */
	public const FINDER = 'public function findByMessageId ( Account $account , string $messageId ) : array { $qb = $this -> db -> getQueryBuilder ( ) ; '
		. '$qb -> select ( \'messages.*\' ) -> from ( $this -> getTableName ( ) , \'messages\' ) -> join ( \'messages\' , \'mail_mailboxes\' , \'mailboxes\' , '
		. '$qb -> expr ( ) -> eq ( \'messages.mailbox_id\' , \'mailboxes.id\' , IQueryBuilder :: PARAM_INT ) ) -> where ( $qb -> expr ( ) -> eq ( '
		. '\'mailboxes.account_id\' , $qb -> createNamedParameter ( $account -> getId ( ) , IQueryBuilder :: PARAM_INT ) , IQueryBuilder :: PARAM_INT ) , '
		. '$qb -> expr ( ) -> eq ( \'messages.message_id\' , $qb -> createNamedParameter ( $messageId , IQueryBuilder :: PARAM_STR ) , '
		. 'IQueryBuilder :: PARAM_STR ) ) ; return $this -> findEntities ( $qb ) ; }';
	/** Service\OutboxService::saveMessage(): the message is stored with the recipients and attachments given, nothing else. */
	public const OUTBOX_SAVE = 'public function saveMessage ( Account $account , LocalMessage $message , array $to , array $cc , array $bcc , array $attachments = [ ] ) : LocalMessage { '
		. '$toRecipients = self :: convertToRecipient ( $to , Recipient :: TYPE_TO ) ; $ccRecipients = self :: convertToRecipient ( $cc , Recipient :: TYPE_CC ) ; '
		. '$bccRecipients = self :: convertToRecipient ( $bcc , Recipient :: TYPE_BCC ) ; '
		. '$message = $this -> mapper -> saveWithRecipients ( $message , $toRecipients , $ccRecipients , $bccRecipients ) ; '
		. 'if ( $attachments === [ ] ) { $message -> setAttachments ( [ ] ) ; return $message ; } $client = $this -> clientFactory -> getClient ( $account ) ; '
		. 'try { $attachmentIds = $this -> attachmentService -> handleAttachments ( $account , $attachments , $client ) ; } finally { $client -> logout ( ) ; } '
		. '$message -> setAttachments ( $this -> attachmentService -> saveLocalMessageAttachments ( $account -> getUserId ( ) , $message -> getId ( ) , $attachmentIds ) ) ; '
		. 'return $message ; }';
	/** Service\OutboxService::sendMessage(): the stored message goes through the send chain, nothing else. */
	public const OUTBOX_SEND = 'public function sendMessage ( LocalMessage $message , Account $account ) : LocalMessage { '
		. 'return $this -> sendChain -> process ( $account , $message ) ; }';
	/** Model\IMAPMessage::getReplyTo(): the Reply-To addresses the message was built with. */
	public const REPLY_TO = 'public function getReplyTo ( ) : AddressList { return $this -> replyTo ; }';
	/** The read-only test of the handler, as written: strpos() is 0 for an ACL that starts with `w`, which is skipped too. */
	public const READ_ONLY = "\$mailbox->getMyAcls() !== null && !strpos(\$mailbox->getMyAcls(), 'w')";

	/** The handler, around the copies. */
	private const HANDLER = 'public function process ( Account $account , LocalMessage $localMessage@SIG@ ) : LocalMessage { '
		. 'if ( $localMessage -> getStatus ( ) !== LocalMessage :: STATUS_PROCESSED ) { return $localMessage ; } '
		. 'if ( $localMessage -> getInReplyToMessageId ( ) === null ) { return $this -> processNext ( $account , $localMessage@NEXT@ ) ; } '
		. '$messages = $this -> dbMessageMapper -> findByMessageId ( $account , $localMessage -> getInReplyToMessageId ( ) ) ; '
		. 'if ( $messages === [ ] ) { return $this -> processNext ( $account , $localMessage@NEXT@ ) ; } '
		. '@COPIES@ return $this -> processNext ( $account , $localMessage@NEXT@ ) ; }';
	/** One try per copy: skip read-only, Sent and Drafts, flag the others on IMAP and in the cache, log a failure and go on. */
	private const COPIES = 'foreach ( $messages as $message ) { try { $mailbox = $this -> mailboxMapper -> findById ( $message -> getMailboxId ( ) ) ; '
		. 'if ( $mailbox -> getMyAcls ( ) !== null && ! strpos ( $mailbox -> getMyAcls ( ) , \'w\' ) ) { continue ; } '
		. 'if ( $mailbox -> isSpecialUse ( \'sent\' ) || $mailbox -> isSpecialUse ( \'drafts\' ) ) { continue ; } '
		. '$this -> messageMapper -> addFlag ( $client , $mailbox , [ $message -> getUid ( ) ] , Horde_Imap_Client :: FLAG_ANSWERED ) ; '
		. '$message -> setFlagAnswered ( true ) ; $this -> dbMessageMapper -> update ( $message ) ; } '
		. 'catch ( DoesNotExistException | Horde_Imap_Client_Exception $e ) { '
		. '$this -> logger -> warning ( \'Could not flag replied message: \' . @LOG@ , [ \'exception\' => $e , ] ) ; } }';
	/** The client the handler opens itself, around the copies. */
	private const OWN_CLIENT = 'try { $client = $this -> imapClientFactory -> getClient ( $account ) ; @LOOP@ } finally { $client -> logout ( ) ; }';
	/** What the warning appends to its text. */
	private const LOGS = ['exception' => '$e', 'message' => '$e -> getMessage ( )'];

	/** Static forms only. */
	private function __construct() {
	}

	/**
	 * One accepted form of FlagRepliedMessageHandler::process().
	 *
	 * @param string $client `own` (the handler opens the IMAP client) or `chain` (the send chain hands it in)
	 * @param string $log `exception` or `message`, what the warning logs
	 * @return string the canonical method
	 */
	public static function handler(string $client, string $log): string {
		$copies = str_replace('@LOG@', self::LOGS[$log], self::COPIES);
		return str_replace(['@SIG@', '@NEXT@', '@COPIES@'], $client === 'own'
			? ['', '', str_replace('@LOOP@', $copies, self::OWN_CLIENT)]
			: [' , Horde_Imap_Client_Socket $client ,', ' , $client', $copies], self::HANDLER);
	}

	/**
	 * @param string $method canonical FlagRepliedMessageHandler::process()
	 * @return string `own` or `chain`, where its IMAP client comes from
	 * @throws UnexpectedValueException when the method is none of the accepted forms
	 */
	public static function clientOf(string $method): string {
		foreach (['own', 'chain'] as $client) {
			foreach (array_keys(self::LOGS) as $log) {
				if ($method === self::handler($client, $log)) {
					return $client;
				}
			}
		}
		throw new UnexpectedValueException('FlagRepliedMessageHandler::process(): unknown form');
	}

	/**
	 * @param string $method a canonical method
	 * @param string $form the accepted form
	 * @param string $what the method, for the error
	 * @return void
	 * @throws UnexpectedValueException when they differ
	 */
	public static function require(string $method, string $form, string $what): void {
		if ($method !== $form) {
			throw new UnexpectedValueException($what . ': unknown form');
		}
	}
}
