<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use UnexpectedValueException;

/**
 * The decisive statements of OutboxController::create() and MailTransmission::sendMessage(), whose other statements
 * change between the pinned releases. Every statement ({@see PhpCanon::fragments()}, nested ones included) that names a
 * protected value is taken in order, and that list must be one accepted list token for token. A statement that sets
 * the Message-ID again, empties the recipients or attachments, or adds, removes or reads a thread header is one more
 * entry and refuses the release; so does reassigning the header container after the thread headers or not handing it
 * to the send, or wrapping the thread headers in a condition of their own.
 */
final class MailReplyDecisions {
	/** create(): the outgoing message, its one Message-ID and the save with the recipients and attachments as received. */
	public const CREATE = [
		'$message = new LocalMessage ( )',
		'$message -> setInReplyToMessageId ( $inReplyToMessageId )',
		'$this -> service -> saveMessage ( $account , $message , $to , $cc , $bcc , $attachments )',
	];
	/** sendMessage(): the thread block on each header container form, and how that container reaches the send. */
	public const SEND = [
		'array' => ['container' => '$headers', 'consumed' => '$mail -> addHeaders ( $headers )', 'thread' => [
			"\$headers [ 'References' ] = \$inReplyTo",
			"\$headers [ 'In-Reply-To' ] = \$inReplyTo",
		]],
		'object' => ['container' => '$fccHeaders', 'consumed' => '$sendHeaders = clone $fccHeaders', 'thread' => [
			"\$fccHeaders -> addHeader ( 'References' , \$inReplyTo )",
			"\$fccHeaders -> addHeader ( 'In-Reply-To' , \$inReplyTo )",
		]],
	];
	/** The condition of the thread block. */
	private const THREAD_IF = 'if ( ( $inReplyTo = $localMessage -> getInReplyToMessageId ( ) ) !== null )';
	/** Tokens of create() whose every statement is decisive (compared without case). */
	private const CREATE_VALUES = ['$to', '$cc', '$bcc', '$attachments', '$inreplytomessageid', 'setinreplytomessageid', 'saveMessage'];
	/** Tokens of sendMessage() whose every statement is decisive (compared without case, quotes removed). */
	private const SEND_VALUES = ['$inreplyto', 'getinreplytomessageid', 'setinreplytomessageid', 'references', 'in-reply-to'];

	/** Static checks only. */
	private function __construct() {
	}

	/**
	 * @param string $method canonical OutboxController::create()
	 * @return void
	 * @throws UnexpectedValueException when its decisive statements are not {@see self::CREATE}
	 */
	public static function create(string $method): void {
		$decisive = self::decisive(PhpCanon::fragments($method), array_map('strtolower', self::CREATE_VALUES), '$message =');
		if ($decisive !== self::CREATE) {
			throw new UnexpectedValueException('OutboxController::create(): the Message-ID, recipients or attachments are not used as received');
		}
	}

	/**
	 * @param string $method canonical MailTransmission::sendMessage()
	 * @return string `array` or `object`, the header container form
	 * @throws UnexpectedValueException when the thread headers are not set once from the Message-ID on a container
	 *     that is built before them, never reassigned and handed to the send
	 */
	public static function send(string $method): string {
		$fragments = PhpCanon::fragments($method);
		$decisive = self::decisive($fragments, self::SEND_VALUES, null);
		foreach (self::SEND as $form => $shape) {
			// The block holds exactly the two headers, with no condition or statement of its own around them.
			$whole = self::THREAD_IF . ' { ' . implode(' ; ', $shape['thread']) . ' ; }';
			if ($decisive !== [self::THREAD_IF, ...$shape['thread']] || substr_count($method, $whole) !== 1) {
				continue;
			}
			$block = array_search(self::THREAD_IF, $fragments, true);
			$built = array_keys(array_filter($fragments, static fn (string $fragment): bool => str_starts_with($fragment, $shape['container'] . ' = ')));
			$consumed = array_keys($fragments, $shape['consumed'], true);
			if (count($built) === 1 && $built[0] < $block && count($consumed) === 1 && $consumed[0] > $block) {
				return $form;
			}
		}
		throw new UnexpectedValueException('MailTransmission::sendMessage(): the thread headers are not set once from the Message-ID and sent');
	}

	/**
	 * @param list<string> $fragments the statements of a method
	 * @param list<string> $values lower-case tokens that make a statement decisive
	 * @param string|null $assignment a statement start that is decisive too
	 * @return list<string> the decisive statements, in order
	 */
	private static function decisive(array $fragments, array $values, ?string $assignment): array {
		return array_values(array_filter($fragments, static function (string $fragment) use ($values, $assignment): bool {
			if ($assignment !== null && str_starts_with($fragment, $assignment)) {
				return true;
			}
			foreach (explode(' ', $fragment) as $token) {
				if (in_array(strtolower(trim($token, '\'"')), $values, true)) {
					return true;
				}
			}
			return false;
		}));
	}
}
