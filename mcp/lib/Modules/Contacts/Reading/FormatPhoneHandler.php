<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Reading;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\IPhoneNumberUtil;

/** `contacts_format_phone`: one phone number in E.164, through the native phone number service. Nothing is read from a contact or stored. */
final class FormatPhoneHandler {
	/**
	 * @param IPhoneNumberUtil $phones native phone number service
	 * @param PhoneRegion $regions country of a number without a country code
	 */
	public function __construct(private IPhoneNumberUtil $phones, private PhoneRegion $regions) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array{content:list<array{type:string, text:string}>, isError?:bool} the number, and the region when one was needed
	 * @throws ToolFailure when the region is unknown or missing, or the number is not valid
	 */
	public function handle(string $userId, array $arguments): array {
		$shown = VisibleText::markControls($arguments['phone']);
		$region = $this->regions->resolve($userId, $arguments['region'] ?? null);
		$number = $this->phones->convertToStandardFormat($arguments['phone']);
		if ($number !== null) {
			// The country code is in the number, so no region took part in the answer.
			$region = null;
		} elseif (preg_match('/^[\s(]*[+\x{FF0B}]|^\P{Nd}*$/uD', $arguments['phone']) === 1) {
			// It brings its own country code, or no digit at all: a region would not help.
			throw new ToolFailure(Translator::t('The phone number “%s” is not valid. Check the country code and the number.', [$shown]));
		} elseif ($region === null) {
			throw new ToolFailure(Translator::t('The phone number “%s” has no country code and its region is not known. Send the region, or write the number with + and the country code.', [$shown]));
		} else {
			$number = $this->phones->convertToStandardFormat($arguments['phone'], $region['code']) ?? throw new ToolFailure(Translator::t(
				'The phone number “%1$s” is not valid in the region %2$s. Check the number, or send another region.', [$shown, $region['code']]));
		}
		return ToolResult::json(['phone' => $shown, 'e164' => $number, 'region' => $region['code'] ?? null, 'region_source' => $region['source'] ?? null]);
	}
}
