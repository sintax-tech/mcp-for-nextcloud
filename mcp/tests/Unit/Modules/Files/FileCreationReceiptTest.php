<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** files_create reports its completed effect safely when real NodeAccessInfo cannot build the receipt. */
final class FileCreationReceiptTest extends FilesToolsTestCase {
	/** @return iterable<string,array{string,bool,bool}> Native accessor, NotFound control and post-write exclusion. */
	public static function failures(): iterable {
		foreach (['getOwner', 'getStorage'] as $method) {
			foreach ([false, true] as $missing) {
				foreach ([false, true] as $hidden) {
					yield sprintf('%s missing=%s hidden=%s', $method, $missing ? 'yes' : 'no', $hidden ? 'yes' : 'no') => [$method, $missing, $hidden];
				}
			}
		}
	}

	/**
	 * The new file stays written once; the refusal contains no private metadata or hidden-file reference.
	 * @param string $method Native metadata accessor that fails.
	 * @param bool $missing Preserve NotFound as a safe refusal.
	 * @param bool $hidden Exclusion becomes effective only after writing the new bytes.
	 * @return void
	 */
	#[DataProvider('failures')]
	public function testInlineCreationKeepsTheFileAndReportsItsUnreadableReceipt(string $method, bool $missing, bool $hidden): void {
		$absolute = '/alice/files/Documentos/new.txt';
		$guard = $this->createMock(\OCA\Mcp\Access\ResourceScope\FilesAccessGuard::class);
		$guard->method('isVisible')->willReturnCallback(fn () => !$hidden || ($this->tree->nodes[$absolute]['content'] ?? '') !== 'after');
		$guard->method('assertVisible')->willReturnCallback(function () use ($guard): void {
			if (!$guard->isVisible($this->tree->rootFolder())) {
				throw new \OCA\Mcp\Mcp\Tools\Results\ToolFailure(CommonMessages::notFound());
			}
		});
		$this->visibilityGuard = $guard;
		$this->setUp();
		$this->tree->beforeMetadata = function (string $path, string $accessor) use ($absolute, $method, $missing): void {
			if ($path === $absolute && $accessor === $method && ($this->tree->nodes[$path]['content'] ?? '') === 'after') {
				throw $missing ? new NotFoundException('private receipt detail') : new RuntimeException('private receipt detail');
			}
		};
		$message = $this->failure('files_create', ['path' => '/Documentos/new.txt', 'content' => 'after']);
		self::assertSame($missing || $hidden ? CommonMessages::notFound()
			: 'The file was written, but its current state could not be confirmed. Check Files before trying again; nothing was retried or rolled back.', $message);
		self::assertSame('after', $this->tree->nodes[$absolute]['content']);
		self::assertSame(1, count(array_keys($this->tree->ops, 'write ' . $absolute, true)));
		self::assertStringNotContainsString('delete', implode(' ', $this->tree->ops));
	}
}
