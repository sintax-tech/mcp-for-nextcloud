<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trash;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState, WriteGate};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Deck\Integration\DeckTrash;
use Psr\Log\LoggerInterface;
use Throwable;

/** Prepares and applies an explicitly approved native restore of the same Deck item. */
final class RestoreItemHandler {
	public const TOOL = 'deck_restore_item';

	/**
	 * @param DeckTrash $trash Scoped native restore and read-back.
	 * @param RestoreItemPreview $planner Current item and confirmation state.
	 * @param LoggerInterface $logger Records native failures by class.
	 */
	public function __construct(private DeckTrash $trash, private RestoreItemPreview $planner, private LoggerInterface $logger) {}

	/** @param array<string,mixed> $arguments Validated parameters and approval.
	 * @param string $actor Authenticated caller.
	 * @return array<string,mixed> Native result or confirmation plan. */
	public function execute(array $arguments, string $actor): array {
		[$target, $plan] = $this->planner->prepare($arguments, $actor);
		if (!WriteGate::confirmed($arguments)) {
			return WriteGate::envelope(['name' => self::TOOL], $plan);
		}
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)
			|| ($plan['requiresSharedConfirmation'] && ($arguments['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged($plan);
		}

		try {
			$confirmed = $this->trash->restore($actor, $target);
		} catch (Throwable $error) {
			$this->logger->warning('MCP Deck restore not confirmed: {exception}', ['exception' => $error::class]);
			$confirmed = false;
		}
		$data = [
			'confirmed' => $confirmed, 'item' => $plan['item'], 'board_id' => $plan['board']['id'],
			'deleted_at' => $plan['deleted_at'], 'restore_until' => $plan['restore_until'],
			'message' => $confirmed ? Translator::t('Deck restored the item with its original ID.')
				: Translator::t('Deck did not confirm the restore. Check the item before trying again.'),
			'untrusted_content' => true,
		];
		return ToolResult::structured(ToolResult::encode($data), $data);
	}

}
