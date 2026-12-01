<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\PersonalEventPointer;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Db\IdentityKey;
use Throwable;

/** Closed projection vocabulary shared by snapshot validation and one-family dispatch. */
final class FacadeProjection {
	/** No mutable registry, reflection lookup or optional family fallback. */
	private function __construct() {}

	/**
	 * @param string $type Stable opaque administrative projection type.
	 * @return string Exactly one configured provider family.
	 * @throws PolicyUnavailable Unknown projection vocabulary.
	 */
	public static function family(string $type): string {
		return match ($type) {
			'deck.card', 'deck.card.personal' => 'card',
			'personal.uid', 'admin.uid', 'admin.owner_uid' => 'event',
			'occurrence.personal.uid', 'occurrence.admin.uid', 'occurrence.admin.owner_uid' => 'occurrence',
			default => throw new PolicyUnavailable('Item protection projection unavailable'),
		};
	}

	/**
	 * @param array $snapshot Complete validated snapshot, before paging.
	 * @param string $field Either marks (owner) or entries (administrator).
	 * @param string $id Opaque saved rule ID; native content is not consulted for orphan removal.
	 * @return array Exact saved row, with no mutation attempted in another family.
	 * @throws InvalidArgumentException Uniform missing or foreign rule refusal.
	 */
	public static function find(array $snapshot, string $field, string $id): array {
		foreach ($snapshot[$field] as $row) {
			if ($row['id'] === $id) {
				return $row;
			}
		}
		throw new InvalidArgumentException();
	}

	/**
	 * @param array $mark Owner-only projection, with no administrative status or private extra fields.
	 * @param string $family Bound provider family.
	 * @return void
	 * @throws PolicyUnavailable Malformed or family-divergent projection.
	 */
	public static function mark(array $mark, string $family): void {
		$required = ['id', 'kind', 'createdAt'];
		$allowed = match ($family) {
			'card' => [...$required, 'cardId'],
			'event' => [...$required, 'uid', 'pointer'],
			'occurrence' => [...$required, 'uid', 'rid', 'pointer'],
			default => throw new PolicyUnavailable(),
		};
		if (array_diff(array_keys($mark), $allowed) !== [] || ($mark['kind'] ?? null) !== $family) {
			throw new PolicyUnavailable();
		}
		try {
			if ($family === 'card') {
				if (!(new DecimalIdentity())->accepts($mark['cardId'] ?? null)) {
					throw new PolicyUnavailable();
				}
			} else {
				IdentityKey::checked($mark['uid'] ?? '');
				if (!array_key_exists('pointer', $mark) || ($mark['pointer'] !== null && !$mark['pointer'] instanceof PersonalEventPointer)) {
					throw new PolicyUnavailable();
				}
				if ($family === 'occurrence' && (!is_string($mark['rid'] ?? null)
					|| preg_match('/^(date:[0-9]{8}|instant:[0-9]{8}T[0-9]{6}Z)$/D', $mark['rid']) !== 1)) {
					throw new PolicyUnavailable();
				}
			}
		} catch (Throwable) {
			throw new PolicyUnavailable('Item protection projection unavailable');
		}
	}
}
