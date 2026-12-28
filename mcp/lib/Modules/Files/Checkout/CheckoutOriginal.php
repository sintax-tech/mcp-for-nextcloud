<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Checkout;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Writing\ExpectedFile;
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCP\Files\File;

/**
 * Binds an upload link to the file it was issued for beyond the ETag of its row, which Nextcloud keeps when a file is
 * written twice in the same second. The link ends in a keyed seal of the SHA-256 of the file, so no column is needed
 * and the URL tells nothing about the content.
 *
 * A file over the read ceiling is sealed, and later compared, by size and modification time instead: hashing it while
 * the server holds its lock would keep every other client from writing for the whole read. What stays undetected there
 * is only a second write in the same second that leaves the same size.
 */
final class CheckoutOriginal {
	/** Characters of a seal: 32 bytes as unpadded base64url. */
	private const LENGTH = 43;
	/** Characters of a link without it: the prefix of its kind and 32 random bytes. A link issued by an older version has no more. */
	private const BARE = 54;

	/**
	 * @param TokenHasher $hasher keyed hash of the instance
	 * @param FileReadLimit $limit ceiling up to which the bytes are compared
	 */
	public function __construct(private TokenHasher $hasher, private FileReadLimit $limit) {
	}

	/**
	 * @param string $token the random part of the link, prefix included
	 * @param File $file the file the link is issued for
	 * @return string the seal to append to it
	 */
	public function seal(string $token, File $file): string {
		return $this->sealed($token, self::describe($this->expected($file)));
	}

	/**
	 * @param string $token the presented link
	 * @param File $file the file the upload would replace
	 * @return ExpectedFile that file as found now, which the write compares again under the lock
	 * @throws ToolFailure a conflict when it is not the file the link was issued for
	 */
	public function match(string $token, File $file): ExpectedFile {
		$expected = $this->expected($file);
		if (strlen($token) === self::BARE + self::LENGTH
			&& !hash_equals($this->sealed(substr($token, 0, self::BARE), self::describe($expected)), substr($token, self::BARE))) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		return $expected;
	}

	/**
	 * @param File $file the file
	 * @return ExpectedFile its bytes up to the ceiling, its size and modification time above it
	 * @throws ToolFailure when downloading this file is not allowed
	 */
	private function expected(File $file): ExpectedFile {
		// Asked for a file whose bytes are not read too: the same link gets the same answer on both sides of the ceiling.
		DownloadPermission::assertAllowed($file);
		$limit = $this->limit->maxBytes();
		if ($file->getSize() > $limit) {
			return ExpectedFile::unread($file);
		}
		$read = FileDigest::measure($file, $limit);
		return $read['size'] > $limit ? ExpectedFile::unread($file) : ExpectedFile::measured($file, $read);
	}

	/**
	 * @param ExpectedFile $expected the file
	 * @return string what the seal covers
	 */
	private static function describe(ExpectedFile $expected): string {
		return $expected->sha256 ?? $expected->limit . ':' . $expected->mtime;
	}

	/**
	 * @param string $token the link without its seal
	 * @param string $description {@see self::describe()}
	 * @return string the keyed seal
	 */
	private function sealed(string $token, string $description): string {
		return rtrim(strtr(base64_encode((string)hex2bin($this->hasher->hash($token . '|' . $description))), '+/', '-_'), '=');
	}
}
