<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;

/** Strict series codec; an occurrence cannot be flattened into this family's identity. */
final class EventSeriesCodec implements EventRuleCodec {
	/** @return string Closed registry family of the entire event/series. */
	public function family(): string { return 'series'; }

	/** @param array<string,mixed> $value Exact kind/subjectId/uid object.
	 * @return EventExclusionIdentity Validated layer and subject, without a native lookup.
	 * @throws InvalidArgumentException For any extra field, unknown type or invalid subject dimension.
	 */
	public function decode(array $value): EventExclusionIdentity {
		$keys = array_keys($value);
		sort($keys);
		if ($keys !== ['kind', 'subjectId', 'uid'] || !is_string($value['kind']) || !is_string($value['uid'])
			|| ($value['subjectId'] !== null && !is_string($value['subjectId']))) {
			throw new InvalidArgumentException('Invalid event series identity');
		}
		return match ($value['kind']) {
			EventExclusionIdentity::PERSONAL => is_string($value['subjectId'])
				? EventExclusionIdentity::personal($value['subjectId'], $value['uid'])
				: throw new InvalidArgumentException('Invalid event series identity'),
			EventExclusionIdentity::ADMIN_GLOBAL => EventExclusionIdentity::administrative('scheduled', $value['uid'], $value['subjectId']),
			EventExclusionIdentity::ADMIN_OWNER => EventExclusionIdentity::administrative('common', $value['uid'], $value['subjectId']),
			default => throw new InvalidArgumentException('Invalid event series identity'),
		};
	}

	/** @param EventRuleIdentity $identity A series identity; wrappers belong to their own codec.
	 * @return array{kind:string,subjectId:?string,uid:string} Exact internal storage fields, not a public response.
	 * @throws InvalidArgumentException When called with another granularity.
	 */
	public function encode(EventRuleIdentity $identity): array {
		if (!$identity instanceof EventExclusionIdentity) { throw new InvalidArgumentException('Invalid event series identity'); }
		return ['kind' => $identity->kind, 'subjectId' => $identity->subjectId, 'uid' => $identity->uid];
	}
}
