<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{BoardMapper, CardMapper, StackMapper};
use OCA\Deck\Model\OptionalNullableValue;
use OCA\Deck\Service\{BoardService, CardService, ConfigService, PermissionService, StackService};

/** Declares and checks the native API used by each Deck archive and trash tool. */
final class DeckTrashApi {
	/** @var array<string,string> Capability to the exact affected tool. */
	public const TOOLS = [
		'deck.archive-read' => 'deck_list_archived',
		'deck.trash-read' => 'deck_list_deleted',
		'deck.trash-restore' => 'deck_restore_item',
	];

	/** @param string $key Exact tool capability key.
	 * @param callable(string,string):bool $probe Native method check.
	 * @return bool Whether every native method for this operation exists. */
	public static function supports(string $key, callable $probe): bool {
		$protection = [[StackMapper::class, 'findAll'], [StackMapper::class, 'findDeleted'],
			[CardMapper::class, 'findAllByStack'], [CardMapper::class, 'findAllArchived'], [CardMapper::class, 'findDeleted']];
		$methods = match ($key) {
			'deck.archive-read' => [[StackService::class, 'findAllArchived']],
			'deck.trash-read' => [...$protection, [BoardMapper::class, 'findAllByOwner'], [StackService::class, 'fetchDeleted'],
				[CardService::class, 'fetchDeleted'], [ConfigService::class, 'getTrashRetention']],
			'deck.trash-restore' => [...$protection, [ConfigService::class, 'getTrashRetention'],
				[BoardMapper::class, 'findAllByOwner'], [BoardMapper::class, 'find'], [BoardService::class, 'deleteUndo'],
				[PermissionService::class, 'checkPermission'], [StackMapper::class, 'find'],
				[StackMapper::class, 'findStackFromCardId'], [CardMapper::class, 'find'], [StackService::class, 'update'],
				[CardService::class, 'update'], [OptionalNullableValue::class, '__construct']],
			default => [],
		};
		foreach ($methods as [$class, $method]) {
			if (!$probe($class, $method)) {
				return false;
			}
		}
		return $methods !== [];
	}

	/** Verify named parameters on the actual native update before exposing the write. */
	public static function restoreSignature(): bool {
		$parameters = array_column((new \ReflectionMethod(CardService::class, 'update'))->getParameters(), null, 'name');
		foreach (['title', 'stackId', 'type', 'owner', 'description', 'order', 'duedate', 'deletedAt', 'archived', 'done', 'startdate'] as $parameter) {
			if (!isset($parameters[$parameter])) {
				return false;
			}
		}
		return (string)$parameters['done']->getType() === '?' . OptionalNullableValue::class;
	}
}
