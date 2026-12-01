<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Attaching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Presentation\MailFileMessages;
use OCA\Mcp\Platform\FileAccess\PathGuard;

/** Validates the optional Files paths and explicitly refuses unsupported direct delivery. */
final class MailFileArguments {
	/** Static request validation only. */
	private function __construct() {}
	/**
	 * @param array<string,mixed> $arguments Tool arguments.
	 * @return list<string> Normalized actor-relative paths, never external URLs.
	 */
	public static function paths(array $arguments): array {
		$paths = $arguments['attachments'] ?? [];
		if (!is_array($paths) || !array_is_list($paths) || count($paths) > 20) {
			throw new ArgumentValidationException('Invalid argument: attachments', 'attachments');
		}
		$result = [];
		foreach ($paths as $path) {
			if (!is_string($path) || $path === '' || strlen($path) > 4000 || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
				throw new ArgumentValidationException('Invalid argument: attachments', 'attachments');
			}
			$result[] = PathGuard::normalize($path, 'attachments');
		}
		if (count(array_unique($result)) !== count($result)) {
			throw new ArgumentValidationException('Invalid argument: attachments', 'attachments');
		}
		return $result;
	}
	/** @param array<string,mixed> $arguments Tool arguments. @return void No direct SMTP path accepts a Files attachment. */
	public static function refuseDelivery(array $arguments): void {
		if (self::paths($arguments) !== []) {
			throw new ToolFailure(MailFileMessages::draftOnly());
		}
	}
}
