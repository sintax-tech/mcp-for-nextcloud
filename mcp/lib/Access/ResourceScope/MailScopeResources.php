<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\CompositeIdentity;
use UnexpectedValueException;

/** Adapts owned accounts and exact cached folders to the existing flat administrative picker. */
final class MailScopeResources implements ScopeResourceSource {
	/** @param NativeMailAccounts $native native accounts, deliberately independent of MCP policy */
	public function __construct(private NativeMailAccounts $native) {}

	/** {@inheritDoc} */
	public function inaccessible(string $uid, string $module, array $ids): array {
		$named = $this->named($uid, $module, $ids);
		return array_values(array_filter($ids, static fn (string $id): bool => !isset($named[$id])));
	}

	/** {@inheritDoc} */
	public function candidates(string $uid, string $module, ?string $parent): array {
		$this->check($module, []);
		if ($parent !== null) {
			throw new InvalidArgumentException('Invalid request');
		}
		return ['items' => array_values($this->rows($uid)), 'parent' => null];
	}

	/** {@inheritDoc} */
	public function named(string $uid, string $module, array $ids): array {
		$this->check($module, $ids);
		return $ids === [] ? [] : array_intersect_key($this->rows($uid), array_fill_keys($ids, true));
	}

	/**
	 * @param string $module requested family
	 * @param list<string> $ids saved canonical identities
	 * @return void
	 * @throws InvalidArgumentException for another family or an invalid collection identity
	 */
	private function check(string $module, array $ids): void {
		if ($module !== 'mail') {
			throw new InvalidArgumentException('Invalid scope module');
		}
		$identity = new CompositeIdentity();
		foreach ($ids as $id) {
			if (!is_string($id) || !$identity->accepts($id)) {
				throw new InvalidArgumentException('Invalid scope resource');
			}
		}
	}

	/**
	 * @param string $uid target native owner
	 * @return array<string, array{id:string, name:string, path:null, excluded:bool}> collection labels by typed id
	 * @throws \Throwable on a native failure, malformed native identity or duplicate id
	 */
	private function rows(string $uid): array {
		$rows = [];
		foreach ($this->native->accounts($uid) as $account) {
			$id = CompositeIdentity::account($account['id']);
			if (isset($rows[$id])) {
				throw new UnexpectedValueException('Ambiguous native Mail account');
			}
			$name = $account['name'] === '' ? $account['email'] : $account['name'] . ' · ' . $account['email'];
			$rows[$id] = ['id' => $id, 'name' => $name, 'path' => null, 'excluded' => false];
			foreach ($this->native->folders($uid, $account['id']) as $folder) {
				if ($folder['accountId'] !== $account['id']) { throw new UnexpectedValueException('Inconsistent native Mail folder parent'); }
				$key = CompositeIdentity::mailbox($folder['accountId'], $folder['id']);
				if (isset($rows[$key])) { throw new UnexpectedValueException('Ambiguous native Mail folder'); }
				$rows[$key] = ['id' => $key, 'name' => $name . ' / ' . $folder['name'], 'path' => null, 'excluded' => false];
			}
		}
		return $rows;
	}
}
