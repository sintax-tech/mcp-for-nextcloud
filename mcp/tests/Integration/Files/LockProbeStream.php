<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

/**
 * In-memory read-only stream wrapper that runs a probe callback mid-transfer (between chunks), so an integration
 * test can fire real concurrent HTTP requests while ExclusiveFileCreation holds Nextcloud's native LOCK_EXCLUSIVE.
 */
final class LockProbeStream {
	public const SCHEME = 'mcplockprobe';

	/** @var array<string, array{bytes:string, pos:int, probed:bool, onMidWrite:\Closure}> */
	private static array $streams = [];
	private string $id = '';
	public mixed $context = null;

	/**
	 * @param string $bytes Full payload to stream.
	 * @param \Closure(): void $onMidWrite Callback invoked after the first chunk has been written to storage.
	 * @return resource
	 */
	public static function open(string $bytes, \Closure $onMidWrite) {
		if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
			stream_wrapper_register(self::SCHEME, self::class);
		}
		$id = bin2hex(random_bytes(8));
		self::$streams[$id] = ['bytes' => $bytes, 'pos' => 0, 'probed' => false, 'onMidWrite' => $onMidWrite];
		$handle = fopen(self::SCHEME . '://' . $id, 'rb');
		if (!is_resource($handle)) {
			unset(self::$streams[$id]);
			throw new \RuntimeException('Failed to open lock probe stream.');
		}
		return $handle;
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		$this->id = substr($path, strlen(self::SCHEME . '://'));
		return isset(self::$streams[$this->id]);
	}

	public function stream_read(int $count): string {
		$state = &self::$streams[$this->id];
		if ($state['pos'] > 0 && !$state['probed']) {
			$state['probed'] = true;
			($state['onMidWrite'])();
		}
		$chunk = substr($state['bytes'], $state['pos'], $count);
		$state['pos'] += strlen($chunk);
		return $chunk;
	}

	public function stream_eof(): bool {
		$state = self::$streams[$this->id] ?? null;
		return $state === null || $state['pos'] >= strlen($state['bytes']);
	}

	/** @return array<string, int> */
	public function stream_stat(): array {
		$size = isset(self::$streams[$this->id]) ? strlen(self::$streams[$this->id]['bytes']) : 0;
		return ['size' => $size];
	}

	public function stream_close(): void {
		unset(self::$streams[$this->id]);
	}
}
