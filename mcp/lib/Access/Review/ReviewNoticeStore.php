<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Review;

use InvalidArgumentException;
use LogicException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Notices the administrator must review once, shown on the admin page until dismissed: one notice per id, each a
 * list of structured entries its own presenter turns into translated lines (Settings\Review). An upgrade that changes
 * what a stored policy means appends its entries here, so nothing it grants or takes away is silent.
 *
 * Stored as one lazy JSON app value per notice. Only the first MAX_ITEMS entries are kept; total counts them all.
 * Every read-modify-write runs under the policy mutex (PolicyWriter), held until its transaction commits, so two
 * appends, or an append and a dismissal, from different requests never lose an entry.
 */
final class ReviewNoticeStore {
	/** App config key prefix of a notice. */
	public const PREFIX = 'review_notice_';
	/** Entries kept per notice; the rest are counted in total. */
	public const MAX_ITEMS = 500;
	/** App id of every stored value. */
	private const APP = 'mcp';

	/**
	 * @param IAppConfig $appConfig official app config
	 * @param PolicyWriter $writer the policy mutex
	 * @param IDBConnection $db official connection, to tell whether a caller already holds the mutex
	 */
	public function __construct(private IAppConfig $appConfig, private PolicyWriter $writer, private IDBConnection $db) {}

	/**
	 * Appends entries to a notice, creating it, or reopening it after a dismissal, under the policy mutex.
	 *
	 * @param string $id notice id, lowercase letters, digits and '_'
	 * @param list<array<string, mixed>> $items structured entries, JSON-encodable
	 * @return void
	 * @throws InvalidArgumentException for an invalid id
	 * @throws PolicyUnavailable when the mutex or the storage fails; nothing is appended then
	 */
	public function append(string $id, array $items): void {
		self::key($id);
		if ($items !== []) {
			$this->writer->underMutex(fn () => $this->appendHeld($id, $items));
		}
	}

	/**
	 * The same append for a policy command that already holds the mutex (the grant fold of an upgrade).
	 *
	 * @param string $id notice id
	 * @param list<array<string, mixed>> $items structured entries, JSON-encodable
	 * @param int|null $total total entries if the caller capped the retained items
	 * @return void
	 * @throws InvalidArgumentException for an invalid id
	 * @throws LogicException outside a policy transaction
	 */
	public function appendHeld(string $id, array $items, ?int $total = null): void {
		if (!$this->db->inTransaction()) {
			throw new LogicException('Review notices change only under the policy mutex');
		}
		$total ??= count($items);
		if ($total < count($items)) {
			throw new InvalidArgumentException('The notice total cannot be smaller than the retained list');
		}
		if ($total === 0) {
			return;
		}
		$notice = $this->get($id) ?? ['items' => [], 'total' => 0];
		$room = max(0, self::MAX_ITEMS - count($notice['items']));
		$notice['items'] = [...$notice['items'], ...array_slice(array_values($items), 0, $room)];
		$notice['total'] += $total;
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
	 * @throws PolicyUnavailable when the mutex or the storage fails
	 */
	public function dismiss(string $id): void {
		$key = self::key($id);
		$this->writer->underMutex(fn () => $this->appConfig->deleteKey(self::APP, $key));
	}

	/** @throws InvalidArgumentException for an invalid id */
	private static function key(string $id): string {
		if (preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $id) !== 1) {
			throw new InvalidArgumentException('Invalid notice');
		}
		return self::PREFIX . $id;
	}
}
