<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Deck\Handler;

use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Label;
use OCA\Mcp\Modules\Deck\Cloning\CloneCardHandler;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCloneMessages;
use OCA\Mcp\Tests\Unit\Tools\Deck\DeckTestHelpers;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/../Stubs/deck_stubs.php';

/**
 * Covers deck_clone_card (#64): Deck's own clone, then only the color of the original through the edit update, and a
 * receipt read back from the copy. The original is never written; failures are reported, never retried or undone.
 */
final class CloneCardHandlerTest extends TestCase {
	use DeckTestHelpers;

	/** @var list<string> deck operations the caller holds */
	private array $granted = ['create', 'edit', 'labels'];
	/** @var list<array{0:int,1:?string}> cards updated and the color they carried */
	private array $updates = [];

	/** The copy gets the color through the edit update; the receipt compares labels and assignees with the original. */
	public function testClonesThenSetsTheColorAndReadsTheCopyBack(): void {
		$gateway = $this->world(['color' => 'ff0000', 'labels' => ['Mestre'], 'assignees' => ['bob']], copyLabels: ['Mestre'], copyAssignees: ['bob']);
		$gateway->expects(self::once())->method('cloneCard')->with('alice', 7, 20)->willReturnCallback(fn (): Card => $this->copy);
		$payload = $this->payload($this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice'));
		self::assertTrue($payload['cloned']);
		self::assertSame(7, $payload['originId']);
		self::assertSame(90, $payload['id']);
		self::assertSame('ff0000', $payload['color']);
		self::assertTrue($payload['colorApplied']);
		self::assertSame([[], []], [$payload['missingLabels'], $payload['missingAssignees']]);
		self::assertArrayNotHasKey('warnings', $payload);
		self::assertSame([[90, 'ff0000']], $this->updates, 'only the copy is updated, once, with the color of the original');
	}

	/** Without a color there is no second write and no color claim. */
	public function testWithoutColorThereIsNoSecondWrite(): void {
		$gateway = $this->world([]);
		$gateway->method('cloneCard')->willReturnCallback(fn (): Card => $this->copy);
		$payload = $this->payload($this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice'));
		self::assertNull($payload['colorApplied']);
		self::assertSame([], $this->updates);
	}

	/** Without stackId the copy goes to the list of the original, as Deck does. */
	public function testDefaultsToTheListOfTheOriginal(): void {
		$gateway = $this->world([]);
		$gateway->expects(self::once())->method('cloneCard')->with('alice', 7, 10)->willReturnCallback(fn (): Card => $this->copy);
		$this->payload($this->handler($gateway)->handle(['cardId' => 7], 'alice'));
	}

	/** A failed color write keeps the copy, says so, and is not retried or undone. */
	public function testFailedColorKeepsTheCopyWithAWarning(): void {
		$gateway = $this->world(['color' => 'ff0000'], update: 'fail');
		$gateway->method('cloneCard')->willReturnCallback(fn (): Card => $this->copy);
		$gateway->expects(self::never())->method('deleteCard');
		$payload = $this->payload($this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice'));
		self::assertTrue($payload['cloned']);
		self::assertFalse($payload['colorApplied']);
		self::assertSame([DeckCloneMessages::clonedWithoutColor()], $payload['warnings']);
		self::assertCount(1, $this->updates);
	}

	/** A color Deck saved before failing (a listener, the activity) is read back as applied, not reported missing. */
	public function testColorSavedBeforeAFailureIsApplied(): void {
		$gateway = $this->world(['color' => 'ff0000'], update: 'save-then-fail');
		$gateway->method('cloneCard')->willReturnCallback(fn (): Card => $this->copy);
		$payload = $this->payload($this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice'));
		self::assertTrue($payload['colorApplied']);
		self::assertArrayNotHasKey('warnings', $payload);
		self::assertCount(1, $this->updates, 'the color is written once');
	}

	/** A color that cannot be read back after a failed write is unconfirmed, never retried. */
	public function testColorThatCannotBeReadBackIsUnconfirmed(): void {
		$gateway = $this->world(['color' => 'ff0000'], update: 'fail', rereadFails: true);
		$gateway->method('cloneCard')->willReturnCallback(fn (): Card => $this->copy);
		$payload = $this->payload($this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice'));
		self::assertSame('unconfirmed', $payload['colorApplied']);
		self::assertSame([DeckCloneMessages::colorUnconfirmed()], $payload['warnings']);
		self::assertCount(1, $this->updates);
	}

	/** Once the copy exists, a receipt that cannot be read is unconfirmed with the id: never an error inviting a second clone. */
	public function testReceiptFailureAfterTheCloneIsUnconfirmedWithTheId(): void {
		$gateway = $this->world([], copyReadFails: true);
		$gateway->expects(self::once())->method('cloneCard')->willReturnCallback(fn (): Card => $this->copy);
		$gateway->expects(self::never())->method('deleteCard');
		$result = $this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice');
		self::assertArrayNotHasKey('isError', $result);
		$payload = $this->payload($result);
		self::assertSame([true, false, 90, 7], [$payload['cloned'], $payload['confirmed'], $payload['id'], $payload['originId']]);
		self::assertSame([DeckCloneMessages::clonedUnconfirmed(90)], $payload['warnings']);
	}

	/** The original only needs read: a template board shared read-only is a valid source, and only the destination is gated. */
	public function testReadOnlyOriginIsCloned(): void {
		$gateway = $this->world([]);
		$gateway->expects(self::never())->method('cardOwnership');
		$gateway->expects(self::once())->method('cloneCard')->willReturnCallback(fn (): Card => $this->copy);
		self::assertTrue($this->payload($this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice'))['cloned']);
	}

	/** Labels and assignees Deck did not copy are named. */
	public function testMissingLabelsAndAssigneesAreReported(): void {
		$gateway = $this->world(['labels' => ['A', 'B'], 'assignees' => ['bob', 'carol']], copyLabels: ['A'], copyAssignees: ['bob']);
		$gateway->method('cloneCard')->willReturnCallback(fn (): Card => $this->copy);
		$payload = $this->payload($this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice'));
		self::assertSame(['B'], $payload['missingLabels']);
		self::assertSame(['carol'], $payload['missingAssignees']);
		self::assertSame([DeckCloneMessages::labelsMissing(), DeckCloneMessages::assigneesMissing()], $payload['warnings']);
	}

	/** @return iterable<string,array{array<string,mixed>,list<string>,string}> original, grants and the refusal */
	public static function missingGrants(): iterable {
		yield 'labels without deck.labels' => [['labels' => ['A']], ['create', 'edit'], DeckCloneMessages::labelsNeedGrant()];
		yield 'color without deck.edit' => [['color' => 'ff0000'], ['create', 'labels'], DeckCloneMessages::colorNeedsGrant()];
	}

	/**
	 * @param array<string,mixed> $original the original card
	 * @param list<string> $granted deck operations held
	 * @param string $refusal expected text
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('missingGrants')]
	public function testMissingPermissionRefusesBeforeAnyWrite(array $original, array $granted, string $refusal): void {
		$this->granted = $granted;
		$gateway = $this->world($original);
		$gateway->expects(self::never())->method('cloneCard');
		$result = $this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice');
		self::assertTrue($result['isError'] ?? false);
		self::assertSame($refusal, $this->text($result));
		self::assertSame([], $this->updates);
	}

	/** A hidden, protected or missing original is refused before anything is written. */
	public function testHiddenOriginalIsRefusedBeforeAnyWrite(): void {
		$gateway = $this->gatewayOwnedBy('alice');
		$gateway->method('findCard')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$gateway->expects(self::never())->method('cloneCard');
		$result = $this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20], 'alice');
		self::assertTrue($result['isError'] ?? false);
	}

	/** A clone of somebody else's card that fails midway is unconfirmed, never "nothing was saved". */
	public function testFailedCloneOfAForeignCardIsUnconfirmed(): void {
		$gateway = $this->world(['owner' => 'pedro']);
		$gateway->method('cloneCard')->willThrowException(new \RuntimeException('activity failed'));
		$gateway->expects(self::never())->method('findCreatedCard');
		$result = $this->handler($gateway)->handle(['cardId' => 7, 'stackId' => 20, 'confirm_shared' => true], 'alice');
		self::assertArrayNotHasKey('isError', $result, 'an unconfirmed write is not an error that invites a retry');
		self::assertStringContainsString('deck_list_cards', $this->text($result));
	}

	private Card $copy;

	/**
	 * @param array<string,mixed> $original fields of the original card (color, labels, assignees, owner)
	 * @param list<string> $copyLabels label titles the copy reads back with
	 * @param list<string> $copyAssignees accounts the copy reads back with
	 * @param string $update 'ok', 'fail' (nothing saved, exception) or 'save-then-fail' (color saved, then exception)
	 * @param bool $rereadFails whether reading the copy after the color write fails
	 * @param bool $copyReadFails whether reading the copy back for the receipt fails
	 * @return DeckGatewayInterface&MockObject the gateway double
	 */
	private function world(array $original, array $copyLabels = [], array $copyAssignees = [], string $update = 'ok', bool $rereadFails = false,
		bool $copyReadFails = false): DeckGatewayInterface&MockObject {
		$gateway = $this->gatewayOwnedBy('alice');
		$origin = $this->card(['id' => 7, 'stackId' => 10, 'title' => 'Mestre', 'owner' => $original['owner'] ?? 'alice', 'color' => $original['color'] ?? null,
			'labels' => array_map(static fn (string $t): Label => new Label(['title' => $t, 'color' => '00ff00']), $original['labels'] ?? []),
			'assignedUsers' => array_map(static fn (string $u): Assignment => new Assignment(['participant' => $u]), $original['assignees'] ?? [])]);
		$this->copy = $this->card(['id' => 90, 'stackId' => 20, 'title' => 'Mestre', 'owner' => $original['owner'] ?? 'alice',
			'labels' => array_map(static fn (string $t): Label => new Label(['title' => $t, 'color' => '00ff00']), $copyLabels),
			'assignedUsers' => array_map(static fn (string $u): Assignment => new Assignment(['participant' => $u]), $copyAssignees)]);
		$gateway->method('findCard')->willReturnCallback(fn (string $uid, int $id): Card => $id === 7 ? $origin
			: ($copyReadFails ? throw new \RuntimeException('acl revoked') : $this->copy));
		$gateway->method('cardBoardId')->willReturn(1);
		$reads = 0;
		$gateway->method('cardState')->willReturnCallback(function () use (&$reads, $rereadFails): Card {
			if (++$reads > 1 && $rereadFails) {
				throw new \RuntimeException('database gone');
			}
			return $this->copy;
		});
		$gateway->method('updateCard')->willReturnCallback(function (string $uid, Card $card) use ($update, $origin): Card {
			self::assertNotSame($origin, $card, 'the original is never written');
			$this->updates[] = [$card->getId(), $card->getColor()];
			if ($update === 'fail') {
				$this->copy->setColor(null);
				throw new \RuntimeException('update failed');
			}
			if ($update === 'save-then-fail') {
				throw new \RuntimeException('activity failed after the save');
			}
			return $card;
		});
		$gateway->expects(self::never())->method('moveCard');
		return $gateway;
	}

	/**
	 * @param DeckGatewayInterface $gateway gateway double
	 * @return CloneCardHandler the handler with the grants of this test
	 */
	private function handler(DeckGatewayInterface $gateway): CloneCardHandler {
		return new CloneCardHandler($gateway, $this->createMock(LoggerInterface::class), $this->cardFormatter(),
			fn (string $operation): bool => in_array($operation, $this->granted, true));
	}
}
