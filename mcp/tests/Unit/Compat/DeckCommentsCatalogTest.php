<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Compat;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Modules\Deck\DeckToolCatalog;
use OCA\Mcp\Modules\Deck\Tools\{CreateComment, DeleteComment, EditComment, ListComments};
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use PHPUnit\Framework\TestCase;

/** The 1.7.0 Deck comment additions leave earlier Deck grants and tool schemas intact. */
final class DeckCommentsCatalogTest extends TestCase {
	/** @return void Two explicitly approved tools, schemas and denied operations. */
	public function testApprovedDeckCommentAdditions(): void {
		self::assertSame(['comments.read', 'comments.write'], array_slice(GrantCatalog::CATALOG['deck'], -3, 2));
		self::assertFalse(GrantPolicy::defaultGranted('deck', 'comments.read'));
		self::assertFalse(GrantPolicy::defaultGranted('deck', 'comments.write'));
		self::assertSame([ListComments::class, CreateComment::class], array_slice(DeckToolCatalog::TOOLS, -8, 2));
		$read = ListComments::definition();
		self::assertSame(['deck_list_comments', 'deck', 'read', ['comments.read']], [$read->name, $read->module, $read->operation, $read->grantAnyOf]);
		self::assertSame(['card_id', 'limit', 'offset'], array_keys($read->inputSchema['properties']));
		self::assertFalse(WriteGate::isWrite($read->toArray()));
		$write = CreateComment::definition();
		self::assertSame(['deck_create_comment', 'deck', 'comments.write'], [$write->name, $write->module, $write->operation]);
		self::assertSame(['card_id', 'message', 'reply_to', 'plan_state', 'confirm_shared', 'confirm'],
			array_keys(WriteGate::publish($write->toArray())['inputSchema']['properties']));
		self::assertSame(['card_id', 'message'], $write->inputSchema['required']);
	}

	/** @return void The 1.8.0 tools append to the catalog under the existing write grant. */
	public function testApprovedDeckCommentChanges(): void {
		self::assertSame([EditComment::class, DeleteComment::class], array_slice(DeckToolCatalog::TOOLS, -6, 2));
		$operations = [];
		foreach ([EditComment::class => ['message'], DeleteComment::class => []] as $class => $fields) {
			$tool = $class::definition();
			$operations[$tool->name] = $tool->operation;
			$required = ['card_id', 'comment_id', ...$fields];
			self::assertSame($required, $tool->inputSchema['required']);
			self::assertSame([...$required, 'plan_state', 'confirm_shared', 'confirm'],
				array_keys(WriteGate::publish($tool->toArray())['inputSchema']['properties']));
			self::assertTrue(WriteGate::isWrite($tool->toArray()));
		}
		foreach (array_slice(DeckToolCatalog::TOOLS, -4) as $class) {
			$tool = $class::definition();
			$operations[$tool->name] = $tool->operation;
		}
		self::assertSame(LegacyCatalogContract::DECK_TOOLS_1_8_0, $operations);
	}
}
