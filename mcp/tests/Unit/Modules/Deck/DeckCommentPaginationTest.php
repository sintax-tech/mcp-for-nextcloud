<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use DateTime;
use OCA\Mcp\Modules\Deck\Integration\DeckComments;
use OCP\Comments\{IComment, ICommentsManager};
use OCP\{ISession, IUserManager};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_comments.php';

/** Checks the timestamp and ID cursor used to turn Deck's native comment queries into offset pages. */
final class DeckCommentPaginationTest extends TestCase {
	private const COUNT = 487;

	/** @return iterable<string,array{int}> Sizes around the underlying 200-row skip batch. */
	public static function limits(): iterable {
		foreach ([7, 20, 100, 199, 200, 201] as $limit) {
			yield "limit $limit" => [$limit];
		}
	}

	/** @param int $limit Page size. @return void Follows every emitted offset and enumerates each row exactly once. */
	#[DataProvider('limits')]
	public function testPagesPreserveOrderAcrossTimestampTiesAndNativeBatches(int $limit): void {
		[$comments, $expected] = $this->fixture();
		$offset = 0;
		$seen = [];
		foreach (array_chunk($expected, $limit) as $expectedPage) {
			$result = $comments->page('alice', 70, $limit, $offset);
			$ids = array_column($result['comments'], 'id');
			self::assertSame($expectedPage, $ids, "offset $offset");
			array_push($seen, ...$ids);
			self::assertSame(count($seen) < self::COUNT ? count($seen) : null, $result['next_offset']);
			$offset = $result['next_offset'];
		}
		self::assertSame($expected, $seen);
	}

	/** @return void A high offset skips two full native batches and part of a third. */
	public function testHighOffsetAndEndOfCollection(): void {
		[$comments, $expected] = $this->fixture();
		$page = $comments->page('alice', 70, 20, 450);
		self::assertSame(array_slice($expected, 450, 20), array_column($page['comments'], 'id'));
		self::assertSame(470, $page['next_offset']);
		foreach ([self::COUNT, self::COUNT + 70] as $offset) {
			self::assertSame(['comments' => [], 'next_offset' => null], $comments->page('alice', 70, 20, $offset));
		}
	}

	/** @return array{DeckComments,list<int>} Native cursor double and independently grouped reference ordering. */
	private function fixture(): array {
		$rows = [];
		$groups = [];
		foreach (range(1, self::COUNT) as $id) {
			// Repeated timestamps whose order disagrees with ID order.
			$timestamp = ($id * 37) % 43;
			$rows[$id] = [$timestamp, $id];
			$groups[$timestamp][] = $id;
		}
		krsort($groups, SORT_NUMERIC);
		$expected = [];
		foreach ($groups as $ids) {
			rsort($ids, SORT_NUMERIC);
			array_push($expected, ...$ids);
		}

		$manager = $this->createStub(ICommentsManager::class);
		$manager->method('getCommentsWithVerbForObjectSinceComment')->willReturnCallback(
			function (string $type, string $id, array $verbs, int $cursor, string $order, int $limit, bool $includeLastKnown) use ($rows): array {
				self::assertSame(['deckCard', '70', ['comment'], 'desc'], [$type, $id, $verbs, $order]);
				return $this->nativePage($rows, $cursor, $limit, $includeLastKnown);
			},
		);
		$session = $this->createStub(ISession::class);
		$session->method('get')->willReturn('alice');
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			[ICommentsManager::class, $manager],
			[IUserManager::class, $this->createStub(IUserManager::class)],
		]);
		return [new DeckComments($container, $session), $expected];
	}

	/** @param array<int,array{int,int}> $rows Rows indexed by ID, each holding (timestamp, ID).
	 * @param int $cursor Native comment ID, or zero for the first page.
	 * @param int $limit Maximum number of rows, or zero for all rows.
	 * @param bool $includeLastKnown Include the cursor itself when present.
	 * @return list<IComment> Descending native page. */
	private function nativePage(array $rows, int $cursor, int $limit, bool $includeLastKnown): array {
		if ($cursor > 0) {
			$lastKnown = $rows[$cursor] ?? null;
			$rows = array_filter($rows, static function (array $row) use ($cursor, $lastKnown, $includeLastKnown): bool {
				// Nextcloud falls back to ID alone for a deleted cursor.
				$position = $lastKnown === null ? $row[1] <=> $cursor : $row <=> $lastKnown;
				return $position < 0 || ($includeLastKnown && $position === 0);
			});
		}
		usort($rows, static fn (array $a, array $b): int => $b <=> $a);
		if ($limit > 0) {
			$rows = array_slice($rows, 0, $limit);
		}
		return array_map(fn (array $row): IComment => $this->comment($row[0], $row[1]), $rows);
	}

	/** @param int $timestamp Creation timestamp. @param int $id Native comment ID. @return IComment Stored row. */
	private function comment(int $timestamp, int $id): IComment {
		$comment = $this->createStub(IComment::class);
		$comment->method('getId')->willReturn((string)$id);
		$comment->method('getObjectType')->willReturn('deckCard');
		$comment->method('getObjectId')->willReturn('70');
		$comment->method('getVerb')->willReturn('comment');
		$comment->method('getActorId')->willReturn('alice');
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getCreationDateTime')->willReturn(new DateTime('@' . $timestamp));
		$comment->method('getParentId')->willReturn('0');
		$comment->method('getMessage')->willReturn('Comment ' . $id);
		$comment->method('getMentions')->willReturn([]);
		return $comment;
	}
}
