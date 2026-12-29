<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;

/** Public links are credentials that can be returned in authorized Forms responses. */
final class LinkMessages {
	public const GUIDE = 'On Forms 5.5.2 the owner can create or revoke a public response link with forms.link, a reviewed plan, confirm and confirm_shared. Anyone with the address can respond while the form accepts responses. Creation returns the address as a credential. Native editors can see existing addresses and share IDs in forms_read_form and forms_list_forms. The forms_list_shares tool reports whether a public link exists without its address. Revocation keeps responses. Core requirements for public link passwords and expiration do not apply to Forms links, as in the native Forms interface. The form’s own opening date, deadline and response limit still apply. Native Forms logs submission shareHash at Debug level, and the public URL path can appear in the web server or proxy access log, as when using the Forms interface.';

	/** @return string Public-link configuration refusal. */
	public static function disabled(): string { return Translator::t('The administrator does not allow public response links for Forms.'); }

	/** @return string Bearer-link exposure for the plan. */
	public static function audience(): string { return Translator::t('Anyone with this address can respond without a Nextcloud account while the form is accepting responses.'); }

	/** @return string Current form has no configured total response limit. */
	public static function noLimit(): string { return Translator::t('No response limit'); }

	/** @return string Existing responses are preserved by native revocation. */
	public static function revoke(): string { return Translator::t('Revoking this public link keeps responses already received. Other shares and public links are unaffected.'); }

	/** @return string Invitation to confirm the exact audience. */
	public static function confirm(): string { return Translator::t('Review the public response link plan and confirm its shared impact with confirm_shared.'); }

	/** @return string Readback or native call failed without exposing the upstream response. */
	public static function uncertain(): string { return Translator::t('The public link change could not be fully verified. Check existing link IDs in forms_read_form before trying again.'); }

	/** @return string Credential receipt notice. */
	public static function secret(): string { return Translator::t('Treat this address as a credential. Anyone with the address can respond while the form allows it.'); }
}
