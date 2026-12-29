<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Organization;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Deck\Integration\{DeckErrors, ManagedBoard};
use OCA\Mcp\Modules\Deck\Presentation\BoardEditText;
use OCA\Mcp\Modules\Deck\Structure\BoardBlueprint;

/** Signs the actual metadata, membership and ordered list identities before a native change. */
final class BoardEditPlan {
	public const EDIT_BOARD = 'deck_edit_board';
	public const ARCHIVE = 'deck_set_board_archived';
	public const EDIT_LIST = 'deck_edit_stack';
	public const REORDER = 'deck_reorder_stacks';

	/** @param ManagedBoard $boards Scoped native state. @param PlanState $signatures Instance-bound confirmation. */
	public function __construct(private ManagedBoard $boards, private PlanState $signatures) {}

	/** @param string $tool Exact tool. @param array<string,mixed> $arguments Validated arguments.
	 * @param string $actor Authenticated manager.
	 * @return array<string,mixed> Signed read-only plan. */
	public function preview(string $tool, array $arguments, string $actor): array {
		return $this->prepare($tool, $arguments, $actor)[1];
	}

	/** @param string $tool Exact tool. @param array<string,mixed> $arguments Validated arguments.
	 * @param string $actor Authenticated manager.
	 * @return array{array<string,mixed>,array<string,mixed>} Native before state and display-safe confirmation. */
	public function prepare(string $tool, array $arguments, string $actor): array {
		$arguments = self::normalize($arguments);
		$listChange = in_array($tool, [self::EDIT_LIST, self::REORDER], true);
		try {
			$board = $this->boards->read($actor, $arguments['board_id'], $listChange);
		} catch (ToolFailure|PolicyUnavailable $error) {
			throw $error;
		} catch (\Throwable $error) {
			throw new ToolFailure(DeckErrors::messageFor($error));
		}
		if ($listChange && $board['archived']) {
			throw new ToolFailure(Translator::t('Reactivate the Deck board before changing its lists.'));
		}
		[$before, $after] = match ($tool) {
			self::EDIT_BOARD => self::boardFields($board, $arguments),
			self::ARCHIVE => [['archived' => $board['archived']], ['archived' => $arguments['archived']]],
			self::EDIT_LIST => self::listTitle($board['lists'], $arguments),
			self::REORDER => self::order($board['lists'], $arguments['stack_ids']),
		};
		$plan = [
			'action' => $tool, 'board' => BoardEditText::board($board), 'before' => $before, 'after' => $after,
			'requiresSharedConfirmation' => $actor !== $board['owner'] || $board['acls'] !== [],
			'untrusted_content' => true,
			PlanState::ARGUMENT => $this->signatures->of($tool, $actor, [$board, $before, $after]),
		];
		return [$board, BoardEditText::plan($plan)];
	}

	/** @param array<string,mixed> $arguments Validated request.
	 * @return array<string,mixed> Exact native title and color, when supplied. */
	public static function normalize(array $arguments): array {
		if (isset($arguments['title'])) {
			$arguments['title'] = BoardBlueprint::title($arguments['title'], 'title');
		}
		if (isset($arguments['color'])) {
			$arguments['color'] = BoardBlueprint::color($arguments['color']);
		}
		return $arguments;
	}

	/** @param array<string,mixed> $board Native board. @param array<string,mixed> $args Requested fields.
	 * @return array{array<string,string>,array<string,string>} Before and after metadata. */
	private static function boardFields(array $board, array $args): array {
		$requested = array_intersect_key($args, ['title' => true, 'color' => true]);
		if ($requested === []) {
			throw new ToolFailure(Translator::t('Provide a title or color for the Deck board.'));
		}
		$before = array_intersect_key($board, ['title' => true, 'color' => true]);
		return [$before, array_replace($before, $requested)];
	}

	/** @param list<array<string,mixed>> $lists Live lists. @param array<string,mixed> $args Requested list and title.
	 * @return array{array<string,mixed>,array<string,mixed>} List metadata for this rename. */
	private static function listTitle(array $lists, array $args): array {
		$list = array_column($lists, null, 'id')[$args['stack_id']] ?? null;
		if ($list === null) {
			ManagedBoard::refuse();
		}
		$before = ['id' => $list['id'], 'title' => $list['title']];
		return [$before, array_replace($before, ['title' => $args['title']])];
	}

	/** @param list<array<string,mixed>> $lists Live ordered lists. @param list<int> $ids Complete desired permutation.
	 * @return array{list<array<string,mixed>>,list<array<string,mixed>>} Current and desired list order. */
	private static function order(array $lists, array $ids): array {
		$byId = array_column($lists, null, 'id');
		if (count($ids) !== count($byId) || count(array_unique($ids)) !== count($ids) || array_diff($ids, array_keys($byId)) !== []) {
			throw new ToolFailure(Translator::t('Send each current Deck list ID exactly once. Read the board again and prepare a new order.'));
		}
		$describe = static fn (array $list): array => ['id' => $list['id'], 'title' => $list['title']];
		return [array_map($describe, $lists), array_map(static fn (int $id): array => $describe($byId[$id]), $ids)];
	}
}
