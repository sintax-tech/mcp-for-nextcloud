<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use Closure;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Util;

/**
 * The file hooks of a new file written straight to its storage, as the WebDAV PUT of Nextcloud 34 and 35 emits them
 * once it skipped the View (apps/dav/lib/Connector/Sabre/File.php, emitPreHooks()/emitPostHooks()).
 *
 * The signals go out on the `OC_Filesystem` emitter with the path relative to the user's files folder. The server's
 * HookConnector turns them into the typed node events (BeforeNodeCreatedEvent, NodeCreatedEvent, NodeWrittenEvent...),
 * so listeners of either kind (activity, versions, search, push) see the file exactly as after an upload. A `create` or
 * `write` listener may veto the write through the `run` flag, before any byte exists.
 *
 * A folder outside a user's files folder has no hook path: the WebDAV PUT emits nothing there, and here only the typed
 * events of the new file are dispatched, so its listeners still hear of it.
 */
final class NativeFileHooks {
	/** Emitter class of the filesystem signals (Filesystem::CLASSNAME). */
	public const EMITTER = 'OC_Filesystem';

	/** @var Closure(string, array<string, mixed>): void */
	private Closure $emit;

	/**
	 * @param IEventDispatcher $events dispatcher of the typed events when the folder has no hook path
	 * @param (Closure(string, array<string, mixed>): void)|null $emit sends one signal; null uses the server's emitter
	 */
	public function __construct(
		private IEventDispatcher $events,
		?Closure $emit = null,
	) {
		$this->emit = $emit ?? static function (string $signal, array $params): void {
			Util::emitHook(self::EMITTER, $signal, $params);
		};
	}

	/**
	 * Announces the new file before it is opened, while only the shared lock is held (listeners read the path).
	 *
	 * @param Folder $folder destination folder
	 * @param string $name basename of the new file
	 * @return bool false when a listener vetoed the write; nothing may be written then
	 */
	public function beforeCreate(Folder $folder, string $name): bool {
		$path = self::hookPath($folder, $name);
		if ($path === null) {
			return true;
		}
		$run = true;
		($this->emit)('create', ['path' => $path, 'run' => &$run]);
		($this->emit)('write', ['path' => $path, 'run' => &$run]);
		return $run;
	}

	/**
	 * Announces the written file, after the cache holds it and the lock went back to shared.
	 *
	 * @param Folder $folder destination folder
	 * @param File $file the new file, read back
	 * @return void
	 */
	public function afterCreate(Folder $folder, File $file): void {
		$path = self::hookPath($folder, $file->getName());
		if ($path === null) {
			$this->events->dispatchTyped(new NodeCreatedEvent($file));
			$this->events->dispatchTyped(new NodeWrittenEvent($file));
			return;
		}
		($this->emit)('post_create', ['path' => $path]);
		($this->emit)('post_write', ['path' => $path]);
	}

	/**
	 * The path the signals carry: relative to the files folder of the user the folder belongs to.
	 *
	 * @param Folder $folder destination folder, whose absolute path is /<user>/files/...
	 * @param string $name basename of the new file
	 * @return string|null the hook path, or null outside a user's files folder
	 */
	private static function hookPath(Folder $folder, string $name): ?string {
		if (preg_match('#^/[^/]+/files(/.*)?$#', (string)$folder->getPath(), $match) !== 1) {
			return null;
		}
		return rtrim($match[1] ?? '', '/') . '/' . $name;
	}
}
