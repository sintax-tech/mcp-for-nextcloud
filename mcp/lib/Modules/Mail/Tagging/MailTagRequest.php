<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tagging;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Presentation\MailTagMessages;

/** Explicit, disjoint additions and removals of existing tag identifiers. */
final readonly class MailTagRequest {
	/** @param list<int> $add Tags to add. @param list<int> $remove Tags to remove. */
	private function __construct(public array $add, public array $remove) {}

	/** @param array<string,mixed> $arguments Validated schema arguments. @return self The normalized request. @throws ArgumentValidationException For empty or contradictory changes. */
	public static function from(array $arguments): self {
		$add = $arguments['add'] ?? [];
		$remove = $arguments['remove'] ?? [];
		foreach ([$add, $remove] as $ids) {
			if (!is_array($ids) || count($ids) > 20 || count(array_unique($ids, SORT_REGULAR)) !== count($ids)) {
				throw new ArgumentValidationException(MailTagMessages::invalid());
			}
			foreach ($ids as $id) {
				if (!is_int($id) || $id < 1) { throw new ArgumentValidationException(MailTagMessages::invalid()); }
			}
		}
		if (($add === [] && $remove === []) || array_intersect($add, $remove) !== []) {
			throw new ArgumentValidationException(MailTagMessages::invalid());
		}
		sort($add, SORT_NUMERIC);
		sort($remove, SORT_NUMERIC);
		return new self($add, $remove);
	}

	/** @param list<int> $before Current identifiers. @return list<int> Requested final identifiers. */
	public function after(array $before): array {
		$out = array_values(array_unique([...array_diff($before, $this->remove), ...$this->add]));
		sort($out, SORT_NUMERIC);
		return $out;
	}
}
