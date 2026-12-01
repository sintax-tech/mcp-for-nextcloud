<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Integration\{MailLocalAttachmentCopies, MailServices};
use OCA\Mcp\Tests\Unit\Tools\Mail\RecordingDouble;
use PHPUnit\Framework\TestCase;

/** Native copy verification compares owner-scoped metadata, size and exact content before a draft save. */
final class MailLocalAttachmentCopiesTest extends TestCase {
	/** @return void A corrupted appdata copy is refused and removal uses only its native attachment id. */
	public function testCopyUsesNativeStorageAndDetectsChangedBytes(): void {
		$journal = new \ArrayObject();
		$bytes = 'one'; $removed = [];
		$row = new RecordingDouble(label: 'row', journal: $journal, methods: ['getId' => static fn (): int => 17,
			'getFileName' => static fn (): string => 'proof.pdf', 'getMimeType' => static fn (): string => 'application/pdf']);
		$file = new RecordingDouble(label: 'stored', journal: $journal, methods: ['getSize' => static fn (): int => 3,
			'getContent' => static function () use (&$bytes): string { return $bytes; }]);
		$native = new RecordingDouble(label: 'attachments', journal: $journal, methods: [
			'addFileFromString' => static function (string $user, string $name, string $mime, string $content) use ($row): object {
				self::assertSame(['alice', 'proof.pdf', 'application/pdf', 'one'], [$user, $name, $mime, $content]); return $row;
			},
			'getAttachment' => static function (string $user, int $id) use ($row, $file): array {
				self::assertSame(['alice', 17], [$user, $id]); return [$row, $file];
			},
			'deleteAttachment' => static function (string $user, int $id) use (&$removed): void { $removed[] = [$user, $id]; },
		]);
		$services = $this->createMock(MailServices::class); $services->method('attachmentService')->with('alice')->willReturn($native);
		$copies = new MailLocalAttachmentCopies($services);
		$metadata = ['name' => 'proof.pdf', 'mime' => 'application/pdf'];
		self::assertSame(17, $copies->create('alice', $metadata, 'one'));
		self::assertTrue($copies->verify('alice', 17, $metadata, 'one'));
		$bytes = 'bad'; self::assertFalse($copies->verify('alice', 17, $metadata, 'one'));
		$copies->remove('alice', 17); self::assertSame([['alice', 17]], $removed);
	}
}
