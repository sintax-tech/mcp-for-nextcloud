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
use PHPUnit\Framework\Attributes\DataProvider;

/** Native copy verification compares owner-scoped metadata, size and exact content before a draft save. */
final class MailLocalAttachmentCopiesTest extends TestCase {
	/** @return iterable<string,array{bool}> Native API shapes pinned in Mail 5.7.0 and 5.9.0/5.12.5. */
	public static function nativeShapes(): iterable { yield 'four arguments' => [false]; yield 'six arguments' => [true]; }
	/** @param bool $extended Native disposition signature. @return void A corrupted appdata copy is refused and removal uses only its native attachment id. */
	#[DataProvider('nativeShapes')]
	public function testCopyUsesNativeStorageAndDetectsChangedBytes(bool $extended): void {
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
		$native = $extended ? new class($native) {
			public function __construct(private object $inner) {}
			public function addFileFromString(string $userId, string $name, string $mime, string $fileContents, ?string $contentId, ?string $disposition): object {
				TestCase::assertNull($contentId); TestCase::assertSame('attachment', $disposition);
				return $this->inner->addFileFromString($userId, $name, $mime, $fileContents);
			}
			public function __call(string $name, array $arguments): mixed { return $this->inner->$name(...$arguments); }
		} : new class($native) {
			public function __construct(private object $inner) {}
			public function addFileFromString(string $userId, string $name, string $mime, string $fileContents): object {
				return $this->inner->addFileFromString($userId, $name, $mime, $fileContents);
			}
			public function __call(string $name, array $arguments): mixed { return $this->inner->$name(...$arguments); }
		};
		$services = $this->createMock(MailServices::class); $services->method('attachmentService')->with('alice')->willReturn($native);
		$copies = new MailLocalAttachmentCopies($services);
		$metadata = ['name' => 'proof.pdf', 'mime' => 'application/pdf'];
		self::assertSame(17, $copies->create('alice', $metadata, 'one'));
		self::assertTrue($copies->verify('alice', 17, $metadata, 'one'));
		$bytes = 'bad'; self::assertFalse($copies->verify('alice', 17, $metadata, 'one'));
		$copies->remove('alice', 17); self::assertSame([['alice', 17]], $removed);
	}
	/** @return iterable<string,array{object}> Unknown native signatures are never called speculatively. */
	public static function unsupportedShapes(): iterable {
		yield 'five parameters' => [new class {
			public bool $called = false;
			public function addFileFromString(string $userId, string $name, string $mime, string $fileContents, ?string $contentId): object {
				$this->called = true; throw new \LogicException('Must not call');
			}
		}];
		yield 'reordered parameter names' => [new class {
			public bool $called = false;
			public function addFileFromString(string $name, string $userId, string $mime, string $fileContents): object {
				$this->called = true; throw new \LogicException('Must not call');
			}
		}];
	}
	/** @return void Fail closed before invoking a changed public native API. */
	#[DataProvider('unsupportedShapes')]
	public function testUnsupportedSignaturesAreNeverCalled(object $native): void {
		$services = $this->createStub(MailServices::class);
		$services->method('attachmentService')->willReturn($native);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unsupported native attachment copy signature');
		try { (new MailLocalAttachmentCopies($services))->create('alice', ['name' => 'proof.pdf', 'mime' => 'application/pdf'], 'one'); }
		finally { self::assertFalse($native->called); }
	}

}
