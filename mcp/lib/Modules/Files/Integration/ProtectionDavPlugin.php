<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use Closure;
use OCA\DAV\Connector\Sabre\Node as FilesNode;
use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCP\App\IAppManager;
use OCP\Files\Node;
use OCP\IUserSession;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Throwable;
use WeakMap;

/**
 * The `mcp-protection` property of a file or folder in the native Files DAV tree: whether this connector reaches the
 * node for the signed-in user, as {@see EffectiveProtection} answers it (`excluded`, `reachable` or `unknown`).
 *
 * It is computed only when a PROPFIND asks for it, only for a Files node (`OCA\DAV\Connector\Sabre\Node`, the class
 * the native FilesPlugin checks) under `files/<session user>` whose Nextcloud node lies in that user's own files, and
 * only while this app is enabled for that user. Anywhere else the property stays unanswered (404 in the propstat):
 * the comments and system-tag trees of the embedded metadata server ({@see AppDavPlugins}), another user's tree and a
 * signed-out request. A late `propFind` listener reserves this Clark name so Sabre `PropertyStorage` cannot fill an
 * ineligible node or overwrite a computed value with an old stored row, and cannot expose it through `allprop`. When
 * an eligible node's protection cannot be built or evaluated, the property answers `unknown` without logging.
 *
 * The property is read-only: {@see self::initialize()} registers it in `Server::$protectedProperties` so any `PROPPATCH`
 * fails with 403 rather than reaching native property storage.
 */
final class ProtectionDavPlugin extends ServerPlugin {
	/** Namespace of the properties of this app. */
	public const NS = 'https://sintax.tech/ns/mcp';
	/** Clark notation of the property. */
	public const PROPERTY = '{' . self::NS . '}mcp-protection';
	/** App id whose enablement for the user is required. */
	private const APP = 'mcp';

	/** @var WeakMap<PropFind, ?string> computed answer (or explicit null) per PROPFIND, cleared after reserve() */
	private WeakMap $decisions;

	/**
	 * @param IUserSession $session the signed-in user of the DAV request
	 * @param IAppManager $apps whether this app is enabled for that user
	 * @param Closure(): EffectiveProtection $protection built only when an eligible node asks for the property
	 */
	public function __construct(
		private IUserSession $session,
		private IAppManager $apps,
		private Closure $protection,
	) {
		$this->decisions = new WeakMap();
	}

	/**
	 * @param Server $server the DAV server this plugin joins
	 * @return void
	 */
	public function initialize(Server $server): void {
		$server->xml->namespaceMap[self::NS] = 'mcp';
		$server->protectedProperties[] = self::PROPERTY;
		$server->on('propFind', $this->propFind(...));
		$server->on('propFind', $this->reserve(...), PHP_INT_MAX);
	}

	/** @return string name of this plugin */
	public function getPluginName(): string {
		return 'mcp-protection';
	}

	/**
	 * Answers the property when it was asked for and the node is one the signed-in user reaches in their own files.
	 *
	 * @param PropFind $propFind the PROPFIND of one node
	 * @param INode $node the DAV node
	 * @return void
	 */
	public function propFind(PropFind $propFind, INode $node): void {
		if (!$node instanceof FilesNode) {
			return;
		}
		$propFind->handle(self::PROPERTY, function () use ($propFind, $node): ?string {
			$decision = $this->answer($propFind->getPath(), $node);
			$this->decisions[$propFind] = $decision;
			return $decision;
		});
	}

	/**
	 * Keeps {@see self::PROPERTY} reserved for the MCP calculation after Sabre `PropertyStorage` (priority 130) and any
	 * node property reader (priority 120) have run, without touching any other property on the response.
	 *
	 * @param PropFind $propFind the PROPFIND of one node
	 * @return void
	 */
	public function reserve(PropFind $propFind): void {
		$decision = $this->decisions[$propFind] ?? null;
		unset($this->decisions[$propFind]);
		$status = $propFind->getStatus(self::PROPERTY);
		if ($status === null) {
			return;
		}
		if ($decision === null) {
			if ($status !== 404) {
				$propFind->set(self::PROPERTY, null, 404);
			}
			return;
		}
		if ($status !== 200 || $propFind->get(self::PROPERTY) !== $decision) {
			$propFind->set(self::PROPERTY, $decision, 200);
		}
	}

	/**
	 * Separates eligibility from resolution: a failure before the user and own node are confirmed leaves the property
	 * unanswered; a failure while building or evaluating the protection of an eligible node reports `unknown`.
	 *
	 * @param string $path DAV path of the node, such as `files/alice/Documents`
	 * @param FilesNode $node the Files node
	 * @return string|null the protection, or null to leave the property unanswered
	 */
	private function answer(string $path, FilesNode $node): ?string {
		$target = $this->admit($path, $node);
		if ($target === null) {
			return null;
		}
		[$uid, $files] = $target;
		try {
			return ($this->protection)()->of($uid, $files);
		} catch (Throwable) {
			return EffectiveProtection::UNKNOWN;
		}
	}

	/**
	 * @param string $path DAV path of the node
	 * @param FilesNode $node the Files node
	 * @return array{string, Node}|null the user ID and node when eligible, null for any other request
	 */
	private function admit(string $path, FilesNode $node): ?array {
		try {
			$user = $this->session->getUser();
			if ($user === null || !$this->apps->isEnabledForUser(self::APP, $user)) {
				return null;
			}
			$uid = $user->getUID();
			if ($uid === '' || !self::within('files/' . $uid, $path)) {
				return null;
			}
			$files = $node->getNode();
			if (!self::within('/' . $uid . '/files', $files->getPath())) {
				return null;
			}
			return [$uid, $files];
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * @param string $root a root path, without a trailing slash
	 * @param string $path a path
	 * @return bool whether the path is the root or below it
	 */
	private static function within(string $root, string $path): bool {
		return $path === $root || str_starts_with($path, $root . '/');
	}
}
