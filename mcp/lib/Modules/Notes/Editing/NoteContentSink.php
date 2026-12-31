<?php

/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes\Editing;

use Closure;
use OCA\Mcp\Access\FileTypes\FileWritePolicyUnavailable;
use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Access\FileTypes\FileTypeGuard;
use OCA\Mcp\Platform\FileAccess\ContentOverwrite;
use OCP\Files\File;
use OCA\Mcp\Modules\Notes\Writing\NoteTypeBoundary;

/**
 * Puts note bytes only after a fresh policy snapshot of every basename this edit would leave behind.
 *
 * The preflight that ran earlier is a different boundary. This snapshot is the one next to the write, and it
 * covers the current name and the projected final name together. The rename keeps its own later check.
 */
final class NoteContentSink {
	/**
	 * Receives the policy reader used on the content boundary and the write that compares the note under its lock.
	 *
	 * @param FileTypeGuard|null $types Policy reader. Null skips the check and is not a bypass in production.
	 * @param ContentOverwrite $writes Overwrite refused when the note is no longer the one that was read.
	 * @return void
	 */
	public function __construct(private ?FileTypeGuard $types, private ContentOverwrite $writes) {
	}

	/**
	 * Whole-content write. The snapshot of the whole set is taken inside the closure, immediately before the write.
	 *
	 * @param string $userId Authenticated user.
	 * @param File $note Note that receives the bytes under its current name.
	 * @param string $content Full replacement content already size-checked by the caller.
	 * @param array{sha256: string, size: int}|null $read What the note held when the call resolved it, null when its content may not be read.
	 * @param list<string> $basenames Current name and, when the title changes, the final basename.
	 * @return Closure():void Write to run inside the caller's lock check.
	 * @throws FileTypeDenied When the closure runs and the active policy refuses one of the names.
	 * @throws FileWritePolicyUnavailable When the closure runs and the policy cannot be read.
	 */
	public function whole(string $userId, File $note, string $content, ?array $read, array $basenames): Closure {
		return function () use ($userId, $note, $content, $read, $basenames): void {
			$this->assertSink($basenames);
			$this->writes->overwrite($userId, $note, $read, $content);
		};
	}

	/**
	 * Append or replace. The approved-plan recheck runs first and writes nothing; one new snapshot of the whole
	 * set is the boundary immediately before the write, which compares the note once more under its lock.
	 *
	 * @param string $userId Authenticated user.
	 * @param File $note Note that receives the bytes under its current name.
	 * @param string $content Content already produced from the approved plan.
	 * @param Closure():array{sha256: string, size: int} $recheck Rereads the note, refuses with a new plan when the approval is stale and answers what it read.
	 * @param list<string> $basenames Current name and, when the title changes, the final basename.
	 * @return Closure():void Write to run inside the caller's lock check.
	 * @throws FileTypeDenied When the closure runs and the active policy refuses one of the names.
	 * @throws FileWritePolicyUnavailable When the closure runs and the policy cannot be read.
	 */
	public function partial(string $userId, File $note, string $content, Closure $recheck, array $basenames): Closure {
		return function () use ($userId, $note, $content, $recheck, $basenames): void {
			$read = $recheck();
			$this->assertSink($basenames);
			$this->writes->overwrite($userId, $note, $read, $content);
		};
	}

	/**
	 * Reads the policy once and applies that immutable snapshot to every basename of this content write.
	 *
	 * @param list<string> $basenames Names this write would leave behind. Never paths.
	 * @return void
	 * @throws FileTypeDenied When the active policy refuses one of the names.
	 * @throws FileWritePolicyUnavailable When the policy cannot be read.
	 */
	private function assertSink(array $basenames): void {
		(new NoteTypeBoundary($this->types))->assertProjected($basenames);
	}
}
