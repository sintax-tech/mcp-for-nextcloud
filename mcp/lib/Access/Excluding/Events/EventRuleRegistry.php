<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use stdClass;

/** Code-registered codec set, never class names from a stored document or a permissive fallback family. */
final class EventRuleRegistry {
	/** @var array<string,EventRuleCodec> Validated unique codecs by family. */
	private array $codecs = [];

	/** @return self Complete code-registered Calendar families, with no optional/missing-class fallback. */
	public static function calendar(): self {
		return new self([new OccurrenceRuleCodec()]);
	}

	/** @param list<EventRuleCodec> $extensions Explicit module bindings; series is always registered once.
	 * @throws InvalidArgumentException For an invalid or duplicate code registration.
	 */
	public function __construct(array $extensions = []) {
		if (!array_is_list($extensions)) { throw new InvalidArgumentException('Invalid event codec registry'); }
		foreach ([new EventSeriesCodec(), ...$extensions] as $codec) {
			if (!$codec instanceof EventRuleCodec) { throw new InvalidArgumentException('Invalid event codec registry'); }
			$family = $codec->family();
			if (preg_match('/^[a-z][a-z0-9._-]{0,31}$/D', $family) !== 1 || isset($this->codecs[$family])) {
				throw new InvalidArgumentException('Invalid event codec registry');
			}
			$this->codecs[$family] = $codec;
		}
	}

	/** @param string $family Exact registered family. @param stdClass $value Complete JSON identity object.
	 * @return EventRuleIdentity Complete decoded type, without losing an occurrence RID.
	 * @throws InvalidArgumentException For unknown families or an invalid/lossy codec result.
	 */
	public function decode(string $family, stdClass $value): EventRuleIdentity {
		$codec = $this->codecs[$family] ?? throw new InvalidArgumentException('Unknown event rule family');
		$identity = $codec->decode(json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
		if ($identity->family() !== $family) { throw new InvalidArgumentException('Invalid event rule family'); }
		return $identity;
	}

	/** @param EventRuleIdentity $identity Complete typed rule of a registered family.
	 * @return array<string,mixed> Exact internal identity fields, checked by its own decoder.
	 * @throws InvalidArgumentException For unsupported family or a lossy/noncanonical codec.
	 */
	public function encode(EventRuleIdentity $identity): array {
		$codec = $this->codecs[$identity->family()] ?? throw new InvalidArgumentException('Unknown event rule family');
		$value = $codec->encode($identity);
		if (array_is_list($value) || $codec->decode($value)->key() !== $identity->key()) {
			throw new InvalidArgumentException('Invalid encoded event rule');
		}
		return $value;
	}
}
