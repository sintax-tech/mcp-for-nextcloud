<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Creation;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Modules\Deck\Creation\CreateCardHandler;

/** Prepares the same CreateCard confirmation without a write. */
final class CreateCardPreview {
	/** @param \OCA\Mcp\Modules\Deck\DeckExecutionContext $context lazy per-caller collaborators */
	public function __construct(private \OCA\Mcp\Modules\Deck\DeckExecutionContext $context) {
	}

	/**
	 * @param array<string,mixed> $arguments validated arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> unchanged read-only plan
	 */
	public function plan(array $arguments, string $userId): array {
		return $this->context->preview(CreateCardHandler::TOOL, fn (): array => $this->prepare($arguments, $userId), $userId);
	}

	/**
	 * @param array{stackId: int, title: string, description?: string, duedate?: string|null, assignees?: list<string>, labels?: list<string|int>} $arguments
	 * @param string $userId UID of the authenticated caller, also the owner of the card to be created.
	 * @return array<string, mixed>
	 */
	private function prepare(array $arguments, string $userId): array {
		$place = $this->context->place($userId, (int)$arguments['stackId'], display: false);
		$assignees = array_key_exists('assignees', $arguments)
			? $this->context->gateway()->validateAssignees($userId, (int)$arguments['stackId'], \OCA\Mcp\Modules\Deck\Editing\CardInput::assignees($arguments['assignees']))
			: null;
		$labels = \OCA\Mcp\Modules\Deck\Labels\CardLabelPlan::prepare($this->context->gateway(), $arguments, $userId,
			fn (): bool => $this->context->labelsGranted($userId));

		$plan = [
			'action' => CreateCardHandler::TOOL,
			'card' => [
				'title' => \OCA\Mcp\Modules\Deck\Editing\CardInput::requireTitle((string)$arguments['title']),
				'description' => \OCA\Mcp\Modules\Deck\Editing\CardInput::requireDescription((string)($arguments['description'] ?? '')),
				'dueDate' => \OCA\Mcp\Modules\Deck\Editing\CardInput::duedate($arguments['duedate'] ?? null, $this->context->formatter($userId)->timezone()),
				'owner' => $userId,
			] + ($assignees === null ? [] : ['assignees' => $assignees])
				+ ($labels === null ? [] : ['labels' => \OCA\Mcp\Modules\Deck\Labels\CardLabelPlan::shown($labels)]),
			'destination' => ($labels === null ? [] : ['boardId' => $labels['boardId']]) + $place,
			'shared' => $place['shared'] ? [$place] : [],
			'recoverable' => true,
			'message' => \OCA\Mcp\Modules\Deck\Presentation\DeckPlanMessages::planCreate(),
		];
		$plan = array_key_exists('labels', $arguments)
			? (new \OCA\Mcp\Modules\Deck\Labels\LabelCreationPlan($this->context->planState()))->sign(CreateCardHandler::TOOL, $userId, $plan)
			: $plan;
		$plan['destination'] = VisibleText::fields($plan['destination'], ['list', 'board', 'ownerDisplayName']);
		$plan['shared'] = $place['shared'] ? [VisibleText::fields($place, ['list', 'board', 'ownerDisplayName'])] : [];
		if ($labels !== null) {
			$plan['card']['labels'] = array_map(static fn (array $label): array => VisibleText::fields($label, ['title']), $plan['card']['labels']);
		}
		return $plan;
	}
}
