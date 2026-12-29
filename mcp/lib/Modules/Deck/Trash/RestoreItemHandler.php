<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trash;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState, WriteGate};
use OCA\Mcp\Mcp\Tools\Results\{ToolResult, ToolFailure};
use OCA\Mcp\Modules\Deck\Integration\{DeckErrors, DeckServiceContext, DeckTrash, TrashRetention, TrashTarget};
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCA\Mcp\Platform\Text\VisibleText;
use Psr\Log\LoggerInterface;
use Throwable;

/** Prepares and applies an explicitly approved native restore of the same Deck item. */
final class RestoreItemHandler {
	public const TOOL = 'deck_restore_item';

	public function __construct(private DeckTrash $trash, private TrashRetention $retention,
		private DeckServiceContext $services, private PlanState $signatures, private LoggerInterface $logger) {}

	/** @param array<string,mixed> $arguments Validated item identity.
	 * @return array<string,mixed> Read-only restore plan. */
	public function preview(array $arguments, string $actor): array {
		return $this->prepare($arguments, $actor)[1];
	}

	/** @param array<string,mixed> $arguments Validated parameters and approval.
	 * @return array<string,mixed> Native result or confirmation plan. */
	public function execute(array $arguments, string $actor): array {
		[$target, $plan] = $this->prepare($arguments, $actor);
		if (!WriteGate::confirmed($arguments)) {
			return WriteGate::envelope(['name' => self::TOOL], $plan);
		}
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments) || !$plan['restorable']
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

	/** @param array<string,mixed> $arguments Validated target.
	 * @return array{TrashTarget,array<string,mixed>} Authorized native target and signed current plan. */
	private function prepare(array $arguments, string $actor): array {
		try {
			$target = $this->trash->target($actor, $arguments['type'], $arguments['id']);
			$deletedAt = (int)$target->item->getDeletedAt();
			$seconds = $this->retention->seconds();
			$window = $this->retention->window($deletedAt, $seconds);
			$owner = (string)$target->board->getOwner();
			$parentDeleted = (int)$target->parent?->getDeletedAt();
			if ($window['expired'] || ($parentDeleted > 0 && $this->retention->window($parentDeleted, $seconds)['expired'])) {
				throw new ToolFailure(Translator::t('The Deck restoration period has expired. The item may already have been permanently deleted.'));
			}
			if ($target->onArchivedBoard()) {
				throw new ToolFailure(DeckRefusalMessages::errorNotAllowed());
			}
			$plan = [
				'action' => self::TOOL, 'item' => TrashTarget::identity($target->item),
				'board' => TrashTarget::identity($target->board) + [
					'owner' => $owner, 'owner_name' => VisibleText::markControls($this->services->displayName($owner)),
					'shared' => $owner !== $actor,
				],
				'restorable' => $parentDeleted === 0, 'requiresSharedConfirmation' => $owner !== $actor,
				'untrusted_content' => true,
			] + $window;
			if ($parentDeleted > 0) {
				$plan['restore_stack_first'] = TrashTarget::identity($target->parent);
				$plan['restore_until'] = gmdate(DATE_ATOM, min($deletedAt, $parentDeleted) + $seconds);
			}
			$plan[PlanState::ARGUMENT] = $this->signatures->of(self::TOOL, $actor, [$target->state(), $seconds]);
			return [$target, $plan];
		} catch (ToolFailure $error) {
			throw $error;
		} catch (Throwable $error) {
			throw new ToolFailure(DeckErrors::messageFor($error));
		}
	}
}
