<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Review;

use InvalidArgumentException;
use OCP\IAppConfig;

/**
 * Notices the administrator must review once, shown on the admin page until dismissed: one notice per id, each a
 * list of structured entries its own presenter turns into translated lines (Settings\Review). An upgrade that changes
 * what a stored policy means appends its entries here, so nothing it grants or takes away is silent.
 *
 * Stored as one lazy JSON app value per notice. Only the first MAX_ITEMS entries are kept; total counts them all.
 */
final class ReviewNoticeStore {
	/** App config key prefix of a notice. */
	public const PREFIX = 'review_notice_';
	/** Entries kept per notice; the rest are counted in total. */
	public const MAX_ITEMS = 500;
	/** App id of every stored value. */
	private const APP = 'mcp';

	/** @param IAppConfig $appConfig official app config */
	public function __construct(private IAppConfig $appConfig) {}

	/**
	 * Appends entries to a notice, creating it, or reopening it after a dismissal.
	 *
	 * @param string $id notice id, lowercase letters, digits and '_'
	 * @param list<array<string, mixed>> $items structured entries, JSON-encodable
	 * @return void
	 * @throws InvalidArgumentException for an invalid id
	 */
	public function append(string $id, array $items): void {
		if ($items === []) {
			return;
		}
		$notice = $this->get($id) ?? ['items' => [], 'total' => 0];
		$room = max(0, self::MAX_ITEMS - count($notice['items']));
		$notice['items'] = [...$notice['items'], ...array_slice(array_values($items), 0, $room)];
		$notice['total'] += count($items);
		$this->appConfig->setValueString(self::APP, self::key($id), json_encode($notice, JSON_THROW_ON_ERROR), lazy: true);
	}

	/**
	 * @param string $id notice id
	 * @return array{items: list<array<string, mixed>>, total: int}|null the notice, or null when there is none (or it is unreadable)
	 * @throws InvalidArgumentException for an invalid id
	 */
	public function get(string $id): ?array {
		$raw = $this->appConfig->getValueString(self::APP, self::key($id), '', lazy: true);
		if ($raw === '') {
			return null;
		}
		$notice = json_decode($raw, true);
		if (!is_array($notice) || !is_array($notice['items'] ?? null) || !array_is_list($notice['items']) || !is_int($notice['total'] ?? null)) {
			return null;
		}
		return ['items' => $notice['items'], 'total' => $notice['total']];
	}

	/**
	 * @param string $id notice id
	 * @return void the notice is gone; dismissing an absent notice changes nothing
	 * @throws InvalidArgumentException for an invalid id
	 */
	public function dismiss(string $id): void {
		$this->appConfig->deleteKey(self::APP, self::key($id));
	}

	/** @throws InvalidArgumentException for an invalid id */
	private static function key(string $id): string {
		if (preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $id) !== 1) {
			throw new InvalidArgumentException('Invalid notice');
		}
		return self::PREFIX . $id;
	}
}
