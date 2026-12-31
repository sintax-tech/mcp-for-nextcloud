<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\Migration\{DeckBoardsGrantFold, DeckCommentsGrantFold, DeckShareGrantFold};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A new Full preset retains the old effective access and records the opt-in for review. */
final class DeckBoardsGrantFoldTest extends TestCase {
	/** @return iterable<string,array{list<string>,list<\OCA\Mcp\Access\Grants\Migration\GrantFold>}> Installed Full presets. */
	public static function versions(): iterable {
		$old = ['read', 'create', 'edit', 'move', 'delete', 'labels'];
		$comments = [...$old, 'comments.read', 'comments.write'];
		yield 'after share' => [[...$comments, 'share'], []];
		yield 'before share' => [$comments, [DeckShareGrantFold::fold()]];
		yield 'before comments' => [$old, [DeckCommentsGrantFold::fold(), DeckShareGrantFold::fold()]];
	}

	/** @param list<string> $previous Previous Full preset.
	 * @param list<\OCA\Mcp\Access\Grants\Migration\GrantFold> $pending Earlier steps still pending. */
	#[DataProvider('versions')]
	public function testUpgradeKeepsNewGrantDenied(array $previous, array $pending): void {
		$rig = new GrantFoldRig($this);
		foreach ($previous as $operation) {
			$rig->data->user['owner']['mcp']['grant_deck_' . $operation] = '1';
		}
		$rig->group('shared', ['deck' => $previous], ['member']);
		$folds = [...$pending, DeckBoardsGrantFold::fold()];
		self::assertContains(DeckBoardsGrantFold::ID, $rig->runner->run($folds));
		self::assertSame('0', $rig->values('owner')['grant_deck_boards']);
		self::assertNotContains('boards', $rig->rows('shared')['deck']);
		self::assertSame(['items' => [
			['scope' => 'group', 'subject' => 'shared', 'operations' => ['boards']],
			['scope' => 'user', 'subject' => 'owner', 'operations' => ['boards']],
		], 'total' => 2], $rig->notices->get(DeckBoardsGrantFold::NOTICE));
		self::assertSame([], $rig->runner->run($folds));
	}
}
