<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\SearchMessages;
use OCA\Mcp\Modules\Files\Searching\FileSearch;
use OCA\Mcp\Modules\Files\Searching\FileSearchCursor;
use OCP\Files\Folder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The files_search cursor carries the backend and its position sealed by the instance's authenticated encryption, for
 * the actor, query, folder and match it was issued for. Every other cursor gets the same refusal.
 */
final class FileSearchCursorTest extends TestCase {
	/** @return void A cursor opens for its own search, whatever the page size, and the end has none. */
	public function testACursorOpensForItsOwnSearch(): void {
		$cursors = new FileSearchCursor(new SealingCrypto());
		self::assertNull($cursors->issue($this->search(), FileSearchCursor::NAME, null));
		self::assertSame([FileSearchCursor::NAME, [40, 16]], $cursors->read((string)$cursors->issue($this->search(), FileSearchCursor::NAME, [40, 16]), $this->search(limit: 3)));
		self::assertSame([FileSearchCursor::CONTENT, [2, 5, 35]], $cursors->read((string)$cursors->issue($this->search(), FileSearchCursor::CONTENT, [35, 2, 5]), $this->search()));
	}

	/** @return void Every cursor fits the accepted length, whatever the query and the folder, and shows none of them. */
	public function testEveryCursorFitsAndRevealsNothing(): void {
		$cursors = new FileSearchCursor(new SealingCrypto());
		$search = $this->search(str_repeat('u', 64), str_repeat('ç', 3000), '/' . str_repeat('a', 4000));
		$position = array_map(static fn (int $i): int => $i * intdiv(PHP_INT_MAX, FileSearchCursor::LISTED), range(1, FileSearchCursor::LISTED));
		$cursor = (string)$cursors->issue($search, FileSearchCursor::CONTENT_AND_TITLE, $position);
		self::assertLessThanOrEqual(FileSearchCursor::MAX_LENGTH, strlen($cursor));
		self::assertSame([FileSearchCursor::CONTENT_AND_TITLE, $position], $cursors->read($cursor, $search));
		self::assertMatchesRegularExpression('/^[0-9a-f]+\|[0-9a-f]{32}\|[0-9a-f]{128}\|3$/', $cursor);
		self::assertStringNotContainsString('"p":', (string)hex2bin(explode('|', $cursor)[0]));
		self::assertLessThan(1000, strlen((string)$cursors->issue($search, FileSearchCursor::CONTENT, range(1000000, 1024000, 1000))), 'a first page of 25 files');
		self::assertSame(strlen((string)$cursors->issue($search, FileSearchCursor::NAME, [0, 1])), strlen((string)$cursors->issue($search, FileSearchCursor::NAME, [PHP_INT_MAX, PHP_INT_MAX])),
			'the length tells nothing of the rows passed over');
	}

	/** @return iterable<string, array{string, string, string, string}> the same search with one thing changed */
	public static function otherSearches(): iterable {
		yield 'another actor' => ['bob', 'ata', '/Docs', FileSearch::PREFIX];
		yield 'another query' => ['alice', 'atas', '/Docs', FileSearch::PREFIX];
		yield 'another folder' => ['alice', 'ata', '/', FileSearch::PREFIX];
		yield 'another match' => ['alice', 'ata', '/Docs', FileSearch::EXACT];
	}

	/** @param string $user actor @param string $query query @param string $path folder @param string $match name match @return void */
	#[DataProvider('otherSearches')]
	public function testACursorDoesNotMoveToAnotherSearch(string $user, string $query, string $path, string $match): void {
		$cursors = new FileSearchCursor(new SealingCrypto());
		$this->assertRefused($cursors, (string)$cursors->issue($this->search(), FileSearchCursor::NAME, [40, 16]), $this->search($user, $query, $path, $match));
	}

	/** @return void A changed cursor, one sealed elsewhere and something that is no cursor get the same refusal. */
	public function testATamperedOrForgedCursorIsRefused(): void {
		$cursors = new FileSearchCursor(new SealingCrypto());
		$parts = explode('|', (string)$cursors->issue($this->search(), FileSearchCursor::NAME, [40, 16]));
		foreach ([0, 1, 2] as $part) {
			$changed = $parts;
			$changed[$part][0] = $changed[$part][0] === 'a' ? 'b' : 'a';
			$this->assertRefused($cursors, implode('|', $changed), $this->search());
		}
		$elsewhere = new FileSearchCursor(new SealingCrypto('another-secret'));
		foreach ([(string)$elsewhere->issue($this->search(), FileSearchCursor::NAME, [0, 0]), '', 'no-cursor', str_repeat('a', FileSearchCursor::MAX_LENGTH + 1)] as $cursor) {
			$this->assertRefused($cursors, $cursor, $this->search());
		}
	}

	/** @return void A cursor sealed by this instance with a position no search issues is refused. */
	public function testASealedButMalformedPositionIsRefused(): void {
		$crypto = new SealingCrypto();
		$cursors = new FileSearchCursor($crypto);
		$digest = hash('sha256', "mcp.files_search.cursor.v1\0" . json_encode(['alice', 'ata', '/Docs', 'prefix'], JSON_THROW_ON_ERROR));
		$seal = static fn (array $change): string => $crypto->encrypt(json_encode($change + ['v' => 1, 's' => $digest, 'b' => 'name', 'p' => base64_encode(pack('J*', 3, 7))], JSON_THROW_ON_ERROR));
		self::assertSame(['name', [3, 7]], $cursors->read($seal([]), $this->search()), 'the control opens');
		$pack = static fn (int ...$numbers): array => ['p' => base64_encode(pack('J*', ...$numbers))];
		foreach ([['v' => 2], ['s' => 7], ['b' => 'tag'], ['b' => 1], ['p' => null], ['p' => [3, 7]], ['p' => ''], ['p' => '*'], ['p' => base64_encode('short')],
			$pack(3), $pack(3, 7, 9), $pack(-1, 0), ['b' => 'content'], ['b' => 'content', 'p' => []], ['b' => 'content', 'p' => [3, 0]], ['b' => 'content', 'p' => [3, -1]],
			['b' => 'content', 'p' => ['3']], ['b' => 'content', 'p' => ['a' => 3]], ['b' => 'content', 'p' => [PHP_INT_MAX, 1]], ['b' => 'content', 'p' => array_fill(0, 501, 1)]] as $change) {
			$this->assertRefused($cursors, $seal($change), $this->search());
		}
	}

	/** @return FileSearch a search of the actor */
	private function search(string $user = 'alice', string $query = 'ata', string $path = '/Docs', string $match = FileSearch::PREFIX, int $limit = 25): FileSearch {
		$folder = $this->createStub(Folder::class);
		return new FileSearch($user, $folder, $folder, $path, $query, $match, $limit);
	}

	/** @param FileSearchCursor $cursors the cursors @param string $cursor the cursor sent back @param FileSearch $search the search of the call @return void it gets the generic refusal */
	private function assertRefused(FileSearchCursor $cursors, string $cursor, FileSearch $search): void {
		try {
			$cursors->read($cursor, $search);
			self::fail('Accepted a cursor of another search: ' . $cursor);
		} catch (ToolFailure $error) {
			self::assertSame(SearchMessages::invalidCursor(), $error->getMessage());
		}
	}
}
