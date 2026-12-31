<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCP\Security\ICrypto;

/** Keeps locators out of the public Activity object fields and binds them to their account and tool. */
final class ActivityReference {
	public const PARAMETER = 'mcp_private_target';

	/** @param ICrypto $crypto Nextcloud's authenticated encryption. */
	public function __construct(private ICrypto $crypto) {}

	/**
	 * @param ActivityTarget $target Validated receipt identity.
	 * @param string $actor Event owner.
	 * @param string $tool Producer.
	 * @return string Sealed internal parameter.
	 */
	public function seal(ActivityTarget $target, string $actor, string $tool): string {
		return $this->crypto->encrypt(json_encode([
			'mcp_activity_v1', $actor, $tool, $target->kind, $target->id, $target->calendar,
		], JSON_THROW_ON_ERROR));
	}

	/**
	 * @param mixed $token Stored internal parameter.
	 * @param string $actor Current event owner.
	 * @param string $tool Stored producer.
	 * @return ActivityTarget|null Usable identity, even across older or unreadable events.
	 */
	public function open(mixed $token, string $actor, string $tool): ?ActivityTarget {
		if (!is_string($token) || $token === '' || strlen($token) > 7000) return null;
		try {
			$fields = json_decode($this->crypto->decrypt($token), true, 4, JSON_THROW_ON_ERROR);
			if (!is_array($fields) || !array_is_list($fields) || count($fields) !== 6
				|| $fields[0] !== 'mcp_activity_v1' || $fields[1] !== $actor || $fields[2] !== $tool) return null;
			return ActivityTarget::of($fields[3], $fields[4], $fields[5]);
		} catch (\Throwable) {
			return null;
		}
	}
}
