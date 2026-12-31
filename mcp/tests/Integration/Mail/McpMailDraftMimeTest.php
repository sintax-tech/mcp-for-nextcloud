<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailDraftMime;
use OCA\Mcp\Modules\Mail\Presentation\MailDraftMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCP\App\IAppManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Exercises the draft decoder with wire-format messages and the same Horde parser the Mail app uses. */
#[Group('mail')]
final class McpMailDraftMimeTest extends TestCase {
	private const ID = '<draft@example.com>';
	private const PLAIN = "Content-Type: text/plain; charset=UTF-8\r\n\r\nDraft body.";

	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('The real MIME parser is supplied by the disposable Mail cell');
		}
		Server::get(IAppManager::class)->loadApp('mail');
		self::assertTrue(class_exists(\Horde_Mime_Part::class), 'The installed Mail app must supply Horde');
	}

	/** @return iterable<string,array{string, bool?}> A single unsupported feature in each otherwise ordinary message. */
	public static function refusedDrafts(): iterable {
		foreach (['In-Reply-To' => '<parent@example.com>', 'References' => '<parent@example.com>',
			'Reply-To' => 'reply@example.com', 'Disposition-Notification-To' => 'receipt@example.com'] as $name => $value) {
			yield $name => [self::message("$name: $value\r\n" . self::PLAIN), $name === 'In-Reply-To' || $name === 'References'];
		}
		$attachment = self::attachment();
		yield 'inline disposition' => [self::mixed(str_replace('attachment;', 'inline;', $attachment))];
		yield 'content id' => [self::mixed("Content-ID: <inline@example.com>\r\n" . $attachment)];
		yield 'nested multipart attachment' => [self::mixed("Content-Disposition: attachment; filename=bundle.mime\r\n"
			. self::multipart('inner', [$attachment]))];
		yield 'attached email' => [self::mixed("Content-Type: message/rfc822\r\nContent-Disposition: attachment; filename=message.eml\r\n\r\n"
			. self::message(self::PLAIN))];
		yield 'unsupported charset' => [self::message(str_replace('UTF-8', 'ISO-8859-1', self::PLAIN))];
		yield 'twenty-one attachments' => [self::mixed(...array_fill(0, 21, $attachment))];
	}

	/** @param string $raw Full message as Mail fetched it. @param bool $threaded Whether the draft has a thread header. @return void Refuses a draft without exposing its content. */
	#[DataProvider('refusedDrafts')]
	public function testUnsupportedDraftIsRefused(string $raw, bool $threaded = false): void {
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage($threaded ? MailDraftMessages::threadUnsupported() : MailSendDraftMessages::unavailable());
		(new MailDraftMime())->decode($raw, self::ID);
	}

	/** @return void The same wire format accepts ordinary attachments up to the draft limit. */
	public function testAcceptsTwentyOrdinaryAttachments(): void {
		$decoded = (new MailDraftMime())->decode(self::mixed(...array_fill(0, 20, self::attachment())), self::ID);
		self::assertSame('Draft body.', $decoded['body']);
		self::assertFalse($decoded['html']);
		self::assertSame(array_fill(0, 20, ['name' => 'report.pdf', 'mime' => 'application/pdf', 'bytes' => 'pdf bytes']), $decoded['attachments']);
	}

	/** @param string $entity MIME headers and content. @return string RFC 5322 draft source. */
	private static function message(string $entity): string {
		return 'Message-ID: ' . self::ID . "\r\nFrom: alice@example.com\r\nTo: bob@example.com\r\nMIME-Version: 1.0\r\n" . $entity;
	}

	/** @return string A conventional encoded attachment. */
	private static function attachment(): string {
		return "Content-Type: application/pdf\r\nContent-Disposition: attachment; filename=report.pdf\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n" . base64_encode('pdf bytes');
	}

	/** @param string ...$attachments Additional MIME entities. @return string Complete mixed message. */
	private static function mixed(string ...$attachments): string {
		return self::message(self::multipart('draft-boundary', [self::PLAIN, ...$attachments]));
	}

	/** @param string $boundary Multipart separator. @param list<string> $entities Parts. @return string Mixed entity. */
	private static function multipart(string $boundary, array $entities): string {
		return "Content-Type: multipart/mixed; boundary=$boundary\r\n\r\n--$boundary\r\n"
			. implode("\r\n--$boundary\r\n", $entities) . "\r\n--$boundary--\r\n";
	}
}
