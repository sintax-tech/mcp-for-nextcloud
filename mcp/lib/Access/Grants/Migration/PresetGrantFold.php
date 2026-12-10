<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/**
 * Keeps existing access when an administrative preset adds operations. Presets are stored as operations, so
 * a group already keeps its exact grants. An individual policy can also record an explicit Deny.
 */
final readonly class PresetGrantFold {
	/**
	 * @param string $notice ID of the admin review notice
	 * @param list<string> $previous Operations the old preset enabled
	 * @param list<string> $added Operations the new preset adds
	 */
	public function __construct(public string $notice, private array $previous, private array $added) {}

	/** @return list<string> Operations needed to recognize old policies and preserve existing grants. */
	public function sources(): array {
		return [...$this->previous, ...$this->added];
	}

	/**
	 * @param string $gid Group ID
	 * @param list<string> $held Explicit group grants
	 * @return list<array{scope:string, subject:string, operations:list<string>}> Policies to review
	 */
	public function group(string $gid, array $held): array {
		if (array_diff($this->previous, $held) !== []) {
			return [];
		}
		return $this->review(GrantFold::GROUP, $gid, array_values(array_diff($this->added, $held)));
	}

	/**
	 * @param string $uid User ID
	 * @param array<string, string|null> $raw Individual choices, with invalid values already interpreted as Deny
	 * @param array<string, bool> $defaults Default grants before the fold
	 * @param list<list<string>> $groups Grants from the user's active, trusted groups before the fold
	 * @return array{values:array<string,string>, changes:list<array{scope:string, subject:string, operations:list<string>}>}
	 */
	public function user(string $uid, array $raw, array $defaults, array $groups): array {
		if ($raw === []) {
			return ['values' => [], 'changes' => []];
		}
		$inherited = array_merge(...$groups);
		$values = [];
		foreach ($this->previous as $operation) {
			$allowed = isset($raw[$operation]) ? $raw[$operation] === '1'
				: (in_array($operation, $inherited, true) || $defaults[$operation]);
			if (!$allowed) {
				return ['values' => [], 'changes' => []];
			}
		}
		foreach ($this->added as $operation) {
			if (!isset($raw[$operation]) && !$defaults[$operation] && !in_array($operation, $inherited, true)) {
				$values[$operation] = '0';
			}
		}
		return ['values' => $values, 'changes' => $this->review(GrantFold::USER, $uid, array_keys($values))];
	}

	/**
	 * @param string $scope Source of the preset
	 * @param string $subject User or group ID
	 * @param list<string> $operations Operations that stayed off in this policy
	 * @return list<array{scope:string, subject:string, operations:list<string>}>
	 */
	private function review(string $scope, string $subject, array $operations): array {
		return $operations === [] ? [] : [['scope' => $scope, 'subject' => $subject, 'operations' => $operations]];
	}
}
