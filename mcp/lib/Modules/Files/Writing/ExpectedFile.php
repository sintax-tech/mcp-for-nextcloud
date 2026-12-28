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

/** The original a write may replace: its id, its ETag, which bytes it may hold and how many of them are read to tell. */
final class ExpectedFile {
	/**
	 * @param int $fileId its id
	 * @param string $etag its ETag
	 * @param int $limit largest size read to compare it, in bytes; a larger file is not the expected one
	 * @param Closure(string): bool $accepts whether a SHA-256 is the one of the expected bytes
	 */
	private function __construct(public readonly int $fileId, public readonly string $etag, public readonly int $limit, private Closure $accepts) {
	}

	/**
	 * @param File $file the original
	 * @param string $bytes its bytes, as just read
	 * @return self exactly those bytes
	 */
	public static function holding(File $file, string $bytes): self {
		return self::hashed($file, hash('sha256', $bytes), strlen($bytes));
	}

	/**
	 * @param File $file the original
	 * @return self the bytes it holds now, read by stream
	 */
	public static function current(File $file): self {
		$read = FileDigest::measure($file);
		return self::hashed($file, $read['sha256'], $read['size']);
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
	 * @return bool whether it has the expected id and ETag; its bytes are not read
	 */
	public function identifies(File $node): bool {
		return (int)$node->getId() === $this->fileId && (string)$node->getEtag() === $this->etag;
	}

	/**
	 * @param array{sha256: string, size: int} $read what {@see FileDigest::measure()} answered within {@see self::$limit}
	 * @return bool whether those are the expected bytes
	 */
	public function accepts(array $read): bool {
		return $read['size'] <= $this->limit && ($this->accepts)($read['sha256']);
	}

	/**
	 * @param File $file the original
	 * @param string $sha256 SHA-256 of its bytes
	 * @param int $size how many they are
	 * @return self exactly those bytes
	 */
	private static function hashed(File $file, string $sha256, int $size): self {
		return new self((int)$file->getId(), (string)$file->getEtag(), $size, static fn (string $actual): bool => hash_equals($sha256, $actual));
	}
}
