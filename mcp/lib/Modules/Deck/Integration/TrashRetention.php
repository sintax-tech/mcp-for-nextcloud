<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;

/** Native Deck retention, evaluated against the current server clock. */
final class TrashRetention {
	/** @param DeckServiceContext $services Native configuration port. @param ITimeFactory $clock Server clock. */
	public function __construct(private DeckServiceContext $services, private ITimeFactory $clock) {}

	/** @param int|null $deletedAt Actual deletion timestamp, or null to project a deadline for the plan.
	 * @return array<string,mixed> Retention information for existing delete tools on compatible Deck installs. */
	public function forDelete(?int $deletedAt = null): array {
		try {
			$seconds = $this->seconds();
		} catch (\Throwable) {
			// Older Deck installations can still soft-delete even if the retention API is unavailable.
			return $deletedAt === null ? ['recoverable' => true] : [];
		}
		$window = $this->window($deletedAt ?? $this->now(), $seconds);
		return $deletedAt === null
			? ['recoverable' => true, 'restore_until' => $window['restore_until']]
			: ['recoverable' => !$window['expired']] + $window;
	}

	/** @return int Current retention in seconds. */
	public function seconds(): int {
		$config = $this->services->get(ConfigService::class);
		if (!method_exists($config, 'getTrashRetention')) {
			throw new \RuntimeException('Deck trash retention API is unavailable');
		}
		return $config->getTrashRetention();
	}

	/** @return int Current server timestamp. */
	public function now(): int {
		return $this->clock->getTime();
	}

	/** @param int $deletedAt Native deletion timestamp. @param int $seconds Current native retention.
	 * @return array{deleted_at:string,restore_until:string,expired:bool} Exact deletion and earliest cleanup time in UTC. */
	public function window(int $deletedAt, int $seconds): array {
		$deadline = $deletedAt + $seconds;
		return ['deleted_at' => gmdate(DATE_ATOM, $deletedAt), 'restore_until' => gmdate(DATE_ATOM, $deadline),
			'expired' => $this->now() >= $deadline];
	}
}
