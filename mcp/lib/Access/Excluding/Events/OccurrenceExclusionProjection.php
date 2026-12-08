<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Administrative metadata of an occurrence rule, never the RID or a personal selection payload. */
final class OccurrenceExclusionProjection {
	/** Static projection only. */
	private function __construct() {}

	/**
	 * @param string $ruleId opaque random ID produced by the existing policy engine
	 * @param OccurrenceExclusionIdentity $identity typed occurrence rule, used only for its policy type
	 * @param int $createdAt rule creation timestamp, never a content timestamp
	 * @return array{id:string,type:string,rules:int,createdAt:int} no actor/owner/UID/RID/native links
	 */
	public static function administrative(string $ruleId, OccurrenceExclusionIdentity $identity, int $createdAt): array {
		$result = EventExclusionProjection::administrative($ruleId, $identity->event, $createdAt);
		$result['type'] = 'occurrence.' . $result['type'];
		return $result;
	}
}
