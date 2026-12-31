<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Writing;

use Closure;
use OCP\Util;

/**
 * The last word before Nextcloud overwrites a file: a check that runs in the server's own pre-write signal, where the
 * View already holds the shared lock of the file (View::basicOperation() and View::file_put_contents() of Nextcloud 34
 * and 35). While it is held no other client can write: every writer needs the exclusive lock. So what the check sees is
 * what is overwritten, or the server refuses the write with a lock error. The veto goes through the `run` flag of the
 * signal, which lets the server release its lock.
 */
final class PreWriteCheck {
	/** @var (Closure(): bool)|null the check of the write in progress */
	private ?Closure $check = null;
	/** Path of the write in progress, relative to the user's files folder. */
	private string $path = '';
	/** Whether the signal of this server is already connected; it cannot be disconnected. */
	private bool $connected = false;

	/**
	 * @template T
	 * @param string $path path of the file, relative to the user's files folder
	 * @param Closure(): bool $check answers false to veto the write; it runs under the lock of the file
	 * @param callable(): T $write the native write
	 * @return T what the write returned; a vetoed write may return normally, so the caller keeps the answer of its check
	 */
	public function during(string $path, Closure $check, callable $write): mixed {
		if (!$this->connected) {
			Util::connectHook('OC_Filesystem', 'write', $this, 'beforeWrite');
			$this->connected = true;
		}
		$this->path = trim($path, '/');
		$this->check = $check;
		try {
			return $write();
		} finally {
			$this->check = null;
		}
	}

	/**
	 * Receives the pre-write signal of the server.
	 *
	 * @param array<string, mixed> $signal path and run flag; the flag is a reference, as the server's own listeners use it
	 * @return void
	 */
	public function beforeWrite(array $signal): void {
		if ($this->check === null || trim((string)($signal['path'] ?? ''), '/') !== $this->path) {
			return;
		}
		// Vetoed until the check answers: the server swallows an exception of a listener and would write anyway.
		$run = $signal['run'] ?? true;
		$signal['run'] = false;
		if (($this->check)()) {
			$signal['run'] = $run;
		}
	}
}
