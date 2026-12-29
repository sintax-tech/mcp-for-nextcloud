<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

/** The minimum identity of a single surviving item, never a receipt, title or stored URL. */
final readonly class ActivityTarget {
	private const MODULES = [
		'file' => 'files', 'card' => 'deck', 'note' => 'notes', 'event' => 'calendar',
		'form' => 'forms', 'table' => 'tables', 'view' => 'tables', 'application' => 'tables',
	];

	/**
	 * @param string $kind Recognized native target.
	 * @param int|string $id Positive native ID, or an iCalendar UID.
	 * @param string|null $calendar Calendar collection for a UID.
	 */
	private function __construct(public string $kind, public int|string $id, public ?string $calendar) {}

	/** @return string Module whose read permission is required. */
	public function module(): string {
		return self::MODULES[$this->kind];
	}

	/**
	 * @param mixed $kind Native target kind.
	 * @param mixed $id Receipt identity.
	 * @param mixed $calendar Calendar collection when applicable.
	 * @return self|null Validated identity only.
	 */
	public static function of(mixed $kind, mixed $id, mixed $calendar = null): ?self {
		if (!is_string($kind) || !isset(self::MODULES[$kind])) return null;
		if ($kind === 'event') {
			if (!self::bounded($id, 255) || !self::bounded($calendar, 512)) return null;
		} elseif (!is_int($id) || $id <= 0 || $calendar !== null) {
			return null;
		}
		return new self($kind, $id, $calendar);
	}

	/**
	 * @param array{kind:string,id:string,calendar?:string} $mapping Catalog receipt paths (dot-separated).
	 * @param array $receipt Server-produced final receipt.
	 * @return self|null The selected identity, if present.
	 */
	public static function select(array $mapping, array $receipt): ?self {
		return self::of($mapping['kind'], self::field($receipt, $mapping['id']),
			isset($mapping['calendar']) ? self::field($receipt, $mapping['calendar']) : null);
	}

	/**
	 * @param array $definition Catalog with approved receipt paths, or an explicit omission.
	 * @param array $answer Server-produced MCP result.
	 * @return self|null Unique identity of the confirmed effect.
	 */
	public static function fromAnswer(array $definition, array $answer): ?self {
		$mappings = $definition['activityTarget'] ?? false;
		if (!is_array($mappings)) return null;
		$receipt = WriteOutcomeReader::receipt($answer) ?? [];
		if (($receipt['attemptFailed'] ?? false) === true || ($receipt['deleted'] ?? false) === true) return null;
		$selected = null;
		foreach ($mappings as $mapping) {
			$target = self::select($mapping, $receipt);
			if ($target === null) continue;
			if ($selected !== null) return null;
			$selected = $target;
		}
		return $selected;
	}

	/** @return int|string|null Numeric identity or an iCalendar UID in plain identifier form. */
	public function auditId(): int|string|null {
		return is_int($this->id) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._@+\-]{0,254}\z/D', $this->id) === 1 ? $this->id : null;
	}

	/** @param mixed $value Calendar locator. @param int $limit Maximum bytes. @return bool Admitted string. */
	private static function bounded(mixed $value, int $limit): bool {
		return is_string($value) && $value !== '' && strlen($value) <= $limit && preg_match('/[\x00-\x1F\x7F]/', $value) === 0;
	}

	/** @param array $row Receipt. @param string $path Fixed catalog path. @return mixed Exact value or null. */
	private static function field(array $row, string $path): mixed {
		$value = $row;
		foreach (explode('.', $path) as $key) {
			if (!is_array($value)) return null;
			$value = $value[$key] ?? null;
		}
		return $value;
	}
}
