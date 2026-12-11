<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Deck\Db\Card;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Deck\{DeckExecutionContext, DeckModule};
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Integration\{CardFormatter, DeckCapabilities, DeckCommentCounts, DeckGatewayInterface, ParentBoards, ScopedDeckGateway};
use OCA\Mcp\Modules\Deck\Presentation\{DeckGuideNotes, DeckView};
use OCA\Mcp\Modules\Deck\Reading\{ListCardsHandler, ReadCardHandler};
use OCA\Mcp\Modules\Deck\Tools\{ListBoards, ListCards, ListStacks, ReadCard};
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\IURLGenerator;
use OCP\{IUser, IUserManager};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

require_once __DIR__ . '/../Tools/Deck/Stubs/deck_stubs.php';
require_once __DIR__ . '/../Tools/Deck/Stubs/deck_comments.php';

final class DeckChatContractTest extends TestCase {
	/** @return void The selector helper has app visibility but does not advertise any rendering template. */
	public function testReadToolsAdvertiseOnlyTheIntendedView(): void {
		$boards = ListBoards::definition()->ui->metadata();
		self::assertSame(['ui' => ['visibility' => ['model', 'app']]], $boards);
		foreach ([ListStacks::class, ListCards::class, ReadCard::class] as $type) {
			$definition = $type::definition()->toArray();
			self::assertSame(['resourceUri' => ChatAppResources::DECK_URI, 'visibility' => ['model', 'app']],
				ToolUi::publish($definition, true)['_meta']['ui']);
			self::assertSame([], ToolUi::publish($definition, false));
		}
	}

	/** @return void The normal registry runs one tool path, and only app-enabled calls receive the projection. */
	public function testDeckListingThroughTheRegistryKeepsTheTextFallbackIdentical(): void {
		$gateway = $this->createStub(DeckGatewayInterface::class);
		$gateway->method('listCards')->willReturn(['items' => [$this->card(71)], 'boardId' => 7]);
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('grantedAny')->willReturn(true);
		$services = $this->createMock(ContainerInterface::class);
		$services->expects(self::exactly(2))->method('get')->willReturnMap([
			[DeckGatewayInterface::class, $gateway], [GrantPolicy::class, $policy],
		]);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($this->createStub(IUser::class));
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$execution = new DeckExecutionContext($services, $apps, new NullLogger(),
			$this->createStub(IURLGenerator::class), $this->createStub(ITimeFactory::class), $users);
		$tools = $this->createStub(ContainerInterface::class);
		$tools->method('get')->willReturn(new ListCards($execution));
		$module = new DeckModule($tools, new DeckGuideNotes(new DeckCapabilities($apps)));
		$registry = new ToolRegistry([$module], $policy, $apps, $users, new NullLogger());

		$args = ['stackId' => 700];
		$fallback = $registry->call('deck_list_cards', $args, 'alice');
		$withView = $registry->call('deck_list_cards', $args, 'alice', true);
		self::assertArrayNotHasKey('structuredContent', $fallback);
		self::assertSame($fallback['content'], $withView['content']);
		self::assertSame(71, $withView['structuredContent']['deck']['cards'][0]['id']);
		self::assertArrayNotHasKey('commentsCount', $withView['structuredContent']['deck']['cards'][0]);
	}

	/** @return void Reuses admitted card targets and queries only their authorized counts. */
	public function testPageAndTextAgreeAndCommentsAreOneBatch(): void {
		$gateway = $this->createStub(DeckGatewayInterface::class);
		$gateway->method('listCards')->willReturn(['items' => [$this->card(71), $this->card(72)], 'boardId' => 7]);
		$manager = $this->createMock(ICommentsManager::class);
		$manager->expects(self::once())->method('getNumberOfCommentsForObjects')->with('deckCard', ['71', '72'], null, 'comment')
			->willReturn([71 => 2, 88 => 99]);
		$formatter = $this->formatter();
		$base = new ListCardsHandler($gateway, new NullLogger(), $formatter);
		$withView = new ListCardsHandler($gateway, new NullLogger(), $formatter, $this->view(true, $manager));
		$args = ['stackId' => 700, 'limit' => 10];
		$fallback = $base->handle($args, 'alice');
		$result = $withView->handle($args, 'alice');
		$rows = $result['structuredContent']['deck']['cards'];
		self::assertSame([71, 72], array_column($rows, 'id'));
		self::assertSame([2, 0], array_column($rows, 'commentsCount'));
		self::assertSame($fallback['content'], $result['content']);
		self::assertSame($fallback, ToolUi::presentResult(ListCards::definition()->toArray(), $result, false));
		self::assertSame([71, 72], array_column(json_decode($fallback['content'][0]['text'], true)['cards'], 'id'));
	}

	/** @return void Counts cover only displayed cards, require the grant and fail independently of the card read. */
	public function testCountsAreOptionalAndBounded(): void {
		$gateway = $this->createStub(DeckGatewayInterface::class);
		$gateway->method('listCards')->willReturn(['items' => array_map($this->card(...), range(71, 81)), 'boardId' => 7]);
		$gateway->method('findCard')->willReturn($this->card(71));
		$closed = $this->createMock(ICommentsManager::class);
		$closed->expects(self::never())->method('getNumberOfCommentsForObjects');
		$closed->expects(self::never())->method('getNumberOfCommentsForObject');
		$list = new ListCardsHandler($gateway, new NullLogger(), $this->formatter(), $this->view(false, $closed));
		$rows = $list->handle(['stackId' => 700], 'alice')['structuredContent']['deck']['cards'];
		self::assertSame([], array_column($rows, 'commentsCount'));
		$bounded = $this->createMock(ICommentsManager::class);
		$bounded->expects(self::once())->method('getNumberOfCommentsForObjects')
			->with('deckCard', array_map('strval', range(71, 80)), null, 'comment')->willReturn([71 => 2, 80 => 1, 81 => 99]);
		$bounded->expects(self::never())->method('getNumberOfCommentsForObject');
		$list = new ListCardsHandler($gateway, new NullLogger(), $this->formatter(), $this->view(true, $bounded));
		$rows = $list->handle(['stackId' => 700], 'alice')['structuredContent']['deck']['cards'];
		self::assertCount(11, $rows);
		self::assertSame([2, 0, 0, 0, 0, 0, 0, 0, 0, 1], array_column($rows, 'commentsCount'));
		self::assertArrayNotHasKey('commentsCount', $rows[10]);
		$detail = new ReadCardHandler($gateway, new NullLogger(), $this->formatter(), $this->view(false, $closed));
		self::assertArrayNotHasKey('commentsCount', $detail->handle(['cardId' => 71], 'alice')['structuredContent']['deck']['card']);

		$failing = $this->createMock(ICommentsManager::class);
		$failing->expects(self::once())->method('getNumberOfCommentsForObjects')->willThrowException(new RuntimeException());
		$detail = new ReadCardHandler($gateway, new NullLogger(), $this->formatter(), $this->view(true, $failing));
		$result = $detail->handle(['cardId' => 71], 'alice');
		$card = $result['structuredContent']['deck']['card'];
		self::assertArrayNotHasKey('isError', $result);
		self::assertArrayNotHasKey('commentsCount', $card);
		self::assertSame(2000, mb_strlen($card['description']));
		self::assertSame(2001, mb_strlen(json_decode($result['content'][0]['text'], true)['description']));
	}

	/** @return void The scoped gateway refuses foreign columns before exposing entries or comment counts. */
	public function testBoardOutsideScopeCannotProduceAView(): void {
		$inner = $this->createMock(DeckGatewayInterface::class);
		$inner->expects(self::never())->method('listCards');
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn(['7']);
		$parents = $this->createStub(ParentBoards::class);
		$parents->method('ofStack')->willReturn(8);
		$scope = new BoardScope($policy, new NoCollectionExclusions(), new NoCardProtections($this));
		$gateway = new ScopedDeckGateway($inner, $scope, $parents);
		$manager = $this->createMock(ICommentsManager::class);
		$manager->expects(self::never())->method('getNumberOfCommentsForObjects');
		$handler = new ListCardsHandler($gateway, new NullLogger(), $this->formatter(), $this->view(true, $manager));
		$result = $handler->handle(['stackId' => 800], 'alice');
		self::assertTrue($result['isError']);
		self::assertArrayNotHasKey('structuredContent', $result);
	}

	/** @param int $id Fixture card. @return Card Admitted card with a long native description. */
	private function card(int $id): Card {
		return new Card(['id' => $id, 'stackId' => 700, 'title' => "Card $id", 'description' => str_repeat('á', 2001)]);
	}

	/** @return CardFormatter Production projection over fixture time and URL services. */
	private function formatter(): CardFormatter {
		return new CardFormatter($this->createStub(IURLGenerator::class), $this->createStub(ITimeFactory::class));
	}

	/** @param bool $grant Effective opt-in. @param ICommentsManager $manager Native comments test boundary.
	 * @return DeckView Real Deck chat projection. */
	private function view(bool $grant, ICommentsManager $manager): DeckView {
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback(static fn ($actor, $module, $operation) =>
			$grant && [$actor, $module, $operation] === ['alice', 'deck', 'comments.read']);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([[GrantPolicy::class, $policy], [ICommentsManager::class, $manager]]);
		return new DeckView(new DeckCommentCounts($container));
	}
}
