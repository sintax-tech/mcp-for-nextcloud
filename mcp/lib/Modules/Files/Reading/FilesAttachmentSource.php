<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Tools\ReadFile;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, AttachmentFiles, CommonMessages, NodeAccess};
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

/** Reads regular Files nodes only after the same grant, Guests, scope, aliases and exclusion gates as files_read. */
final class FilesAttachmentSource implements AttachmentFiles {
	/** @param ToolAccess $access Files grant and Guests gate. @param ActorRoot $roots Actor mount context. @param FilesAccessGuard $guard Scope and alias exclusions. */
	public function __construct(private ToolAccess $access, private ActorRoot $roots, private FilesAccessGuard $guard) {}
	/** {@inheritDoc} */
	public function inspect(string $userId, array $paths): array {
		$root = $this->root($userId);
		$rows = [];
		foreach ($paths as $path) { $rows[] = $this->metadata($this->file($root, $path), $path); }
		return $rows;
	}
	/** {@inheritDoc} */
	public function contents(string $userId, array $snapshots, int $limit): array {
		$root = $this->root($userId);
		$bytes = [];
		$used = 0;
		foreach ($snapshots as $snapshot) {
			$file = $this->file($root, $snapshot['path']);
			if ($snapshot !== $this->metadata($file, $snapshot['path']) || $snapshot['size'] > $limit - $used) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			$stream = $file->fopen('r');
			if (!is_resource($stream)) { throw new ToolFailure(CommonMessages::notFound()); }
			try { $content = stream_get_contents($stream, $snapshot['size'] + 1); } finally { fclose($stream); }
			$this->guard->clearCache();
			if (!is_string($content) || strlen($content) !== $snapshot['size'] || $snapshot !== $this->metadata($this->file($root, $snapshot['path']), $snapshot['path'])) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			$bytes[] = $content;
			$used += strlen($content);
		}
		// Revalidate the complete set once more before any application copy is written.
		if ($this->inspect($userId, array_column($snapshots, 'path')) !== $snapshots) { throw new ToolFailure(CommonMessages::notFound()); }
		return $bytes;
	}
	/** @param string $userId Actor. @return Folder Authorized actor root. */
	private function root(string $userId): Folder {
		if (!$this->access->allowed(ReadFile::definition()->toArray(), $userId)) { throw new ToolFailure(CommonMessages::notFound()); }
		$this->guard->clearCache();
		$this->guard->assertScopeReadable();
		return $this->roots->get($userId);
	}
	/** @param Folder $root Actor root. @param string $path Actor-relative path. @return File Authorized regular file, with uniform refusal for all unavailable nodes. */
	private function file(Folder $root, string $path): File {
		try {
			$node = NodeAccess::get($root, $path, $this->guard);
			if (!$node instanceof File) { throw new NotFoundException(); }
			DownloadPermission::assertAllowed($node);
			return $node;
		} catch (NotFoundException|NotPermittedException|ToolFailure) {
			throw new ToolFailure(CommonMessages::notFound());
		}
	}
	/** @param File $file Authorized file. @param string $path Requested alias. @return array<string,mixed> Metadata used by the confirmation state. */
	private function metadata(File $file, string $path): array {
		$size = $file->getSize();
		$id = $file->getId();
		$etag = $file->getEtag();
		if (!is_int($id) || $id <= 0 || !is_string($etag) || $etag === '' || !is_int($size) || $size < 0) { throw new ToolFailure(CommonMessages::notFound()); }
		return ['path' => $path, 'name' => $file->getName(), 'fileId' => $id, 'etag' => $etag, 'size' => $size, 'mime' => $file->getMimetype()];
	}
}
