<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages;
use OCP\Files\Folder;

/** Reports only observable presence after one failed native move; never changes either path. */
final class CrossStorageOutcome {
	/** @param Folder $root actor root @param string $from original relative source @param string $to relative destination @param MoveGuards $guards visibility checks @param string|null $reason client-safe failure reason @return array<string,mixed> honest partial-state receipt */
	public static function failed(Folder $root, string $from, string $to, MoveGuards $guards, ?string $reason = null): array {
		$guards->assertPathsVisible($root, [$from, $to]);
		return [
			'success' => false,
			'crossStorage' => true,
			'from' => $from,
			'to' => $to,
			'sourcePresent' => self::present($root, $from),
			'destinationPresent' => self::present($root, $to),
			'destinationComplete' => null,
			'message' => CrossStorageMessages::failed(),
			'reason' => $reason ?? \OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages::moveFailed(),
		];
	}

	/** @param \Throwable $failure native exception @return string client-safe native refusal or the established generic move failure */
	public static function reason(\Throwable $failure): string {
		try {
			\OCA\Mcp\Platform\FileAccess\NodeAccess::run(static fn () => throw $failure);
		} catch (\OCA\Mcp\Mcp\Tools\Results\ToolFailure $safe) {
			return $safe->getMessage();
		} catch (\Throwable) {
			return \OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages::moveFailed();
		}
	}

	/** @param Folder $root actor root @param string $path relative path @return bool|null presence, or unknown on read failure */
	private static function present(Folder $root, string $path): ?bool {
		try {
			return $root->nodeExists(ltrim($path, '/'));
		} catch (\Throwable) {
			return null;
		}
	}
}
