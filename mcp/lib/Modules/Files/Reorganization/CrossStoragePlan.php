<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Modules\Files\Integration\CrossStorageMetadata;
use OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages;
use OCP\Files\Node;

/** Measured metadata and honest recovery information for a cross-storage move. */
final class CrossStoragePlan {
	/** @param CrossStorageMetadata $metadata native metadata reads */
	public function __construct(private readonly CrossStorageMetadata $metadata) {
	}

	/** @param Node $node visible node @param string $actor authenticated actor @param int|null $versions count read through CopyMoveContext::versions @return array<string,mixed> measured counts and favorite */
	public function snapshot(Node $node, string $actor, ?int $versions): array {
		return ['versions' => $versions] + $this->metadata->snapshot($node, $actor);
	}

	/** @param array<string,mixed> $metadata measured source snapshot @return array<string,mixed> cross-storage additions to the existing preview */
	public function preview(array $metadata): array {
		return [
			'crossStorage' => true,
			'recoverable' => false,
			'sourceRemoval' => 'without_trash',
			'metadataBefore' => $metadata,
			'warnings' => [CrossStorageMessages::removal(), CrossStorageMessages::metadata(), CrossStorageMessages::nodeOnly()],
		];
	}
}
