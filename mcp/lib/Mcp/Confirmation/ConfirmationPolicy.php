<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Platform\FileAccess\PathGuard;

/** A validated, immutable opt-in for one operation in the closed allowlist. */
final readonly class ConfirmationPolicy {
	public const OPERATIONS = ['notifications_send', 'files_create', 'files_mkdir'];
	public const MAX_BYTES = 1048576;

	/** @param list<string> $users @param list<string> $groups @param list<string> $extensions */
	private function __construct(
		public string $operation,
		public array $users,
		public array $groups,
		public string $folder,
		public int $maxBytes,
		public array $extensions,
	) {}

	/**
	 * @param array<string,mixed> $data admin input or persisted policy
	 * @return self validated policy
	 * @throws \InvalidArgumentException on malformed or unsupported policy
	 */
	public static function fromArray(array $data): self {
		$operation = $data['operation'] ?? null;
		if (!in_array($operation, self::OPERATIONS, true)) {
			throw new \InvalidArgumentException('Unsupported operation');
		}
		$users = self::names($data['users'] ?? []);
		$groups = self::names($data['groups'] ?? []);
		if ($users === [] && $groups === []) {
			throw new \InvalidArgumentException('Missing recipients');
		}
		$folder = '';
		$maxBytes = 0;
		$extensions = [];
		if ($operation !== 'notifications_send') {
			$path = $data['folder'] ?? null;
			if (!is_string($path) || strlen($path) > 1024 || ($folder = PathGuard::normalize($path)) === '/') {
				throw new \InvalidArgumentException('Missing non-root folder');
			}
		}
		if ($operation === 'files_create') {
			$maxBytes = $data['maxBytes'] ?? null;
			if (!is_int($maxBytes) || $maxBytes < 1 || $maxBytes > self::MAX_BYTES) {
				throw new \InvalidArgumentException('Invalid limit');
			}
			$extensions = self::names($data['extensions'] ?? []);
			foreach ($extensions as $extension) {
				if (!preg_match('/\A[a-z0-9]{1,16}\z/D', $extension)) {
					throw new \InvalidArgumentException('Invalid extension');
				}
			}
		}
		return new self($operation, $users, $groups, $folder, $maxBytes, $extensions);
	}

	/** @param mixed $value configured list @return list<string> validated identifiers */
	private static function names(mixed $value): array {
		if (!is_array($value) || !array_is_list($value) || count($value) > 32) {
			throw new \InvalidArgumentException('Invalid list');
		}
		foreach ($value as $item) {
			if (!is_string($item) || $item === '' || strlen($item) > 255 || preg_match('/[\x00-\x1f\x7f]/', $item)) {
				throw new \InvalidArgumentException('Invalid list entry');
			}
		}
		return array_values(array_unique($value));
	}

	/** @param string $path normalized destination @param int $bytes inline content length @return bool target match */
	public function covers(string $path, int $bytes): bool {
		return str_starts_with($path, $this->folder . '/')
			&& ($this->operation !== 'files_create' || ($bytes <= $this->maxBytes
				&& ($this->extensions === [] || in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $this->extensions, true))));
	}
}
