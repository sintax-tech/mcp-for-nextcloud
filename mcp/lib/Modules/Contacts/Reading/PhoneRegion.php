<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Reading;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IPhoneNumberUtil;

/** Which country a phone number without a country code belongs to: the one of the call, of the user's locale, or of the server. */
final class PhoneRegion {
	/**
	 * @param IPhoneNumberUtil $phones native phone number service, which knows the valid regions
	 * @param IUserConfig $userConfig the locale the user chose in the personal settings
	 * @param IConfig $config the default phone region of the server
	 */
	public function __construct(private IPhoneNumberUtil $phones, private IUserConfig $userConfig, private IConfig $config) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param string|null $requested region sent by the call
	 * @return array{code:string, source:string}|null the ISO code and where it came from (argument, profile or server), or null when none is known
	 * @throws ToolFailure when the region of the call has no phone numbers
	 */
	public function resolve(string $userId, ?string $requested): ?array {
		if ($requested !== null) {
			return $this->region($requested, 'argument') ?? throw new ToolFailure(Translator::t(
				'The region “%s” is unknown. Use the two-letter ISO code of a country, such as BR or DE.', [VisibleText::markControls($requested)]));
		}
		// Only a locale the user chose: the one derived from the language says nothing about the country (de_DE is formal German).
		$locale = $this->userConfig->getValueString($userId, 'core', 'locale');
		$country = preg_match('/_([A-Z]{2})(?:_|$)/D', $locale, $found) === 1 ? $found[1] : '';
		return $this->region($country, 'profile') ?? $this->region($this->config->getSystemValueString('default_phone_region', ''), 'server');
	}

	/**
	 * @param string $code candidate ISO code
	 * @param string $source where it came from
	 * @return array{code:string, source:string}|null the region, or null when no phone number belongs to that code
	 */
	private function region(string $code, string $source): ?array {
		$code = strtoupper($code);
		return $code !== '' && $this->phones->getCountryCodeForRegion($code) !== null ? compact('code', 'source') : null;
	}
}
