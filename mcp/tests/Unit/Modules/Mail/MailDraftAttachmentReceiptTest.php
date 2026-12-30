<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Integration\{MailDraftAttachmentReceipt, MailServices};
use OCA\Mcp\Tests\Unit\Tools\Mail\RecordingDouble;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';

/** A draft receipt requires the exact native attachment set, bytes and unambiguous IMAP generation. */
final class MailDraftAttachmentReceiptTest extends TestCase {
	/** @return iterable<string,array{int,string,list<array<string,string>>,string,bool,5?:string,6?:int}> Successful and uncertain read-backs. */
	public static function outcomes(): iterable {
		yield 'exact copy' => [11, '1', [['id' => '2']], 'one', true];
		yield 'large multibyte HTML body' => [11, '1', [['id' => '2']], 'one', true, '<p>' . str_repeat('界', 49993) . '</p>', 1400000];
		yield 'concurrent append' => [12, '1', [['id' => '2']], 'one', false];
		yield 'generation changed' => [11, '2', [['id' => '2']], 'one', false];
		yield 'attachment omitted by Mail' => [11, '1', [], 'one', false];
		yield 'attachment bytes differ' => [11, '1', [['id' => '2']], 'bad', false];
	}
	/**
	 * @param int $next Post-save UIDNEXT.
	 * @param string $validity Post-save UIDVALIDITY.
	 * @param list<array<string,string>> $parts Native attachment list.
	 * @param string $bytes Decoded IMAP content.
	 * @param bool $verified Expected certainty.
	 * @param string $body Approved body, including the 50,000-character multibyte HTML regression.
	 * @param int $messageSize Native encoded message size.
	 * @return void No missing or changed attachment can be reported as verified.
	 */
	#[DataProvider('outcomes')]
	public function testReceiptDistinguishesVerifiedAndUncertainDrafts(int $next, string $validity, array $parts, string $bytes, bool $verified, string $body = '', int $messageSize = 100): void {
		$journal = new \ArrayObject();
		$structure = new class { public function getParts(): array { return []; } };
		$fetch = new RecordingDouble(label: 'fetch-result', journal: $journal, methods: ['getSize' => static fn (): int => $messageSize,
			'getStructure' => static fn (): object => $structure]);
		$result = new RecordingDouble(label: 'fetch-list', journal: $journal, methods: ['first' => static fn (): object => $fetch]);
		$client = new RecordingDouble(label: 'imap', journal: $journal, methods: ['status' => static fn (): array => ['uidnext' => $next, 'uidvalidity' => $validity],
			'fetch' => static fn (): object => $result, 'logout' => static fn () => null]);
		$factory = new RecordingDouble(label: 'factory', journal: $journal, methods: ['getClient' => static fn (): object => $client]);
		$imap = new RecordingDouble(label: 'message', journal: $journal, methods: ['getAttachments' => static fn (): array => $parts]);
		$manager = new RecordingDouble(label: 'manager', journal: $journal, methods: ['getImapMessage' => static fn (): object => $imap]);
		$content = new RecordingDouble(label: 'attachment', journal: $journal, methods: ['getContent' => static fn (): string => $bytes,
			'getName' => static fn (): string => 'proof.pdf', 'getType' => static fn (): string => 'application/pdf']);
		$mapper = new RecordingDouble(label: 'mapper', journal: $journal, methods: ['getAttachment' => static fn (): object => $content]);
		$services = $this->createMock(MailServices::class);
		$services->method('versionProfile')->willReturn(new \OCA\Mcp\Modules\Mail\Integration\MailVersionProfile($this->createStub(\OCP\App\IAppManager::class)));
		$services->method('clientFactory')->willReturn($factory); $services->method('mailManager')->willReturn($manager);
		$services->method('imapMessageMapper')->willReturn($mapper);
		$mailbox = new RecordingDouble(label: 'mailbox', journal: $journal, methods: ['getName' => static fn (): string => 'Drafts']);
		$files = [['name' => 'proof.pdf', 'mime' => 'application/pdf', 'size' => 3, 'sha256' => hash('sha256', 'one')]];
		self::assertSame($verified, (new MailDraftAttachmentReceipt($services))->verify('alice', new \stdClass(), $mailbox,
			['next' => 10, 'validity' => '1'], $files, $body));
	}
}
