<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;

/** Sharing notices rendered as inert plan and receipt text. */
final class ShareMessages {
	public const GUIDE = 'With forms.share on Forms 5.5.2, the owner can list, add, update and remove sharing for exact user, group and Team IDs. Use users_search if the account ID is unclear. Every change needs a fresh plan, confirm and confirm_shared. Results exposes other people’s responses and their uploaded files. The list shows whether a public link exists without exposing its address. Existing results_delete and embed permissions are preserved on updates. Instance access is controlled separately and follows administrator policy.';

	/** @return string Uniform share refusal. */
	public static function refused(): string { return Translator::t('Form sharing is unavailable or no longer permitted.'); }

	/** @return string Exact recipient resolution failure. */
	public static function recipient(): string { return Translator::t('The form share recipient could not be verified. Use an exact user, group or Team ID.'); }

	/** @return string Existing recipient conflict. */
	public static function duplicate(): string { return Translator::t('This recipient already has direct access to the form. Use the existing share ID to change permissions.'); }

	/** @return string Preserve an existing results deletion permission. */
	public static function preserve(): string { return Translator::t('Forms requires results access for the existing results deletion permission. Change that permission in Forms before removing results access here.'); }

	/** @return string Administrator rule for instance-wide use. */
	public static function instanceDenied(): string { return Translator::t('The administrator does not allow the requested instance-wide Forms access.'); }

	/** @return string Folder precheck refusal without disclosing the path. */
	public static function uploads(): string { return Translator::t('The upload folder could not be verified for this form share change.'); }

	/** @return string The configured exclusion tag prevents new exposure of the upload folder. */
	public static function uploadExclusion(): string { return Translator::t('Forms cannot share the upload folder through this connector while at least one system tag is configured as “Excluded from MCP access”.'); }

	/** @return string Native spreadsheet side effect of revoking results access. */
	public static function spreadsheet(): string { return Translator::t('Forms may unlink the results spreadsheet stored in the account of the person losing results access.'); }

	/** @return string Reason for an admin policy refusal. */
	public static function policy(string $reason): string {
		return match ($reason) {
			'disabled' => Translator::t('Sharing is turned off on this server.'),
			'account' => Translator::t('Your administrator turned sharing off for your account.'),
			'groups' => Translator::t('Sharing with groups is turned off on this server.'),
			'own_groups' => Translator::t('On this server you can only share with groups you are a member of.'),
			default => Translator::t('On this server you can only share with people who are in one of your groups.'),
		};
	}

	/** @return string Results access side effects. */
	public static function results(): string { return Translator::t('Results access exposes other people’s responses and may create and share the folder containing their uploaded files.'); }

	/** @return string Revocation and alternative access paths. */
	public static function revoke(): string { return Translator::t('Forms may revoke matching access to the upload folder. The recipient may retain access through another share, a group, a Team or instance access.'); }

	/** @return string New share Activity effect. */
	public static function activity(): string { return Translator::t('Forms can notify the recipient in Activity when you add this share.'); }

	/** @return string Visible effect of enabling access for all accounts. */
	public static function everyone(): string { return Translator::t('This can let every signed-in account on the instance respond. Showing it to everyone also adds it to their Forms navigation.'); }

	/** @return string Explanation of the separate confirmation. */
	public static function confirm(): string { return Translator::t('Review the Forms sharing plan and explicitly confirm the audience change with confirm_shared.'); }

	/** @return string Warning when the resulting state cannot be observed conclusively. */
	public static function uncertain(): string { return Translator::t('The Forms sharing change could not be fully verified. Inspect the form and its native shares before trying again.'); }
}
