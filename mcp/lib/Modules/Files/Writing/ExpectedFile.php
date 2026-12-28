<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Writing;

use Closure;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCP\Files\File;

/**
 * The original a write may replace: its id, its ETag, which bytes it may hold and how many of them are read to tell. One
 * too large to be read while the server holds its lock is told by its size and modification time instead.
 */
final class ExpectedFile {
	/**
	 * @param int $fileId its id
	 * @param string $etag its ETag
	 * @param int $limit largest size read to compare it, in bytes; a larger file is not the expected one
	 * @param Closure(string): bool $accepts whether a SHA-256 is the one of the expected bytes
	 * @param string|null $sha256 that SHA-256, when known
	 * @param int|null $mtime its modification time when its bytes are not compared; $limit is then its exact size
	 */
	private function __construct(public readonly int $fileId, public readonly string $etag, public readonly int $limit, private Closure $accepts, public readonly ?string $sha256 = null, public readonly ?int $mtime = null) {
	}

	/**
	 * @param File $file the original
	 * @param string $bytes its bytes, as just read
	 * @return self exactly those bytes
	 */
	public static function holding(File $file, string $bytes): self {
		return self::measured($file, ['sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]);
	}

	/**
	 * @param File $file the original
	 * @return self the bytes it holds now, read by stream
	 */
	public static function current(File $file): self {
		return self::measured($file, FileDigest::measure($file));
	}

	/**
	 * @param File $file the original
	 * @param array{sha256: string, size: int} $read what {@see FileDigest::measure()} answered for it
	 * @return self exactly those bytes
	 */
	public static function measured(File $file, array $read): self {
		$sha256 = $read['sha256'];
		return new self((int)$file->getId(), (string)$file->getEtag(), $read['size'], static fn (string $actual): bool => hash_equals($sha256, $actual), $sha256);
	}

	/**
	 * @param File $file the original
	 * @return self the file with its size and modification time of now, its bytes never read
	 */
	public static function unread(File $file): self {
		return new self((int)$file->getId(), (string)$file->getEtag(), (int)$file->getSize(), static fn (): bool => false, null, (int)$file->getMTime());
	}

	/**
	 * @param int $fileId id shown in the plan
	 * @param string $etag ETag shown in the plan
	 * @param int $limit largest original the tool replaces, in bytes
	 * @param Closure(string): bool $accepts whether the plan was made over bytes with that SHA-256
	 * @return self the bytes the plan was made over
	 */
	public static function planned(int $fileId, string $etag, int $limit, Closure $accepts): self {
		return new self($fileId, $etag, $limit, $accepts);
	}

	/**
	 * @param File $node the file as resolved now
	 * @return bool whether it has the expected id and ETag, and the size and modification time of one told by them; its bytes are not read
	 */
	public function identifies(File $node): bool {
		return (int)$node->getId() === $this->fileId && (string)$node->getEtag() === $this->etag
			&& ($this->mtime === null || ((int)$node->getSize() === $this->limit && (int)$node->getMTime() === $this->mtime));
	}

	/** @return bool whether its bytes are compared; otherwise {@see self::identifies()} is the whole comparison */
	public function comparesBytes(): bool {
		return $this->mtime === null;
	}

	/**
	 * @param File $copy a copy of it, another node
	 * @return bool whether the copy holds the expected bytes. Without them its size decides: the backup already compared
	 *         the bytes of that copy with the file, which had this size and modification time
	 * @throws \Throwable when the copy cannot be read
	 */
	public function isHeldBy(File $copy): bool {
		return $this->comparesBytes() ? $this->accepts(FileDigest::measure($copy, $this->limit)) : (int)$copy->getSize() === $this->limit;
	}

	/**
	 * @param array{sha256: string, size: int} $read what {@see FileDigest::measure()} answered within {@see self::$limit}
	 * @return bool whether those are the expected bytes
	 */
	public function accepts(array $read): bool {
		return $read['size'] <= $this->limit && ($this->accepts)($read['sha256']);
	}
}
