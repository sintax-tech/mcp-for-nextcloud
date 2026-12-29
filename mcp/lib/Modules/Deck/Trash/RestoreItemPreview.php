<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trash;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Deck\Integration\{DeckErrors, DeckServiceContext, DeckTrash, TrashRetention, TrashTarget};
use OCA\Mcp\Modules\Deck\Presentation\{DeckRefusalMessages, DeckTrashText};
use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Platform\Time\UserTimezone;
use Throwable;

/** Builds a read-only signed restore plan from the current Deck item. */
final class RestoreItemPreview {
	/**
	 * @param DeckTrash $trash Scoped native lookup.
	 * @param TrashRetention $retention Deck retention and server clock.
	 * @param DeckServiceContext $services Display names of authorized board owners.
	 * @param PlanState $signatures Signer for the exact approved item and retention state.
	 * @param UserTimezone $timezones Display timezone for the acting account.
	 */
	public function __construct(private DeckTrash $trash, private TrashRetention $retention,
		private DeckServiceContext $services, private PlanState $signatures, private UserTimezone $timezones) {}

	/**
	 * @param array<string,mixed> $arguments Validated item identity.
	 * @param string $actor Authenticated caller.
	 * @return array<string,mixed> Read-only restore plan.
	 */
	public function preview(array $arguments, string $actor): array {
		return $this->prepare($arguments, $actor)[1];
	}

	/** @param array<string,mixed> $arguments Validated target.
	 * @param string $actor Authenticated caller.
	 * @return array{TrashTarget,array<string,mixed>} Authorized native target and signed current plan. */
	public function prepare(array $arguments, string $actor): array {
		try {
			$target = $this->trash->target($actor, $arguments['type'], $arguments['id']);
			$deletedAt = (int)$target->item->getDeletedAt();
			$seconds = $this->retention->seconds();
			$window = $this->retention->window($deletedAt, $seconds);
			$owner = (string)$target->board->getOwner();
			$parentDeleted = (int)$target->parent?->getDeletedAt();
			if ($parentDeleted > 0) {
				$parent = TrashTarget::identity($target->parent);
				$message = DeckTrashText::restoreListFirst($parent['title'], $parent['id']);
				$parentWindow = $this->retention->window($parentDeleted, $seconds);
				if ($parentWindow['expired']) {
					$message .= ' ' . DeckTrashText::deadline($parentWindow['restore_until'], $this->timezones->forUser($actor), true);
				}
				throw new ToolFailure($message);
			}
			if ($target->onArchivedBoard()) {
				throw new ToolFailure(DeckRefusalMessages::errorNotAllowed());
			}
			$plan = [
				'action' => RestoreItemHandler::TOOL, 'item' => TrashTarget::identity($target->item),
				'board' => TrashTarget::identity($target->board) + [
					'owner' => $owner, 'owner_name' => VisibleText::markControls($this->services->displayName($owner)),
					'shared' => $owner !== $actor,
				],
				'timezone' => $this->timezones->forUser($actor)->getName(), 'requiresSharedConfirmation' => $owner !== $actor,
				'untrusted_content' => true,
			] + $window;
			$plan[PlanState::ARGUMENT] = $this->signatures->of(RestoreItemHandler::TOOL, $actor, [$target->state(), $seconds, $window['expired']]);
			return [$target, $plan];
		} catch (ToolFailure|PolicyUnavailable $error) {
			throw $error;
		} catch (Throwable $error) {
			throw new ToolFailure(DeckErrors::messageFor($error));
		}
	}
}
