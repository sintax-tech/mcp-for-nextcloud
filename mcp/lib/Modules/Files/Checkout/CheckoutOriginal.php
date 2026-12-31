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
 * and the URL tells nothing about the content but its size.
 *
 * A file over the read ceiling is sealed, and later compared, by size and modification time instead: hashing it while
 * the server holds its lock would keep every other client from writing for the whole read. What stays undetected there
 * is only a second write in the same second that leaves the same size.
 *
 * Which of the two applies is decided once, when the link is issued, and written in the link under its seal, with the
 * size of the file: a file of another size is refused without being read, and changing the ceiling afterwards neither
 * refuses an untouched file nor compares less than the link promised.
 */
final class CheckoutOriginal {
	/** Characters of a seal: 32 bytes as unpadded base64url. */
	private const LENGTH = 43;
	/** Characters of a link without it: the prefix of its kind and 32 random bytes. A link issued by an older version has no more. */
	private const BARE = 54;
	/** Mark before the size and the seal: the bytes are compared. */
	private const BYTES = 'b';
	/** Mark before the size and the seal: size and modification time are compared. */
	private const METADATA = 'm';

	/**
	 * @param TokenHasher $hasher keyed hash of the instance
	 * @param FileReadLimit $limit ceiling up to which a link issued now compares the bytes
	 */
	public function __construct(private TokenHasher $hasher, private FileReadLimit $limit) {
	}

	/**
	 * @param string $token the random part of the link, prefix included
	 * @param File $file the file the link is issued for
	 * @return string the mark, the size and the seal to append to it
	 */
	public function seal(string $token, File $file): string {
		$expected = $this->expected($file);
		$terms = ($expected->comparesBytes() ? self::BYTES : self::METADATA) . $expected->limit;
		return $terms . $this->sealed($token . $terms, $expected);
	}

	/**
	 * @param string $token the presented link
	 * @param File $file the file the upload would replace
	 * @return ExpectedFile that file as found now, which the write compares again under the lock
	 * @throws ToolFailure a conflict when it is not the file the link was issued for
	 */
	public function match(string $token, File $file): ExpectedFile {
		if (strlen($token) <= self::BARE + 1 + self::LENGTH) {
			return $this->expected($file);
		}
		DownloadPermission::assertAllowed($file);
		$size = (int)substr($token, self::BARE + 1, -self::LENGTH);
		if ((int)$file->getSize() !== $size) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		// Never past the size of the checkout, whatever the ceiling is now: it had its say when the link was issued.
		$expected = $token[self::BARE] === self::BYTES
			? ExpectedFile::measured($file, FileDigest::measure($file, $size)) : ExpectedFile::unread($file);
		if (!hash_equals($this->sealed(substr($token, 0, -self::LENGTH), $expected), substr($token, -self::LENGTH))) {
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
	 * @param string $token the link without its seal, mark and size included
	 * @param ExpectedFile $expected the file
	 * @return string the keyed seal of its SHA-256, or of its size and modification time
	 */
	private function sealed(string $token, ExpectedFile $expected): string {
		$description = $expected->sha256 ?? $expected->limit . ':' . $expected->mtime;
		return rtrim(strtr(base64_encode((string)hex2bin($this->hasher->hash($token . '|' . $description))), '+/', '-_'), '=');
	}
}
