<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;

/** User-facing refusals and effects of permanent deletion. */
final class DeleteFormMessages {
	public const GUIDE = 'On Forms 5.5.2, forms_delete_form permanently deletes a closed or archived form you own only while it has zero responses and native deletion would remove no Files item, including empty upload folders. It requires forms.delete, confirm and the current plan_state. Shared forms also require confirm_shared. Forms has no trash for forms. Review the questions, comments, shares and public links that will be lost. Move or remove blocking items in Files before requesting a new plan. A form with responses can be archived instead. MCP rechecks the native count immediately before deletion, but Forms does not make this count and deletion atomic with submissions already in progress.';

	/** @return string Owner-only admission refusal. */
	public static function refused(): string {
		return Translator::t('The form is unavailable for deletion.');
	}

	/** @return string Pinned native deletion surface is missing. */
	public static function unavailable(): string {
		return Translator::t('Deleting empty forms requires the supported Forms 5.5.2 API.');
	}

	/** @return string A form open to submissions is out of scope. */
	public static function state(): string {
		return Translator::t('Close or archive the form before deleting it.');
	}

	/** @return string The native count makes deletion ineligible. */
	public static function responses(): string {
		return Translator::t('Forms with responses cannot be deleted through MCP. Archive the form to keep its responses.');
	}

	/** @return string The Files state or locking could not be confirmed. */
	public static function filesUnknown(): string {
		return Translator::t('MCP could not verify that deletion would leave Files items intact. Check the form uploads in Files.');
	}

	/**
	 * @param list<string> $visible Rendered paths already authorized and made inert.
	 * @param bool $undisclosed Some of the blocking item names must stay private.
	 * @return string Refusal with only the names authorized for display.
	 */
	public static function linkedNodes(array $visible, bool $undisclosed): string {
		$lines = [Translator::t('Deletion would remove linked items in Files. Move or remove them in Files or with the appropriate Files tool, then request a new plan.')];
		if ($visible !== []) {
			$lines[] = Translator::t('Items that would be removed: %s', [implode(', ', $visible)]);
			if ($undisclosed) {
				$lines[] = Translator::t('There are additional linked items in Files.');
			}
		}
		return implode(' ', $lines);
	}

	/** @return string The complete impact cannot fit in the preview. */
	public static function limit(): string {
		return Translator::t('The complete deletion impact is too large to verify through MCP. Review the form in Forms.');
	}

	/** @return string Extra confirmation prompt. */
	public static function shared(): string {
		return Translator::t('Confirm the loss of shared access separately before deleting this form.');
	}

	/** @return string Safe incomplete outcome after the one native attempt. */
	public static function uncertain(): string {
		return Translator::t('Forms could not verify the deletion. Check the form in Forms before trying again.');
	}
}
