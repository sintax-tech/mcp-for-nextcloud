<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Activity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SC-DK: Deck events never reach the Activity tool, so no board, card or count of a board outside the scope can leak
 * through it. Deck writes its events with object types deck_board and deck_card and with subject and message
 * parameters; the projection only knows Files and simple Calendar shapes and omits every other event entirely.
 */
final class ActivityDeckEventsTest extends TestCase {
	/** @return iterable<string, array{array<string, mixed>}> Deck event rows as the Activity app stores them */
	public static function deckEvents(): iterable {
		$base = ['app' => 'deck', 'type' => 'deck', 'affecteduser' => 'alice', 'user' => 'bob', 'message' => '', 'messageparams' => '[]', 'objects' => [], 'link' => '', 'file' => ''];
		yield 'card created' => [$base + ['subject' => 'card_create', 'subjectparams' => '{"card":{"id":80,"title":"Secret"},"board":{"id":8,"title":"Hidden"}}', 'object_type' => 'deck_card', 'object_id' => 80, 'object_name' => 'Secret']];
		yield 'board shared' => [$base + ['subject' => 'board_share', 'subjectparams' => '{"board":{"id":8,"title":"Hidden"}}', 'object_type' => 'deck_board', 'object_id' => 8, 'object_name' => 'Hidden']];
		yield 'card without names' => [$base + ['subject' => 'card_update', 'subjectparams' => '[]', 'object_type' => 'deck_card', 'object_id' => 80, 'object_name' => '']];
	}

	/** @param array<string, mixed> $row */
	#[DataProvider('deckEvents')]
	public function testEveryDeckEventIsOmittedWhole(array $row): void {
		$r = new ActivityProjectionRig($this);
		$this->assertNull($r->projection->project($r->projection->begin('alice', null), $row));
		$this->assertSame(0, $r->rootReads, 'nothing native is read for an event of an unknown producer');
	}
}
