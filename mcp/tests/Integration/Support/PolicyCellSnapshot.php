<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Support;

use OCA\Mcp\Access\Grants\Commands\CellWriter;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;

/**
 * The raw policy cells a test changes, captured before and written back after it: the global service switch and,
 * per user, eligibility, connection and the named grants. A cell that was absent is written back as absent (an
 * inherited value stays inherited), never as a '0'/'1' override: user cells through the same CellWriter the occ
 * commands use, the global switch through IAppConfig, the only public way to remove that key again.
 */
final class PolicyCellSnapshot {
	/**
	 * @param string|null $service raw global switch, null when absent
	 * @param array<string, array<string, string|null>> $cells uid => key => raw value, null when absent
	 */
	private function __construct(private ?string $service, private array $cells) {
	}

	/**
	 * @param list<string> $uids users whose cells the test changes
	 * @param list<array{0:string, 1:string}> $grants module and operation of each grant the test changes
	 * @return self the raw cells as they are now
	 */
	public static function capture(array $uids, array $grants): self {
		$service = Server::get(IAppConfig::class)->hasKey(GrantPolicy::APP, GrantPolicy::SERVICE_KEY)
			? Server::get(IConfig::class)->getAppValue(GrantPolicy::APP, GrantPolicy::SERVICE_KEY)
			: null;
		$keys = [GrantPolicy::ELIGIBLE_KEY, GrantPolicy::CONNECTED_KEY, ...array_map(static fn (array $grant): string => 'grant_' . $grant[0] . '_' . $grant[1], $grants)];
		$cells = [];
		foreach ($uids as $uid) {
			foreach ($keys as $key) {
				$values = Server::get(IConfig::class)->getUserValueForUsers(GrantPolicy::APP, $key, [$uid]);
				$cells[$uid][$key] = array_key_exists($uid, $values) ? (string)$values[$uid] : null;
			}
		}
		return new self($service, $cells);
	}

	/**
	 * Writes every captured cell back as it was: present values raw, absent cells removed.
	 *
	 * @return void
	 */
	public function restore(): void {
		$writer = Server::get(CellWriter::class);
		foreach ($this->cells as $uid => $cells) {
			foreach ($cells as $key => $value) {
				$writer->change($uid, $key, $value);
			}
		}
		if ($this->service !== null) {
			$writer->change(null, GrantPolicy::SERVICE_KEY, $this->service);
		} elseif (Server::get(IAppConfig::class)->hasKey(GrantPolicy::APP, GrantPolicy::SERVICE_KEY)) {
			// CellWriter writes a null global cell as '', so an absent switch is removed through the public API.
			Server::get(IAppConfig::class)->deleteKey(GrantPolicy::APP, GrantPolicy::SERVICE_KEY);
		}
	}
}
