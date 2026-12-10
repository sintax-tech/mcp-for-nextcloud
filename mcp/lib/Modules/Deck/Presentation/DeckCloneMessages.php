<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;

/** Description, plan wording, refusals and outcomes of deck_clone_card (#64). */
final class DeckCloneMessages {
	/** Description of deck_clone_card. */
	public const TOOL = 'Copies one Deck card into a list (stack), on the same board or another one, with Deck\'s own clone, '
		. 'and then gives the copy the color of the original. Deck copies the title, the description, the labels (on another board '
		. 'it reuses or creates labels of the same name, which needs manage permission there) and the assignees who can see the copy; '
		. 'it does not copy the due or start date, attachments, comments, dependencies or the done and archived state. The copy keeps '
		. 'the owner of the original card. The original is never changed. Without stackId the copy goes to the list of the original. '
		. 'These are two writes without rollback: the receipt, read back from Deck, says what the copy really has and what was missed.';

	/** Description of the destination list parameter. */
	public const PARAM_TARGET_STACK = 'Destination list (stack) id; the list of the original card when omitted.';

	/** Static messages only. */
	private function __construct() {
	}

	/** @return string the plan sentence */
	public static function plan(): string {
		return Translator::t('Nothing was changed. After your approval Deck copies the card below into the destination list, and the copy then gets the color of the original.');
	}

	/** @return string the plan sentence when the original has no color: a single write */
	public static function planWithoutColor(): string {
		return Translator::t('Nothing was changed. After your approval Deck copies the card below into the destination list.');
	}

	/** @return string the no-rollback warning */
	public static function noRollback(): string {
		return Translator::t('These are two writes without rollback: if the color cannot be set, the copy stays without it.');
	}

	/** @return string what Deck does not copy */
	public static function notCopied(): string {
		return Translator::t('Not copied: due date, start date, attachments, comments, dependencies, done and archived state.');
	}

	/**
	 * @param string $owner display name of the owner of the original
	 * @return string the owner warning
	 */
	public static function foreignOwner(string $owner): string {
		return Translator::t('The copy keeps the owner of the original card: %s, not you.', [$owner]);
	}

	/** @return string warning when Deck may not copy labels onto another board */
	public static function labelsNeedManage(): string {
		return Translator::t('You cannot manage the destination board, so Deck copies none of the labels there.');
	}

	/** @return string refusal when the original carries labels and the labels permission is missing */
	public static function labelsNeedGrant(): string {
		return Translator::t('This card has labels, and copying them requires the deck.labels permission of this app. Ask an administrator.');
	}

	/** @return string refusal when the original has a color and the edit permission is missing */
	public static function colorNeedsGrant(): string {
		return Translator::t('This card has a color, and setting it on the copy requires the deck.edit permission of this app. Ask an administrator.');
	}

	/** @return string warning when the color step failed */
	public static function clonedWithoutColor(): string {
		return Translator::t('The card was cloned without the color: setting it failed. The copy exists; it was not tried again and nothing was deleted.');
	}

	/**
	 * @param int $id the copy
	 * @return string answer when the copy exists but could not be read back
	 */
	public static function clonedUnconfirmed(int $id): string {
		return Translator::t('The card was cloned (id %s), but the result could not be confirmed. Check the card before trying again; it was not tried again.', [(string)$id]);
	}

	/** @return string warning when the color of the copy could not be read back */
	public static function colorUnconfirmed(): string {
		return Translator::t('Setting the color of the copy could not be confirmed. Check the card before trying again; it was not tried again.');
	}

	/** @return string warning when labels of the original are missing on the copy */
	public static function labelsMissing(): string {
		return Translator::t('Deck did not copy every label of the original; see missingLabels.');
	}

	/** @return string warning when assignees of the original are missing on the copy */
	public static function assigneesMissing(): string {
		return Translator::t('Deck did not copy every assignee of the original (only people who can see the copy are kept); see missingAssignees.');
	}
}
