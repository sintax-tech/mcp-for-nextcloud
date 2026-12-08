<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardQuery;
use OCA\Mcp\Access\ResourceScope\DeckScopeResources;
use OCA\Mcp\Modules\Deck\Integration\{DeckServiceContext, PersonalCardCandidatesAdapter};
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Native picker admission happens before cards or content services can be called. */
final class PersonalCardCandidatesTest extends TestCase {
	/** @return void A forged actor cannot resolve any native Deck service, even for an existing card. */
	public function testForeignSessionCannotReadPersonalCandidates(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		$source = new PersonalCardCandidatesAdapter(new DeckServiceContext($container),
			$this->createMock(IUserSession::class), $this->createMock(DeckScopeResources::class));
		$this->expectException(InvalidArgumentException::class);
		$source->page('alice', new PersonalCardQuery('7'));
	}

	/** @return void More than fifty owner marks must be paged before any native detail is requested. */
	public function testDescribeRejectsOversizedInputBeforeNativeReads(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		$source = new PersonalCardCandidatesAdapter(new DeckServiceContext($container),
			$this->createMock(IUserSession::class), $this->createMock(DeckScopeResources::class));
		$this->expectException(InvalidArgumentException::class);
		$source->describe('alice', array_map(strval(...), range(1, 51)));
	}
	/** @return void A missing stack READ refuses before the mapper can read even a bounded card page. */
	public function testStackAclPrecedesEveryCardQuery(): void {
		[$source, $spy] = $this->nativeSource(true);
		try { $source->page('alice', new PersonalCardQuery('7')); self::fail('Unreadable stack listed'); }
		catch (InvalidArgumentException) { self::assertSame([], $spy->cardQueries); }
	}

	/** @return void Native search receives literals, lookahead and timestamp cursor unchanged, including the UI tie limitation. */
	public function testSearchUsesNativeCursorWithoutInventingATieBreaker(): void {
		[$source, $spy] = $this->nativeSource(false);
		$page = $source->page('alice', new PersonalCardQuery('7', '100%_literal', null, 1));
		self::assertSame('1', $page['items'][0]['cardId']);
		$next = $source->page('alice', new PersonalCardQuery('7', '100%_literal', $page['nextCursor'], 1));
		self::assertSame('3', $next['items'][0]['cardId'], 'Same-timestamp card 2 is omitted as by the native UI, not recovered by a synthetic cursor');
		self::assertSame([
			['search', [7], '100%_literal', 2, null],
			['search', [7], '100%_literal', 2, 10],
		], $spy->cardQueries);
	}

	/** @return void Native failure cannot put actor, query or content details into an administrative error chain. */
	public function testNativeFailuresAreSanitizedBeforeLeavingTheAdapter(): void {
		[$source, $spy] = $this->nativeSource(false);
		$spy->failure = new \RuntimeException('alice private title feed-token');
		try { $source->page('alice', new PersonalCardQuery('7', 'private search')); self::fail('Native failure was swallowed'); }
		catch (\OCA\Mcp\Access\Policy\PolicyUnavailable $failure) {
			self::assertSame('Personal card selection unavailable', $failure->getMessage());
			self::assertNull($failure->getPrevious());
		}
	}

	/** @return void Native admission rereads every requested ID and refuses a missing card generically. */
	public function testAdmissionRequiresEveryExactCard(): void {
		[$source, $spy] = $this->nativeSource(false);
		$source->assertReadable('alice', ['1', '2']);
		self::assertSame([1, 2], $spy->individualReads);
		try { $source->assertReadable('alice', ['3']); self::fail('Missing native card admitted'); }
		catch (InvalidArgumentException $error) { self::assertSame('Personal card selection unavailable', $error->getMessage()); self::assertNull($error->getPrevious()); }
	}

	/** @return void Every identifier and the batch ceiling are validated before any service is resolved. */
	public function testAdmissionRejectsInvalidBatchBeforeNativeReads(): void {
		$container = $this->createMock(ContainerInterface::class); $container->expects(self::never())->method('get');
		$source = new PersonalCardCandidatesAdapter(new DeckServiceContext($container), $this->createMock(IUserSession::class), $this->createMock(DeckScopeResources::class));
		foreach ([['1', '02'], array_map(strval(...), range(1, 51))] as $ids) {
			try { $source->assertReadable('alice', $ids); self::fail('Invalid batch admitted'); } catch (InvalidArgumentException) { self::assertTrue(true); }
		}
	}

	/** @return void Shuffled native stack rows and an empty stack cannot repeat or hide cards across pages. */
	public function testStackSeekSurvivesNativeReorderingAndRemovalBeforeTheCursor(): void {
		[$source, $spy] = $this->nativeSource(false);
		$spy->stackIds = [30003, 30001, 30002];
		$spy->cardsByStack = [30002 => [11, 12], 30003 => [13]];
		$cursor = null; $ids = []; $pages = 0;
		do {
			$page = $source->page('alice', new PersonalCardQuery('7', '', $cursor, 1));
			$ids = array_merge($ids, array_column($page['items'], 'cardId'));
			$cursor = $page['nextCursor'];
			if (++$pages === 1) {
				self::assertSame([], $page['items'], 'The empty first stack still has a next page');
				self::assertNotNull($cursor);
				$spy->stackIds = [30003, 30002]; // Removing an earlier stack must not shift a seek cursor.
			} else { $spy->stackIds = array_reverse($spy->stackIds); }
			self::assertLessThan(10, $pages, 'Pagination must terminate');
		} while ($cursor !== null);
		self::assertSame(['11', '12', '13'], $ids);
		foreach ($spy->cardQueries as $query) { self::assertSame(1, $query[2], 'Cards stay limited at the native source'); }
	}

	/** @return void Board metadata also has a deterministic order before the fifty-item page is sliced. */
	public function testBoardPagesIgnoreNativeRowOrder(): void {
		[$source, $spy] = $this->nativeSource(false);
		$rows = array_map(static fn (int $id): array => ['id' => (string)$id, 'name' => 'Board'], range(1, 51));
		$spy->boards->method('candidates')->willReturnOnConsecutiveCalls(['items' => array_reverse($rows)], ['items' => $rows]);
		$spy->boards->method('inaccessible')->willReturn([]);
		$first = $source->boards('alice', null);
		$last = $source->boards('alice', $first['nextCursor']);
		self::assertSame(array_map(strval(...), range(1, 51)), array_column(array_merge($first['items'], $last['items']), 'boardId'));
		self::assertNull($last['nextCursor']);
	}

	/** @return void The metadata ceiling refuses generically before reading any card, without silent truncation. */
	public function testStackMetadataCeilingFailsClosed(): void {
		[$source, $spy] = $this->nativeSource(false);
		$spy->stackIds = range(1, 501);
		try { $source->page('alice', new PersonalCardQuery('7')); self::fail('Oversized board admitted'); }
		catch (InvalidArgumentException $error) {
			self::assertSame('Personal card selection unavailable', $error->getMessage());
			self::assertNull($error->getPrevious());
			self::assertSame([], $spy->cardQueries);
		}
		$spy->stackIds = range(1, 500);
		self::assertSame([], $source->page('alice', new PersonalCardQuery('7'))['items']);
	}

	/** @param bool $denied Whether stack READ fails. @return array Native service spies, never a second SQL implementation. */
	private function nativeSource(bool $denied): array {
		$spy = new \stdClass(); $spy->cardQueries = [];
		$board = new class extends \OCA\Deck\Db\Board {
			public function getDeletedAt(): int { return 0; }
			public function getTitle(): string { return 'Board'; }
		};
		$spy->stackIds = [3]; $spy->cardsByStack = [];
		$stacks = new class($spy) {
			public function __construct(private object $spy) {}
			public function findAll(int $board, ?int $limit = null, int $offset = 0): array {
				return array_map($this->find(...), array_slice($this->spy->stackIds, $offset, $limit));
			}
			public function find(int $id): object {
				return new class($id) extends \OCA\Deck\Db\Stack {
					public function __construct(private int $nativeId) { parent::__construct(); }
					public function getId(): int { return $this->nativeId; }
					public function getBoardId(): int { return 7; }
					public function getDeletedAt(): int { return 0; }
					public function getTitle(): string { return 'Stack'; }
				};
			}
		};
		$permissions = new class($denied) {
			public function __construct(private bool $denied) {}
			public function checkPermission($mapper, $id, int $permission): bool {
				if ($this->denied) { throw new InvalidArgumentException('Not found'); } return true;
			}
		};
		$cards = new class($spy) {
			public function __construct(private object $spy) {}
			public function findAll($stackId, ?int $limit = null, int $offset = 0): array {
				$this->spy->cardQueries[] = ['findAll', $stackId, $limit, $offset];
				return array_map(static fn (int $id): object => new class($id) {
					public function __construct(private int $id) {}
					public function getId(): int { return $this->id; }
					public function getTitle(): string { return 'Card'; }
				}, array_slice($this->spy->cardsByStack[$stackId] ?? [], $offset, $limit));
			}
			public function search(array $boards, object $query, ?int $limit = null, ?int $cursor = null): array {
				$this->spy->cardQueries[] = ['search', $boards, $query->term, $limit, $cursor];
				if (($this->spy->failure ?? null) !== null) { throw $this->spy->failure; }
				$rows = [];
				foreach ([[1, 10], [2, 10], [3, 9]] as [$id, $stamp]) {
					if ($cursor !== null && $stamp >= $cursor) { continue; }
					$rows[] = new class($id, $stamp) {
						public function __construct(private int $id, private int $stamp) {}
						public function getId(): int { return $this->id; }
						public function getStackId(): int { return 3; }
						public function getTitle(): string { return 'Equal title'; }
						public function getLastModified(): int { return $this->stamp; }
					};
				}
				return array_slice($rows, 0, $limit);
			}
		};
		$spy->individualReads = [];
		$cardService = new class($spy) {
			public function __construct(private object $spy) {}
			public function find(int $id): object {
				$this->spy->individualReads[] = $id;
				if ($id === 3) { throw new \OCP\AppFramework\Db\DoesNotExistException('Missing'); }
				return new class {
					public function getStackId(): int { return 3; }
					public function getTitle(): string { return 'Native title'; }
				};
			}
		};

		$parser = new class { public function parse(string $term): object { return (object)['term' => $term]; } };
		$boardService = $this->createMock(\OCA\Deck\Service\BoardService::class);
		$boardService->method('find')->willReturn($board);
		$container = $this->createMock(ContainerInterface::class);
		$services = [\OCA\Deck\Service\BoardService::class => $boardService, \OCA\Deck\Db\StackMapper::class => $stacks,
			\OCA\Deck\Service\PermissionService::class => $permissions, \OCA\Deck\Db\CardMapper::class => $cards,
			\OCA\Deck\Search\FilterStringParser::class => $parser, \OCA\Deck\Service\CardService::class => $cardService];
		$container->method('get')->willReturnCallback(static fn ($class) => $services[$class]);
		$user = $this->createMock(\OCP\IUser::class); $user->method('getUID')->willReturn('alice'); $user->method('isEnabled')->willReturn(true);
		$session = $this->createMock(IUserSession::class); $session->method('getUser')->willReturn($user);
		$spy->boards = $this->createMock(DeckScopeResources::class);
		return [new PersonalCardCandidatesAdapter(new DeckServiceContext($container), $session, $spy->boards), $spy];
	}

}
