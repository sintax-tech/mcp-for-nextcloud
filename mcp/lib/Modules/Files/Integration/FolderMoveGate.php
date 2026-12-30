<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OC\Files\Filesystem;
use OCA\Mcp\Modules\Files\Reorganization\FolderMoveRefused;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Node;
use OCP\Util;

/**
 * Asks whether the mounts are still the ones of the operation at the last points where other code runs in a native move.
 *
 * Read in Nextcloud 34.0.4 and 35.0.1: Node::move ends its own hooks with the `\OCP\Files::preWrite` event and calls
 * View::rename, which locks both paths, emits the `rename` signal and resolves both mounts right after it. No listener
 * runs from there to the storage call, so mounts that are right at the end of the signal are the ones that move the folder.
 *
 * A listener can stop `preWrite`, and Node::move goes on without telling anyone. So the gate is in the signal before the
 * native move starts, and vetoes there a move whose event did not come here. Slots of a signal run in the order they were
 * connected: the event, which has the lowest priority, connects a second one to run after any slot connected meanwhile.
 * Only the event and both slots together open the gate, and the wrapper refuses a move that finds it closed.
 *
 * What it protects from is concurrency: other users, clients and requests. It does not protect from another app of the
 * server that changes mounts inside a rename hook of this same process. Such code already has full access to the process,
 * and no check in PHP can hold it back: a listener registered during `preRename` with the same lowest priority runs after
 * the one here and can connect a slot after the last one. Registering later would only move that tie, and a slot connected
 * while the signal is being emitted no longer runs in it. A move that misses the check that way is reported as uncertain.
 *
 * A signal slot cannot be removed: these do nothing after {@see self::during()} ends.
 */
final class FolderMoveGate {
	/** Last event of Node::move before it calls the View. */
	private const EVENT = '\OCP\Files::preWrite';

	/** Whether the native move is running. */
	private bool $active = false;
	/** Whether the event found the mounts in place. */
	private bool $entered = false;
	/** Whether the first slot of the signal found them too, after the event. */
	private bool $checked = false;
	/** Whether the last slot found them as well. */
	private bool $open = false;
	/** Whether the move was stopped here, always before the View locked or changed anything exclusively. */
	private bool $refused = false;

	/**
	 * @param IEventDispatcher $events native events of this request
	 * @param string $from absolute source path
	 * @param string $to absolute destination path
	 * @param \Closure(): bool $placed whether both mounts are the ones of the operation
	 */
	public function __construct(private IEventDispatcher $events, private string $from, private string $to, private \Closure $placed) {
	}

	/**
	 * @template T
	 * @param callable(): T $move the single native move
	 * @return T what the native move returned
	 * @throws FolderMoveRefused before any change, when the mounts are other ones or the server cannot be asked
	 */
	public function during(callable $move): mixed {
		if (!$this->connect('beforeMounts')) {
			throw FolderMoveRefused::unproved();
		}
		$this->active = true;
		$listener = $this->beforeView(...);
		$this->events->addListener(self::EVENT, $listener, PHP_INT_MIN);
		try {
			return $move();
		} catch (\Throwable $failure) {
			// A vetoed signal reaches the caller as a missing permission.
			throw $this->refused ? FolderMoveRefused::unproved() : $failure;
		} finally {
			$this->active = false;
			$this->events->removeListener(self::EVENT, $listener);
		}
	}

	/** @return bool whether every point was passed with the mounts in place */
	public function isOpen(): bool {
		return $this->open;
	}

	/** @param Event $event native event with the node about to be written; without one the gate stays closed @return void @throws FolderMoveRefused which Node::move lets through */
	private function beforeView(Event $event): void {
		$node = method_exists($event, 'getSubject') ? $event->getSubject() : null;
		if ($this->entered || !$node instanceof Node || Filesystem::normalizePath($node->getPath()) !== $this->to) {
			return;
		}
		$this->entered = true;
		if (!$this->holds() || !$this->connect('lastBeforeMounts')) {
			$this->refused = true;
			throw FolderMoveRefused::unproved();
		}
	}

	/** First slot of the native signal, there even when the event was stopped on its way here. @param array<string, mixed> $signal paths relative to the filesystem root and a referenced run flag @return void */
	public function beforeMounts(array $signal): void {
		if ($this->concerns($signal)) {
			$this->checked = $this->entered && $this->holds();
			$this->veto($signal, $this->checked);
		}
	}

	/** Last slot of the native signal. @param array<string, mixed> $signal paths relative to the filesystem root and a referenced run flag @return void */
	public function lastBeforeMounts(array $signal): void {
		if ($this->concerns($signal)) {
			$this->open = $this->checked && !$this->refused && $this->holds();
			$this->veto($signal, $this->open);
		}
	}

	/** @param string $slot method of this class to run last among the slots connected so far @return bool whether the signal has it */
	private function connect(string $slot): bool {
		return Util::connectHook('OC_Filesystem', 'rename', $this, $slot);
	}

	/** @param array<string, mixed> $signal paths of the native signal @return bool whether it is the move of this operation */
	private function concerns(array $signal): bool {
		$root = (string)Filesystem::getRoot();
		return $this->active && $root . ($signal['oldpath'] ?? '') === $this->from && $root . ($signal['newpath'] ?? '') === $this->to;
	}

	/** A slot cannot throw, because Nextcloud only logs that: the flag stops the move. @param array<string, mixed> $signal its run flag is a reference @param bool $passed whether the move may go on @return void */
	private function veto(array $signal, bool $passed): void {
		if (!$passed) {
			$this->refused = true;
			$signal['run'] = false;
		}
	}

	/** @return bool whether the mounts are in place, false when they cannot be read */
	private function holds(): bool {
		try {
			return ($this->placed)();
		} catch (\Throwable) {
			return false;
		}
	}
}
