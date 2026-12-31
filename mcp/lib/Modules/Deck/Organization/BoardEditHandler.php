<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Organization;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState, WriteGate};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Deck\Integration\ManagedBoard;
use OCA\Mcp\Modules\Deck\Presentation\BoardEditText;
use Psr\Log\LoggerInterface;

/** Applies the freshly planned edit and reports only verified native state. */
final class BoardEditHandler {
	/** @param ManagedBoard $boards Native mutation and read-back.
	 * @param BoardEditPlan $planner Scoped approval and current state.
	 * @param LoggerInterface $logger Native failure diagnostics by class only. */
	public function __construct(private ManagedBoard $boards, private BoardEditPlan $planner, private LoggerInterface $logger) {}

	/** @param string $tool Exact tool. @param array<string,mixed> $args Approved parameters and confirmation flags.
	 * @param string $actor Authenticated manager. @return array<string,mixed> Plan or observable result. */
	public function execute(string $tool, array $args, string $actor): array {
		$args = BoardEditPlan::normalize($args);
		[$board, $plan] = $this->planner->prepare($tool, $args, $actor);
		if (!WriteGate::confirmed($args)) {
			return WriteGate::envelope(['name' => $tool], $plan);
		}
		PlanState::require($args);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $args)
			|| ($plan['requiresSharedConfirmation'] && ($args['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged($plan);
		}
		$listChange = in_array($tool, [BoardEditPlan::EDIT_LIST, BoardEditPlan::REORDER], true);
		// An interrupted change counts as asked: it may have reached Deck.
		$asked = true;
		try {
			$asked = match ($tool) {
				BoardEditPlan::EDIT_BOARD, BoardEditPlan::ARCHIVE => $this->editBoard($board, $args, $actor),
				BoardEditPlan::EDIT_LIST => $this->editList($board, $args, $actor),
				BoardEditPlan::REORDER => $this->reorder($board, $args['stack_ids'], $actor),
			};
		} catch (\Throwable $error) {
			$this->logger->warning('MCP Deck board edit interrupted: {exception}', ['exception' => $error::class]);
		}
		try {
			$actual = $this->boards->read($actor, $board['id'], $listChange);
			$result = $this->receipt($tool, $args, $board, $actual);
			if (!$asked && $result['confirmed']) {
				$result['changed'] = false;
			}
		} catch (\Throwable) {
			$result = ['confirmed' => false, 'board_id' => $board['id'],
				'message' => Translator::t('Deck could not verify the board change. Read the board before trying again.')];
		}
		return ToolResult::structured(ToolResult::encode($result), $result);
	}

	/** @param array<string,mixed> $board Raw current board. @param array<string,mixed> $args Requested properties.
	 * @param string $actor Current manager. @return bool Whether Deck was asked, which is only when at least one field changes. */
	private function editBoard(array $board, array $args, string $actor): bool {
		$title = $args['title'] ?? $board['title'];
		$color = $args['color'] ?? $board['color'];
		$archived = $args['archived'] ?? $board['archived'];
		if ([$title, $color, $archived] === [$board['title'], $board['color'], $board['archived']]) {
			return false;
		}
		$this->boards->updateBoard($actor, $board['id'], $title, $color, $archived);
		return true;
	}

	/** @param array<string,mixed> $board Raw current board. @param array<string,mixed> $args List and new title.
	 * @param string $actor Current manager. @return bool Whether Deck was asked for the rename, which preserves list position and membership. */
	private function editList(array $board, array $args, string $actor): bool {
		$list = array_column($board['lists'], null, 'id')[$args['stack_id']];
		if ($list['title'] === $args['title']) {
			return false;
		}
		$this->boards->renameList($actor, $board['id'], $list, $args['title']);
		return true;
	}

	/** @param array<string,mixed> $board Approved starting state. @param list<int> $desired Exact target order.
	 * @param string $actor Current manager. @return bool Whether Deck was asked, once for each position that needs moving. */
	private function reorder(array $board, array $desired, string $actor): bool {
		$asked = false;
		$expected = array_column($board['lists'], 'id');
		foreach ($desired as $position => $id) {
			if ($expected[$position] === $id) {
				continue;
			}
			$actual = $this->boards->read($actor, $board['id'], true);
			if ($actual['archived'] || $actual['owner'] !== $board['owner'] || $actual['acls'] !== $board['acls']
				|| array_column($actual['lists'], 'id') !== $expected) {
				throw new \RuntimeException('Deck list order or access changed');
			}
			$asked = true;
			$this->boards->reorder($actor, $id, $position);
			array_splice($expected, (int)array_search($id, $expected, true), 1);
			array_splice($expected, $position, 0, [$id]);
		}
		return $asked;
	}

	/** @param string $tool Tool identity. @param array<string,mixed> $args Requested effect.
	 * @param array<string,mixed> $before Confirmed starting state. @param array<string,mixed> $actual Native read-back.
	 * @return array<string,mixed> Verified receipt. */
	private function receipt(string $tool, array $args, array $before, array $actual): array {
		$lists = $actual['lists'];
		$list = array_column($lists, null, 'id')[$args['stack_id'] ?? 0] ?? null;
		$matched = match ($tool) {
			BoardEditPlan::EDIT_BOARD => $actual['title'] === ($args['title'] ?? $before['title'])
				&& $actual['color'] === ($args['color'] ?? $before['color']) && $actual['archived'] === $before['archived'],
			BoardEditPlan::ARCHIVE => $actual['archived'] === $args['archived']
				&& $actual['title'] === $before['title'] && $actual['color'] === $before['color'],
			BoardEditPlan::EDIT_LIST => $list !== null && $list['title'] === $args['title'],
			BoardEditPlan::REORDER => array_column($lists, 'id') === $args['stack_ids'],
		};
		$partial = $tool === BoardEditPlan::REORDER && !$matched && array_column($lists, 'id') !== array_column($before['lists'], 'id');
		$listReceipt = in_array($tool, [BoardEditPlan::EDIT_LIST, BoardEditPlan::REORDER], true)
			? ['lists' => BoardEditText::lists($lists)] : [];
		return ['confirmed' => $matched, 'partial' => $partial, 'board' => BoardEditText::board($actual)]
			+ $listReceipt + ['untrusted_content' => true, 'message' => match (true) {
				$matched => Translator::t('Deck confirmed the board state.'),
				$partial => Translator::t('The Deck reorder stopped before completion. The receipt shows the current list order.'),
				default => Translator::t('Deck could not verify the board change. Read the board before trying again.'),
			}];
	}
}
