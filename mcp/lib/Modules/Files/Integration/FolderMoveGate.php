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
 * Asks whether the mounts are still the ones of the operation at the two last points where other code runs in a native move.
 *
 * Read in Nextcloud 34.0.4 and 35.0.1: Node::move ends its own hooks with the `\OCP\Files::preWrite` event and calls
 * View::rename, which locks both paths, emits the `rename` signal and resolves both mounts right after it. No listener
 * runs from there to the storage call, so mounts that are right at the end of the signal are the ones that move the folder.
 *
 * Both listeners run last. The one of the event is registered with the lowest priority. Slots of a signal run in the
 * order they were connected, so its own is connected in that event, when nothing but the View is left to run. A signal
 * slot cannot be removed: this one does nothing after {@see self::during()} ends.
 */
final class FolderMoveGate {
	/** Last event of Node::move before it calls the View. */
	private const EVENT = '\OCP\Files::preWrite';

	/** Whether the native move is running. */
	private bool $active = false;
	/** Whether the event found the mounts in place. */
	private bool $entered = false;
	/** Whether the signal found them too. */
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

	/** @return bool whether both points were passed with the mounts in place */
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
		if (!$this->holds() || !Util::connectHook('OC_Filesystem', 'rename', $this, 'beforeMounts')) {
			$this->refused = true;
			throw FolderMoveRefused::unproved();
		}
	}

	/** Slot of the native signal. It cannot throw, because Nextcloud only logs that: the flag stops the move. @param array<string, mixed> $signal paths relative to the filesystem root and a referenced run flag @return void */
	public function beforeMounts(array $signal): void {
		$root = (string)Filesystem::getRoot();
		if (!$this->active || $this->open || $root . ($signal['oldpath'] ?? '') !== $this->from || $root . ($signal['newpath'] ?? '') !== $this->to) {
			return;
		}
		$this->open = $this->holds();
		if (!$this->open) {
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
