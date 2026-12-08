<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Integration\MailReplySupport;
use PHPUnit\Framework\TestCase;

/**
 * MailReplySupport::shapeOf() accepts the reply path only when it can be called as the reply will call it: the column
 * on the outgoing message, and saveMessage(account, message, to, cc, bcc, attachments), sendMessage(message, account)
 * and findByMessageId(account, messageId) as public instance methods that need no other argument. A class that merely
 * exists, or a method that is private, static, without those parameters, in another order or with one more required
 * argument, is off.
 */
final class MailReplyShapeTest extends TestCase {
	/**
	 * @return array{string, string, string} the outgoing message, Outbox and mapper classes of the accepted shape
	 */
	private static function accepted(): array {
		$local = (new class {
			/** @var string|null the Message-ID answered */
			protected $inReplyToMessageId;
		})::class;
		$outbox = (new class {
			/** @return object saved */
			public function saveMessage(object $account, object $message, array $to, array $cc, array $bcc, array $attachments = []): object {
				return $message;
			}

			/** @return object sent */
			public function sendMessage(object $message, object $account): object {
				return $message;
			}
		})::class;
		$messages = (new class {
			/** @return list<object> the copies */
			public function findByMessageId(object $account, string $messageId): array {
				return [];
			}
		})::class;
		return [$local, $outbox, $messages];
	}

	/**
	 * The accepted shape passes, and the probe reads it by reflection only.
	 *
	 * @return void
	 */
	public function testTheCallableShapeIsAccepted(): void {
		self::assertTrue(MailReplySupport::shapeOf(...self::accepted()));
	}

	/**
	 * A missing class or column, or an Outbox that exists without the calls, is off.
	 *
	 * @return void
	 */
	public function testAMissingClassColumnOrCallIsOff(): void {
		[$local, $outbox, $messages] = self::accepted();
		$empty = (new class {
		})::class;
		self::assertFalse(MailReplySupport::shapeOf('OCA\\Mail\\Db\\Missing', $outbox, $messages), 'no outgoing message');
		self::assertFalse(MailReplySupport::shapeOf($empty, $outbox, $messages), 'no inReplyToMessageId column');
		self::assertFalse(MailReplySupport::shapeOf($local, 'OCA\\Mail\\Service\\Missing', $messages), 'no Outbox class');
		self::assertFalse(MailReplySupport::shapeOf($local, $empty, $messages), 'an Outbox without saveMessage() and sendMessage()');
		self::assertFalse(MailReplySupport::shapeOf($local, $outbox, $empty), 'a mapper without findByMessageId()');
		$saveOnly = (new class {
			/** @return object saved */
			public function saveMessage(object $account, object $message, array $to, array $cc, array $bcc, array $attachments = []): object {
				return $message;
			}
		})::class;
		self::assertFalse(MailReplySupport::shapeOf($local, $saveOnly, $messages), 'no sendMessage()');
	}

	/**
	 * A call the reply could not make as written is off: private, static, without its parameters, in another order or
	 * needing one more argument.
	 *
	 * @return void
	 */
	public function testACallThatCannotBeMadeAsWrittenIsOff(): void {
		[$local, $outbox] = self::accepted();
		$mappers = [
			'private' => new class {
				/** @return list<object> the copies */
				private function findByMessageId(object $account, string $messageId): array {
					return [];
				}
			},
			'static' => new class {
				/** @return list<object> the copies */
				public static function findByMessageId(object $account, string $messageId): array {
					return [];
				}
			},
			'without parameters' => new class {
				/** @return list<object> the copies */
				public function findByMessageId(): array {
					return [];
				}
			},
			'in another order' => new class {
				/** @return list<object> the copies */
				public function findByMessageId(string $messageId, object $account): array {
					return [];
				}
			},
			'one more required argument' => new class {
				/** @return list<object> the copies */
				public function findByMessageId(object $account, string $messageId, int $limit): array {
					return [];
				}
			},
		];
		foreach ($mappers as $case => $mapper) {
			self::assertFalse(MailReplySupport::shapeOf($local, $outbox, $mapper::class), "findByMessageId() $case");
		}
		$swapped = (new class {
			/** @return object saved */
			public function saveMessage(object $account, object $message, array $to, array $cc, array $bcc, array $attachments = []): object {
				return $message;
			}

			/** @return object sent */
			public function sendMessage(object $account, object $message): object {
				return $message;
			}
		})::class;
		self::assertFalse(MailReplySupport::shapeOf($local, $swapped, $mappers['private']::class), 'both wrong');
		self::assertFalse(MailReplySupport::shapeOf($local, $swapped, self::accepted()[2]), 'sendMessage(account, message)');
		$noAttachments = (new class {
			/** @return object saved */
			public function saveMessage(object $account, object $message, array $to, array $cc, array $bcc): object {
				return $message;
			}

			/** @return object sent */
			public function sendMessage(object $message, object $account): object {
				return $message;
			}
		})::class;
		self::assertFalse(MailReplySupport::shapeOf($local, $noAttachments, self::accepted()[2]), 'saveMessage() without attachments');
	}
}
