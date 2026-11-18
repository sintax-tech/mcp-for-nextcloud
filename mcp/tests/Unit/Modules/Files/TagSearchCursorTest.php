<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\TaggingMessages;
use OCA\Mcp\Modules\Files\Searching\TagSearchCursor;
use PHPUnit\Framework\TestCase;

/**
 * The files_search_by_tag cursor is sealed by the instance's authenticated encryption: its position cannot be read,
 * changed or moved to another actor, tag or folder, and every cursor that does not open gets the same refusal.
 */
final class TagSearchCursorTest extends TestCase {
	/**
	 * A cursor opens for the search it was issued for, with its position.
	 *
	 * @return void
	 */
	public function testACursorOpensForItsOwnSearch(): void {
		$cursors = new TagSearchCursor(new SealingCrypto());
		self::assertSame(['offset' => 0, 'after' => 0], $cursors->read(null, 'alice', '1', '/'));
		$cursor = $cursors->issue('alice', '1', '/Docs', 40, 16);
		self::assertSame(['offset' => 40, 'after' => 16], $cursors->read($cursor, 'alice', '1', '/Docs'));
		self::assertLessThanOrEqual(TagSearchCursor::MAX_LENGTH, strlen($cursor));
	}

	/**
	 * Every cursor fits the accepted length, whatever the folder path or the names: the search is sealed as a digest,
	 * so the longest position (both integers at PHP_INT_MAX) with a long ASCII path and a Unicode one stays under it.
	 *
	 * @return void
	 */
	public function testEveryCursorFitsTheAcceptedLength(): void {
		$cursors = new TagSearchCursor(new SealingCrypto());
		foreach (['/' . str_repeat('a', 4000), '/Relatórios — ünïcødé ✓/' . str_repeat('ç', 500), '/'] as $folder) {
			$cursor = $cursors->issue(str_repeat('u', 64), '9223372036854775807', $folder, PHP_INT_MAX, PHP_INT_MAX);
			self::assertSame(420, strlen($cursor), 'the documented ceiling: 126 bytes of JSON, 128 padded, in the native form');
			self::assertLessThanOrEqual(TagSearchCursor::MAX_LENGTH, strlen($cursor));
			self::assertSame(['offset' => PHP_INT_MAX, 'after' => PHP_INT_MAX], $cursors->read($cursor, str_repeat('u', 64), '9223372036854775807', $folder));
		}
	}

	/**
	 * Nothing of the position, the actor, the tag or the folder can be read from the cursor, also when it was issued
	 * for a page without results.
	 *
	 * @return void
	 */
	public function testTheCursorRevealsNothing(): void {
		$cursors = new TagSearchCursor(new SealingCrypto());
		foreach ([[40, 16], [7, 0]] as [$offset, $after]) {
			$cursor = $cursors->issue('alice', '1', '/Docs', $offset, $after);
			// Only the native shape: hex ciphertext, hex IV, hex HMAC-SHA512 and the version.
			self::assertMatchesRegularExpression('/^[0-9a-f]+\|[0-9a-f]{32}\|[0-9a-f]{128}\|3$/', $cursor);
			$ciphertext = (string)hex2bin(explode('|', $cursor)[0]);
			foreach (['"s":"', '"o":' . $offset . ',', '"a":' . $after . '}'] as $plain) {
				self::assertStringNotContainsString($plain, $ciphertext);
			}
		}
		self::assertNotSame($cursors->issue('alice', '1', '/', 0, 0), $cursors->issue('alice', '1', '/', 0, 0), 'a fresh IV each time');
	}

	/** @return iterable<string,array{string,string,string}> the same search seen by another actor, tag or folder */
	public static function otherSearches(): iterable {
		yield 'another actor' => ['bob', '1', '/Docs'];
		yield 'another tag' => ['alice', '2', '/Docs'];
		yield 'another folder' => ['alice', '1', '/'];
	}

	/**
	 * A cursor of one search does not open for another actor, tag or folder.
	 *
	 * @param string $userId actor reading the cursor
	 * @param string $tagId tag of the search reading it
	 * @param string $folder folder of the search reading it
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('otherSearches')]
	public function testACursorDoesNotMoveToAnotherSearch(string $userId, string $tagId, string $folder): void {
		$cursors = new TagSearchCursor(new SealingCrypto());
		$this->assertRefused($cursors, $cursors->issue('alice', '1', '/Docs', 40, 16), $userId, $tagId, $folder);
	}

	/**
	 * Changing any part of a cursor, sealing a forged position with another secret, or sending something that is no
	 * cursor at all gets the same refusal.
	 *
	 * @return void
	 */
	public function testATamperedOrForgedCursorIsRefused(): void {
		$cursors = new TagSearchCursor(new SealingCrypto());
		$cursor = $cursors->issue('alice', '1', '/Docs', 40, 16);
		$parts = explode('|', $cursor);
		foreach ([0, 1, 2] as $part) {
			$changed = $parts;
			$changed[$part][0] = $changed[$part][0] === 'a' ? 'b' : 'a';
			$this->assertRefused($cursors, implode('|', $changed), 'alice', '1', '/Docs');
		}
		$forged = (new SealingCrypto('another-secret'))->encrypt(json_encode(['v' => 1, 'u' => 'alice', 't' => '1', 'f' => '/Docs', 'o' => 0, 'a' => 0], JSON_THROW_ON_ERROR));
		$this->assertRefused($cursors, $forged, 'alice', '1', '/Docs');
		foreach (['', 'not-a-cursor', base64_encode('{"v":1,"o":0,"a":0}'), str_repeat('a', TagSearchCursor::MAX_LENGTH + 1)] as $other) {
			$this->assertRefused($cursors, $other, 'alice', '1', '/Docs');
		}
	}

	/**
	 * A cursor sealed with the instance secret but holding a malformed position is refused.
	 *
	 * @return void
	 */
	public function testASealedButMalformedPositionIsRefused(): void {
		$crypto = new SealingCrypto();
		$cursors = new TagSearchCursor($crypto);
		// The binding of alice's search for tag 1 in /Docs, as a well-formed cursor carries it.
		$search = hash('sha256', "mcp.files_search_by_tag.cursor.v1\0" . json_encode(['alice', '1', '/Docs'], JSON_THROW_ON_ERROR));
		$good = $crypto->encrypt(json_encode(['v' => 1, 's' => $search, 'o' => 3, 'a' => 7], JSON_THROW_ON_ERROR));
		self::assertSame(['offset' => 3, 'after' => 7], $cursors->read($good, 'alice', '1', '/Docs'), 'the control opens');
		foreach ([['o' => -1, 'a' => 0], ['o' => 0, 'a' => '16'], ['o' => 0], ['v' => 2, 'o' => 0, 'a' => 0], ['s' => 7, 'o' => 0, 'a' => 0]] as $position) {
			$sealed = $crypto->encrypt(json_encode($position + ['v' => 1, 's' => $search], JSON_THROW_ON_ERROR));
			$this->assertRefused($cursors, $sealed, 'alice', '1', '/Docs');
		}
	}

	/**
	 * @param TagSearchCursor $cursors the cursors
	 * @param string $cursor the cursor sent back
	 * @param string $userId actor
	 * @param string $tagId tag of the search
	 * @param string $folder folder of the search
	 * @return void it gets the generic cursor refusal
	 */
	private function assertRefused(TagSearchCursor $cursors, string $cursor, string $userId, string $tagId, string $folder): void {
		try {
			$cursors->read($cursor, $userId, $tagId, $folder);
			self::fail('Accepted a cursor of another search: ' . $cursor);
		} catch (ToolFailure $error) {
			self::assertSame(TaggingMessages::invalidCursor(), $error->getMessage());
		}
	}
}
