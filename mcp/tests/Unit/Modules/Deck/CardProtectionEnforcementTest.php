<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\Card;
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardExclusionRule, CardRuleCodec, CardRuleConfig, CardRuleDocument, CardRuleEnforcement};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\Checking\{BoardScope, ScopedCardStatusGateway};
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Integration\{CardStatusGatewayInterface, DeckGatewayInterface, ParentBoards, ScopedDeckGateway};
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** EX-2a: item denial is independent of unrestricted boards and must precede every native door. */
final class CardProtectionEnforcementTest extends TestCase {
	/** @param IAppConfig $config Real immutable snapshot reader. @return BoardScope Unrestricted collection scope. */
	private function scope(IAppConfig $config): BoardScope {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn(null);
		return new BoardScope($policy, new NoCollectionExclusions(), new CardRuleEnforcement(new CardRuleConfig($config)));
	}

	/** @return string Complete policy, with personal and administrative layers. */
	private function rules(): string {
		return (new CardRuleCodec())->encode(new CardRuleDocument(
			[new CardExclusionRule(str_repeat('a', 32), 'alice', '70', 1)],
			[new CardAdministrativeRule(str_repeat('b', 32), '80', 2)],
		));
	}

	/** @return void No content, file handle, state, reference or effect of a denied card reaches Deck. */
	public function testEveryPrimaryDoorRefusesBeforeNativeAccessEvenWithoutBoardRestriction(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturn(true);
		$config->method('getValueString')->willReturn($this->rules());
		$inner = $this->createMock(DeckGatewayInterface::class);
		$inner->expects(self::never())->method(self::anything());
		$gateway = new ScopedDeckGateway($inner, $this->scope($config), $this->createMock(ParentBoards::class));
		foreach ([
			'updateCard' => [new Card(['id' => 70]), 'Changed', 'Text', null],
			'dependencyChangeState' => [70, 71, true],
			'cardFileShareExists' => [70, 1, $this->createMock(\OCP\Files\File::class)],
			'findCard' => [70], 'cardState' => [70], 'cardBoardId' => [70], 'cardOwnership' => [70],
			'cardAssignments' => [70], 'cardFileContext' => [70, false], 'cardFileShares' => [70],
			'cardFileShare' => [70, 1], 'cardLabelState' => [70, []], 'dependencyNode' => [70],
			'deleteCard' => [70], 'moveCard' => [70, 700, null], 'assignCardUser' => [70, 'bob'],
			'unassignCardUser' => [70, 'bob'], 'changeCardLabel' => [70, 1, true, [], []],
			'unlinkCardFile' => [70, 1, []], 'changeDependency' => [70, 71, true, []],
		] as $method => $args) {
			try { $gateway->$method('alice', ...$args); self::fail($method . ' admitted a protected card');
			} catch (DeckRefusalException) { self::addToAssertionCount(1); }
		}
	}

	/** @return void Status writes cannot use the unrestricted-board shortcut to bypass an item deny. */
	public function testStatusRefusesAdministrativeRulesForEveryActor(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturn(true);
		$config->method('getValueString')->willReturn($this->rules());
		$inner = $this->createMock(CardStatusGatewayInterface::class);
		$inner->expects(self::never())->method(self::anything());
		$gateway = new ScopedCardStatusGateway($inner, $this->scope($config), $this->createMock(ParentBoards::class));
		foreach (['alice', 'bob'] as $actor) {
			foreach ([fn () => $gateway->state($actor, 80), fn () => $gateway->setDone($actor, 80, true), fn () => $gateway->setArchived($actor, 80, true)] as $call) {
				try { $call(); self::fail('Administrative deny bypassed');
				} catch (DeckRefusalException) { self::addToAssertionCount(1); }
			}
		}
	}

	/** @return void A successful preview does not cache permission into the later mutation. */
	public function testEffectReadsFreshSnapshotAfterAnAllowedPreview(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturn(true);
		$config->expects(self::exactly(2))->method('getValueString')->willReturnOnConsecutiveCalls(
			(new CardRuleCodec())->encode(new CardRuleDocument()), $this->rules(),
		);
		$inner = $this->createMock(DeckGatewayInterface::class);
		$inner->expects(self::once())->method('findCard')->willReturn(new Card(['id' => 70]));
		$inner->expects(self::never())->method('deleteCard');
		$gateway = new ScopedDeckGateway($inner, $this->scope($config), $this->createMock(ParentBoards::class));
		self::assertSame(70, (int)$gateway->findCard('alice', 70)->getId());
		$this->expectException(DeckRefusalException::class);
		$gateway->deleteCard('alice', 70);
	}
}
