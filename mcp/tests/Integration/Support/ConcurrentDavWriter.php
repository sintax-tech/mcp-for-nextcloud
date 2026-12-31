<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Support;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\{BeforeNodeWrittenEvent, NodeWrittenEvent};
use OCP\Server;

/** Another client that writes over WebDAV at an exact moment of an operation of this process, without timing. */
trait ConcurrentDavWriter {
	/**
	 * Runs work in this process, as an MCP request would, and another client once at a native file event of it.
	 *
	 * @param class-string $event native node event
	 * @param callable(string, int): bool $when whether the event of that node path and size is the moment
	 * @param callable(): void $intruder the other client
	 * @param callable(): void $work the operation under test
	 * @return void
	 */
	private function during(string $event, callable $when, callable $intruder, callable $work): void {
		$fired = false;
		$listener = static function (NodeWrittenEvent|BeforeNodeWrittenEvent $signal) use (&$fired, $when, $intruder): void {
			if (!$fired && $when($signal->getNode()->getPath(), (int)$signal->getNode()->getSize())) {
				$fired = true;
				$intruder();
			}
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener($event, $listener);
		try {
			NativeActorContext::run($this->uid, fn () => Server::get(GrantPolicy::class)->within($this->uid, $work));
		} finally {
			$dispatcher->removeListener($event, $listener);
		}
		self::assertTrue($fired, 'the other client never wrote');
	}

	/**
	 * @param string $path path of the file in the actor's folder, without a leading slash
	 * @param string $bytes content sent by the other client
	 * @return int status of its WebDAV PUT
	 */
	private function davPut(string $path, string $bytes): int {
		return Http::request('PUT', Http::BASE . '/remote.php/dav/files/' . rawurlencode($this->uid) . '/' . $path,
			['Authorization: ' . LoginFactory::basic($this->uid)->authorization(), 'Content-Type: application/octet-stream'], $bytes)['status'];
	}
}
