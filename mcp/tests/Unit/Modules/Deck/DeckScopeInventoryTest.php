<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Mcp\Modules\Deck\Checking\ScopedAssignedCardLookup;
use OCA\Mcp\Modules\Deck\Checking\ScopedCardStatusGateway;
use OCA\Mcp\Modules\Deck\Integration\ScopedDeckGateway;
use OCA\Mcp\Modules\Deck\Checking\ScopedLabelCatalog;
use OCA\Mcp\Modules\Deck\Integration\AssignedCardLookup;
use OCA\Mcp\Modules\Deck\Integration\CardStatusGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckLabelCatalog;
use PHPUnit\Framework\TestCase;

/**
 * SC-DK, lesson of CS-53: a consumer outside the diff must not bypass the board scope. Every entry point of the app
 * into Deck is listed here with how it narrows to the scope; a new method, a new native import outside the
 * Integration folder or a registration that hands out an unscoped door fails this test before it can leak.
 */
final class DeckScopeInventoryTest extends TestCase {
	/** How each method of every entry point narrows to the board scope. */
	private const CLASSIFIED = [
		DeckGatewayInterface::class => [
			'board' => ['listLabels', 'listStacks', 'boardOwnership', 'boardCardCount', 'stacksOf', 'createStack', 'deleteEmptyBoard'],
			'card' => ['dependencyChangeState', 'cardFileContext', 'cardFileShares', 'cardFileShare', 'cardFileShareExists', 'cardLabelState',
				'findCard', 'cardOwnership', 'cardBoardId', 'cardState', 'cardAssignments', 'changeDependency', 'unlinkCardFile',
				'changeCardLabel', 'assignCardUser', 'unassignCardUser', 'updateCard', 'moveCard', 'cloneCard', 'deleteCard', 'dependencyNode'],
			'stack' => ['listCards', 'validateAssignees', 'stackOwnership', 'stackCardCount', 'findCreatedCard', 'deletedStack', 'createCard',
				'deleteEmptyStack'],
			'filtered list' => ['listBoards', 'ownedBoards', 'followupCards'],
			'scoped catalog' => ['boardLabels'],
			'item policy batch' => ['cardProtectionSnapshot'],
			'refused when restricted' => ['createBoard'],
		],
		CardStatusGatewayInterface::class => ['card' => ['state', 'setDone', 'setArchived']],
		DeckLabelCatalog::class => [
			'board' => ['readBoardLabels', 'boardLabelState', 'createLabel'],
			'label' => ['labelState', 'updateLabel', 'deleteLabel'],
			'stack' => ['stackLabels'],
			'card' => ['assignCardLabel'],
		],
		AssignedCardLookup::class => ['filtered list' => ['ids']],
	];

	/** The scoped decorator of each entry point. */
	private const DECORATORS = [
		DeckGatewayInterface::class => ScopedDeckGateway::class,
		CardStatusGatewayInterface::class => ScopedCardStatusGateway::class,
		DeckLabelCatalog::class => ScopedLabelCatalog::class,
		AssignedCardLookup::class => ScopedAssignedCardLookup::class,
	];

	public function testEveryMethodOfEveryEntryPointIsClassifiedExactlyOnce(): void {
		foreach (self::CLASSIFIED as $interface => $groups) {
			$classified = array_merge(...array_values($groups));
			$this->assertSame(count($classified), count(array_unique($classified)), "$interface: a method is classified twice");
			$methods = array_map(static fn (\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass($interface))->getMethods());
			sort($methods);
			sort($classified);
			$this->assertSame($methods, $classified, "$interface: every method must say how it narrows to the board scope");
		}
	}

	public function testEveryEntryPointHasItsScopedDecorator(): void {
		foreach (self::DECORATORS as $interface => $decorator) {
			$this->assertTrue(is_subclass_of($decorator, $interface), "$decorator must implement $interface");
			$this->assertTrue((new \ReflectionClass($decorator))->isFinal());
		}
	}

	public function testTheRegistrationHandsOutOnlyScopedDoors(): void {
		$source = (string)file_get_contents(__DIR__ . '/../../../../lib/Modules/Deck/DeckRegistration.php');
		foreach (self::DECORATORS as $interface => $decorator) {
			if ($interface === DeckLabelCatalog::class) {
				continue; // handed out by the scoped gateway's boardLabels(), never registered on its own
			}
			$short = substr($decorator, strrpos($decorator, '\\') + 1);
			$this->assertStringContainsString($short, $source, "the registration must bind $interface to $short");
		}
	}

	/** The unscoped native doors are built only by the registration (and the native gateway for its own catalog). */
	public function testNobodyElseNamesAnUnscopedDoor(): void {
		$root = __DIR__ . '/../../../../lib';
		$allowed = ['Modules/Deck/DeckRegistration.php', 'Modules/Deck/Integration/DeckServiceGateway.php'];
		$found = [];
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			$path = substr($file->getPathname(), strlen($root) + 1);
			if (!str_ends_with($path, '.php') || in_array($path, $allowed, true)) {
				continue;
			}
			// Executable code only: a {@see} in a comment is not a door.
			$code = implode('', array_map(static fn (mixed $t): string => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t,
				token_get_all((string)file_get_contents($file->getPathname()))));
			foreach (['DeckServiceGateway', 'CardStatusGateway', 'AssignedCards', 'DeckBoardLabels'] as $class) {
				if (preg_match('/\b' . $class . '\b(?!Interface)/', $code) === 1 && !str_ends_with($path, 'Integration/' . $class . '.php')) {
					$found[] = "$path: $class";
				}
			}
		}
		$this->assertSame([], $found);
	}

	/** Native Deck classes are named only in the Integration folder, whose doors are the entry points above. */
	public function testNativeDeckIsNamedOnlyInIntegration(): void {
		$root = __DIR__ . '/../../../../lib';
		$outside = [];
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			$path = substr($file->getPathname(), strlen($root) + 1);
			if (!str_ends_with($path, '.php') || str_starts_with($path, 'Modules/Deck/Integration/')) {
				continue;
			}
			$code = (string)file_get_contents($file->getPathname());
			// Not even a native entity type: the decorators that need one live in Integration too (contract §9.5).
			if (preg_match_all('/OCA\\\\Deck\\\\[A-Za-z\\\\]+/', $code, $m) > 0) {
				$outside[$path] = array_values(array_unique($m[0]));
			}
		}
		$this->assertSame([], $outside);
	}
}
