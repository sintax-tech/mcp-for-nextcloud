<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Hashing;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Presentation\HashingMessages;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * Runs files_hash inside the actor view: admits the file on every alias, computes its digests, then resolves and
 * admits it again with the gate's caches dropped, and refuses the answer when its id, etag, modification time or size
 * changed during the read.
 */
final class HashFileHandler {
	/**
	 * @param FilesCallContext $context scope admission, actor root and native error mapping
	 * @param HashableFile $files the file behind the Files gate on its path and every alias
	 */
	public function __construct(
		private FilesCallContext $context,
		private HashableFile $files,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments: path and, defaulted, algorithms
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the digests as markdown and structured content
	 */
	public function handle(array $arguments, string $userId): array {
		$algorithms = array_values(array_unique(array_map('strval', (array)($arguments['algorithms'] ?? FileDigests::ALGORITHMS))));
		return $this->context->run($userId, fn (Folder $root): array => $this->hash($root, (string)$arguments['path'], $algorithms));
	}

	/**
	 * @param Folder $root the actor's root
	 * @param string $path user-relative path
	 * @param list<string> $algorithms algorithms asked
	 * @return array{content:list<array{type:string,text:string}>,structuredContent:array<string,mixed>} the answer
	 * @throws ToolFailure when the file is refused, over the limit, unreadable or changed during the read
	 */
	private function hash(Folder $root, string $path, array $algorithms): array {
		$path = PathGuard::normalize($path);
		$file = $this->files->get($root, $path);
		DownloadPermission::assertAllowed($file);
		$before = self::state($file);
		$hashes = FileDigests::of($file, $algorithms);
		$fresh = $this->files->fresh($root, $path);
		DownloadPermission::assertAllowed($fresh);
		if (self::state($fresh) !== $before) {
			throw new ToolFailure(HashingMessages::changedDuringRead());
		}
		$data = ['path' => $path, 'size' => $before['size'], 'etag' => $before['etag'], 'mtime' => $before['mtime'],
			'mime' => (string)$file->getMimetype(), 'hashes' => $hashes];
		$lines = ['File: ' . $path];
		foreach ($hashes as $algorithm => $hash) {
			$lines[] = '- ' . $algorithm . ': ' . $hash['value'];
		}
		return ToolResult::structured(implode("\n", $lines), $data);
	}

	/**
	 * @param File $file one resolution of the file
	 * @return array{id:int,etag:string,mtime:int,size:int} what must not change while the content is read
	 */
	private static function state(File $file): array {
		return ['id' => (int)$file->getId(), 'etag' => (string)$file->getEtag(), 'mtime' => (int)$file->getMTime(), 'size' => (int)$file->getSize()];
	}
}
