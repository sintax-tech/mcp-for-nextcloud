<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/** Strict, lossless occurrence payload for the existing Calendar exclusion envelope; no storage or native I/O. */
final class OccurrenceRuleCodec implements EventRuleCodec {
	/** @return string unique code-registered occurrence family */
	public function family(): string { return 'occurrence'; }

	/**
	 * @param array<string,mixed> $value exact event/rid payload from the shared envelope
	 * @return OccurrenceExclusionIdentity complete typed scope and original RID
	 * @throws InvalidArgumentException on any noncanonical or unknown field, without data-bearing previous exceptions
	 */
	public function decode(array $value): OccurrenceExclusionIdentity {
		try {
			if (!$this->fields($value, ['event', 'rid']) || !is_array($value['event']) || !is_array($value['rid'])
				|| !$this->fields($value['rid'], ['type', 'value']) || !is_string($value['rid']['type']) || !is_string($value['rid']['value'])) {
				throw new InvalidArgumentException();
			}
			$event = (new EventSeriesCodec())->decode($value['event']);
			$rid = match ($value['rid']['type']) {
				'date' => OccurrenceRecurrenceId::date($value['rid']['value']),
				'instant' => $this->instant($value['rid']['value']),
				default => throw new InvalidArgumentException(),
			};
			return new OccurrenceExclusionIdentity($event, $rid);
		} catch (Throwable) {
			throw new InvalidArgumentException('Invalid occurrence rule identity');
		}
	}

	/**
	 * @param EventRuleIdentity $identity occurrence wrapper, never a series identity
	 * @return array{event:array{kind:string,subjectId:?string,uid:string},rid:array{type:string,value:string}} internal persisted fields only
	 * @throws InvalidArgumentException for another rule family
	 */
	public function encode(EventRuleIdentity $identity): array {
		if (!$identity instanceof OccurrenceExclusionIdentity) throw new InvalidArgumentException('Invalid occurrence rule identity');
		return ['event' => (new EventSeriesCodec())->encode($identity->event), 'rid' => ['type' => $identity->rid->type(), 'value' => $identity->rid->value()]];
	}

	/** @param array<mixed> $value input object @param list<string> $expected closed field names @return bool exact field equality */
	private function fields(array $value, array $expected): bool {
		$actual = array_keys($value); sort($actual); sort($expected);
		return $actual === $expected;
	}

	/**
	 * @param string $value canonical basic UTC DATE-TIME; offsets/floating/normalized dates are not accepted in storage
	 * @return OccurrenceRecurrenceId validated exact second
	 * @throws InvalidArgumentException when parsing would lose or normalize identity bytes
	 */
	private function instant(string $value): OccurrenceRecurrenceId {
		if (preg_match('/^[0-9]{8}T[0-9]{6}Z$/D', $value) !== 1) throw new InvalidArgumentException();
		$date = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $value, new DateTimeZone('UTC'));
		$errors = DateTimeImmutable::getLastErrors();
		if ($date === false || $date->format('Ymd\THis\Z') !== $value || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
			throw new InvalidArgumentException();
		}
		return OccurrenceRecurrenceId::instant($date);
	}
}
