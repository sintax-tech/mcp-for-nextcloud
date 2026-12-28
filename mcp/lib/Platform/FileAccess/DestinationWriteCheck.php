<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use Closure;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Util;
use Throwable;

/** Scopes a native veto to the operation's exact source and destination. */
final class DestinationWriteCheck {
	/** @var (Closure(array<string, mixed>): void)|null Active only while the native call runs. */
	private ?Closure $check = null;

	/** @var (Closure(array<string, mixed>): void)|null Read-back while the View still holds its lock. */
	private ?Closure $readBack = null;

	/** @var array<string, true> Signals already connected during this request. */
	private array $connected = [];

	/**
	 * @template T
	 * @param callable(): void $assertFree Checks inside the native lock.
	 * @param callable(): T $write Native operation.
	 * @param (callable(): void)|null $after Optional observation in the native post-write signal.
	 * @return T Result of the checked operation.
	 */
	public function during(string $signal, string $target, ?string $source, callable $assertFree, callable $write, ?callable $after = null): mixed {
		if ($this->check !== null) {
			throw self::unavailable();
		}
		$this->connect($signal, 'beforeWrite');
		if ($after !== null) {
			$this->connect('post_write', 'afterWrite');
		}
		$passed = false;
		$refusal = null;
		$this->check = static function (array $event) use ($target, $source, $assertFree, &$passed, &$refusal): void {
			$path = $source === null ? ($event['path'] ?? null) : ($event['newpath'] ?? null);
			if ($passed || $path !== $target || ($source !== null && ($event['oldpath'] ?? null) !== $source)
				|| !isset($event['run'])) {
				return;
			}
			$run = $event['run'];
			$event['run'] = false;
			if ($refusal !== null) {
				return;
			}
			try {
				$assertFree();
				$passed = true;
				$event['run'] = $run;
			} catch (Throwable $e) {
				// A listener exception may be swallowed by Nextcloud. The flag vetoes and lets the View unlock.
				$refusal = $e instanceof ToolFailure ? $e : self::unavailable();
			}
		};
		$observed = false;
		if ($after !== null) {
			$this->readBack = static function (array $event) use ($target, $after, &$passed, &$observed): void {
				if ($passed && !$observed && ($event['path'] ?? null) === $target) {
					$after();
					$observed = true;
				}
			};
		}
		try {
			$result = $write();
		} catch (Throwable $e) {
			throw $refusal ?? $e;
		} finally {
			$this->check = null;
			$this->readBack = null;
		}
		if (!$passed || $refusal !== null || ($after !== null && !$observed)) {
			throw $refusal ?? self::unavailable();
		}
		return $result;
	}

	/** @param array<string, mixed> $event Native signal with a referenced run flag. */
	public function beforeWrite(array $event): void {
		($this->check)?->__invoke($event);
	}

	/** @param array<string, mixed> $event Native post-write signal. */
	public function afterWrite(array $event): void {
		($this->readBack)?->__invoke($event);
	}

	/** Registers each signal once for this request. */
	private function connect(string $signal, string $method): void {
		if (!isset($this->connected[$signal])) {
			if (!Util::connectHook('OC_Filesystem', $signal, $this, $method)) {
				throw self::unavailable();
			}
			$this->connected[$signal] = true;
		}
	}

	/** @return ToolFailure Safe refusal when the check cannot be established or confirmed. */
	public static function unavailable(): ToolFailure {
		return new ToolFailure(Translator::t('The server could not confirm that the destination was free.'));
	}
}
