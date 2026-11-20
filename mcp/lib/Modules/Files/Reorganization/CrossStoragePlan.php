<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Modules\Files\Integration\CrossStorageMetadata;
use OCA\Mcp\Modules\Files\Integration\MoveReport;
use OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages;
use OCP\Files\File;
use OCP\Files\Node;
use OCP\IUserManager;

/** Measured metadata and honest recovery information for a cross-storage move. */
final class CrossStoragePlan {
	/** @param CrossStorageMetadata $metadata native metadata reads @param MoveReport $report native versions @param IUserManager $users actor lookup */
	public function __construct(
		private readonly CrossStorageMetadata $metadata,
		private readonly MoveReport $report,
		private readonly IUserManager $users,
	) {
	}

	/** @param Node $node visible node @param string $actor authenticated actor @return array<string,mixed> measured counts and favorite */
	public function snapshot(Node $node, string $actor): array {
		try {
			$user = $this->users->get($actor);
			$versions = $node instanceof File && $user !== null ? $this->report->versions($node, $user) : null;
		} catch (\Throwable) {
			$versions = null;
		}
		return ['versions' => $versions] + $this->metadata->snapshot($node, $actor);
	}

	/** @param Inspection $check admitted move @param string $actor authenticated actor @return array<string,mixed> cross-storage additions to the existing preview */
	public function preview(Inspection $check, string $actor): array {
		return [
			'crossStorage' => true,
			'recoverable' => false,
			'undoSupported' => false,
			'sourceRemoval' => 'without_trash',
			'metadataBefore' => $this->snapshot($check->source, $actor),
			'warnings' => [CrossStorageMessages::removal(), CrossStorageMessages::metadata(), CrossStorageMessages::nodeOnly(), CrossStorageMessages::cannotUndo()],
		];
	}
}
