<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

/**
 * Tells a UID anybody could guess or repeat from one that identifies a contact.
 *
 * No single text can be proven random, so only what is trivial is refused; everything else that is not a UUID is said in
 * the plan. A UUID passes the same test first: `00000000-0000-4000-8000-000000000001` has the right shape and is a counter.
 */
final class UidQuality {
	/** Share of the characters, or of the neighbouring pairs, that makes a UID trivial. */
	private const MOSTLY = 0.75;

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param string $uid UID of a card
	 * @return bool whether it is empty, only digits, mostly zeros, or a sequence or repetition of characters
	 */
	public static function trivial(string $uid): bool {
		$characters = preg_replace('/[^a-z0-9]/', '', strtolower(self::body($uid))) ?? '';
		$length = strlen($characters);
		if ($characters === '' || ctype_digit($characters)) {
			// A UID in another script has no such character and is not trivial for that reason.
			return $characters !== '' || preg_match('/\p{L}/u', $uid) !== 1;
		}
		if (substr_count($characters, '0') >= self::MOSTLY * $length) {
			return true;
		}
		$rising = 0;
		$falling = 0;
		for ($i = 1; $i < $length; $i++) {
			$step = ord($characters[$i]) - ord($characters[$i - 1]);
			$rising += $step === 0 || $step === 1 ? 1 : 0;
			$falling += $step === 0 || $step === -1 ? 1 : 0;
		}
		return $length === 1 || max($rising, $falling) >= self::MOSTLY * ($length - 1);
	}

	/**
	 * @param string $uid UID of a card
	 * @return bool whether it is a UUID, plain or as urn:uuid
	 */
	public static function uuid(string $uid): bool {
		return preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', self::body($uid)) === 1;
	}

	/** @return string a new version-4 UUID */
	public static function generate(): string {
		$bytes = random_bytes(16);
		$bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
		$bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);
		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}

	/**
	 * @param string $uid UID of a card
	 * @return string the UID without the prefix of a UUID written as a URN
	 */
	public static function body(string $uid): string {
		return preg_replace('/^urn:uuid:/i', '', trim($uid)) ?? $uid;
	}
}
