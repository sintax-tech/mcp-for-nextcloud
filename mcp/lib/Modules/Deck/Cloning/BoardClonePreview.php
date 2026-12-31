<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Integration\{BoardCloneApi, BoardCloneContents, DeckBoardClone, DeckMemberBoard};
use OCA\Mcp\Modules\Deck\Presentation\BoardCloneText;

/** Prepares an instance-bound plan from current native board data and verified access. */
final class BoardClonePreview {
	/** @param BoardScope $scope Board creation and card protection policy.
	 * @param DeckMemberBoard $boards Authorized Deck board and ACL reader.
	 * @param DeckBoardClone $native Native create policy and result identity.
	 * @param BoardCloneContents $contents Native copy projection.
	 * @param BoardCloneAudience $audience Administrator ACL checks and notice preview.
	 * @param PlanState $signatures Signature for this instance and caller. */
	public function __construct(private BoardScope $scope, private DeckMemberBoard $boards, private DeckBoardClone $native,
		private BoardCloneContents $contents, private BoardCloneAudience $audience, private PlanState $signatures) {}

	/** @param array<string,mixed> $args Validated arguments. @param string $actor Authenticated caller.
	 * @return array{array<string,mixed>,array<string,mixed>} Raw current effects and a display-safe signed plan. */
	public function prepare(array $args, string $actor): array {
		$id = $args['board_id'];
		$this->scope->assertMayCreateBoard($actor);
		$this->native->requireCreation($actor);
		$board = $this->boards->read($actor, $id);
		$identity = $this->native->identity($actor, $id);
		$options = self::options($args);
		$contents = $this->contents->read($actor, $id, $options, $options['with_cards'] ? $this->scope->cards() : null);
		$audience = $this->audience->read($actor, $board['members'], $contents['cards']);
		$state = compact('board', 'identity', 'options', 'contents', 'audience');
		$plan = BoardCloneText::plan($state, $actor);
		$plan[PlanState::ARGUMENT] = $this->signatures->of(BoardCloneApi::TOOL, $actor, $state);
		return [$state, $plan];
	}

	/** @param array<string,mixed> $args Validated arguments. @return array<string,bool> Defaults and dependent options. */
	public static function options(array $args): array {
		$cards = $args['with_cards'] ?? false;
		return ['with_cards' => $cards, 'with_assignments' => $cards && ($args['with_assignments'] ?? false),
			'with_labels' => $cards && ($args['with_labels'] ?? false), 'with_due_date' => $cards && ($args['with_due_date'] ?? false)];
	}
}
