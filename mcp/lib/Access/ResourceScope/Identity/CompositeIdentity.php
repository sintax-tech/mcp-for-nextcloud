<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Identity;

use InvalidArgumentException;

/** Typed Mail collection identities: whole accounts or an exact account and native mailbox pair. */
final class CompositeIdentity implements ScopeIdentity {
	/** Canonical prefix of a whole native Mail account. */
	private const ACCOUNT = 'account:';

	/** {@inheritDoc} */
	public function accepts(string $id): bool {
		$parts = explode(':', $id);
		$decimal = new DecimalIdentity();
		return match ($parts[0]) {
			'account' => count($parts) === 2 && $decimal->accepts($parts[1]),
			'mailbox' => count($parts) === 3 && $decimal->accepts($parts[1]) && $decimal->accepts($parts[2]),
			default => false,
		};
	}

	/** {@inheritDoc} */
	public function compare(string $a, string $b): int {
		if (!$this->accepts($a) || !$this->accepts($b)) {
			throw new InvalidArgumentException('Invalid Mail scope identity');
		}
		$left = explode(':', $a);
		$right = explode(':', $b);
		$decimal = new DecimalIdentity();
		return $decimal->compare($left[1], $right[1])
			?: (($left[0] === 'account' ? 0 : 1) <=> ($right[0] === 'account' ? 0 : 1))
			?: $decimal->compare($left[2] ?? '0', $right[2] ?? '0');
	}

	/**
	 * @param string $id positive canonical native account id, without casts or normalization
	 * @return string canonical identity of that whole account
	 * @throws InvalidArgumentException for any noncanonical component
	 */
	public static function account(string $id): string {
		if (!(new DecimalIdentity())->accepts($id)) {
			throw new InvalidArgumentException('Invalid Mail account identity');
		}
		return self::ACCOUNT . $id;
	}
	/**
	 * @param string $accountId positive canonical native account id
	 * @param string $mailboxId positive canonical native mailbox id, unrelated to name or IMAP UID generation
	 * @return string the exact pair; ownership and the real relationship remain native checks
	 * @throws InvalidArgumentException for a noncanonical component
	 */
	public static function mailbox(string $accountId, string $mailboxId): string {
		$decimal = new DecimalIdentity();
		if (!$decimal->accepts($accountId) || !$decimal->accepts($mailboxId)) {
			throw new InvalidArgumentException('Invalid Mail mailbox identity');
		}
		return 'mailbox:' . $accountId . ':' . $mailboxId;
	}

	/** @param string $id Candidate collection identity. @return list<string> The exact folder and its account, or the whole account; malformed identities admit nothing. */
	public static function chain(string $id): array {
		if (!(new self())->accepts($id)) { return []; }
		$parts = explode(':', $id);
		return $parts[0] === 'account' ? [$id] : [$id, self::account($parts[1])];
	}

	/**
	 * @param list<string> $left One independent selection, a union within that predicate.
	 * @param list<string> $right Another independent selection.
	 * @return list<string> Semantic intersection: account intersecting its own exact folder is the folder.
	 */
	public static function intersect(array $left, array $right): array {
		$result = [];
		foreach (array_unique([...$left, ...$right]) as $id) {
			$chain = self::chain($id);
			if (array_intersect($chain, $left) !== [] && array_intersect($chain, $right) !== []) { $result[] = $id; }
		}
		// A whole selected account already includes its own exact children; do not inflate the resolved count.
		$result = array_values(array_filter($result, static function (string $id) use ($result): bool {
			$chain = self::chain($id);
			return count($chain) === 1 || !in_array($chain[1], $result, true);
		}));
		usort($result, (new self())->compare(...));
		return $result;
	}

}
