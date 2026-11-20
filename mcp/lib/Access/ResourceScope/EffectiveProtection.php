<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use OCA\Mcp\Access\Guests\ExternalStorageReading;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCP\Files\Node;
use Throwable;

/**
 * What this connector would do with one node of a user, outside any MCP operation: the Files resource scope, the
 * Guests external-storage rule and the exclusion tags, the same three steps the Files gate applies
 * ({@see FilesAccessGuard}).
 *
 * The gate turns a failure into a refusal, which is right for a tool and wrong for an answer about the node: a failure
 * is not a proven exclusion, and a failed Guests read is not a reachable node. Each step here answers allowed, refused
 * or unknown, and the result is {@see self::EXCLUDED} when any step proves a refusal, {@see self::UNKNOWN} when no step
 * refuses but one could not be read, and {@see self::REACHABLE} only when every step was read and allowed. The answer
 * carries no reason, tag, folder or count. A reachable node is still subject to the grants and the native ACL.
 */
final class EffectiveProtection {
	/** This connector does not reach the node. */
	public const EXCLUDED = 'excluded';
	/** This connector may reach the node, subject to the grants and the native ACL. */
	public const REACHABLE = 'reachable';
	/** Whether this connector reaches the node could not be determined. */
	public const UNKNOWN = 'unknown';

	/** Exclusion reasons of {@see VisibilityGuard::explain()} that prove the node is refused. */
	private const PROVEN = [
		VisibilityGuard::EXPLAINED_TAG_DIRECT,
		VisibilityGuard::EXPLAINED_TAG_FOLDER,
		VisibilityGuard::EXPLAINED_TAG_SHARE_ORIGIN,
		VisibilityGuard::EXPLAINED_BACKUP,
	];

	/** @var array<string, array{0: list<string>|null}|null> scope items per user in this request; null when unreadable */
	private array $items = [];

	/**
	 * @param VisibilityGuard $exclusion the plain exclusion facade, never the Files gate that needs an open operation
	 * @param FilesScope $scope the Files resource scope, read by user
	 * @param ExternalStorageReading $guests the Guests external-storage rule, with a failed read kept apart
	 */
	public function __construct(
		private VisibilityGuard $exclusion,
		private FilesScope $scope,
		private ExternalStorageReading $guests,
	) {
	}

	/**
	 * @param string $userId authenticated user who reaches the node
	 * @param Node $node the node as that user reaches it
	 * @return string {@see self::EXCLUDED}, {@see self::REACHABLE} or {@see self::UNKNOWN}
	 */
	public function of(string $userId, Node $node): string {
		$unknown = false;
		foreach ([
			fn (): ?bool => $this->inScope($userId, $node),
			fn (): ?bool => $this->outsideGuestsLimit($userId, $node),
			fn (): ?bool => $this->notExcluded($node),
		] as $step) {
			$allowed = $step();
			if ($allowed === false) {
				return self::EXCLUDED;
			}
			$unknown = $unknown || $allowed === null;
		}
		return $unknown ? self::UNKNOWN : self::REACHABLE;
	}

	/**
	 * The scope step, with the item comparison of {@see FilesScope::allows()}.
	 *
	 * @param string $userId authenticated user
	 * @param Node $node the node
	 * @return bool|null true inside the scope, false outside it, null when the scope or the chain cannot be read
	 */
	private function inScope(string $userId, Node $node): ?bool {
		if (!array_key_exists($userId, $this->items)) {
			$this->items[$userId] = $this->readItems($userId);
		}
		if ($this->items[$userId] === null) {
			return null;
		}
		[$items] = $this->items[$userId];
		if ($items === null) {
			return true;
		}
		if ($items === []) {
			return false;
		}
		try {
			$candidates = $this->scope->candidates($node);
		} catch (Throwable) {
			return null;
		}
		foreach ($candidates as $id) {
			// Stored ids are canonical decimals; only a byte-equal id matches.
			if (in_array($id, $items, true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $userId authenticated user
	 * @return array{0: list<string>|null}|null the items wrapped (null inside means unrestricted), null when unreadable
	 */
	private function readItems(string $userId): ?array {
		try {
			return [$this->scope->items($userId)];
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * The Guests step: a guest without external storage does not reach a node on external storage.
	 *
	 * @param string $userId authenticated user
	 * @param Node $node the node
	 * @return bool|null true when the rule lets the node through, false when it hides it, null when it cannot be read
	 */
	private function outsideGuestsLimit(string $userId, Node $node): ?bool {
		$hides = $this->guests->hides($userId);
		if ($hides === null) {
			return null;
		}
		if (!$hides) {
			return true;
		}
		try {
			return !str_starts_with((string)$node->getMountPoint()->getMountType(), 'external');
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * The exclusion step. The explanation clears the request caches, so it is asked only for a refused node.
	 *
	 * @param Node $node the node
	 * @return bool|null true when no exclusion applies, false when one is proven, null when it could not be evaluated
	 */
	private function notExcluded(Node $node): ?bool {
		try {
			if (!$this->exclusion->isConfigurationValid()) {
				return null;
			}
			if ($this->exclusion->isVisible($node)) {
				return true;
			}
			return in_array($this->exclusion->explain($node)['reason'], self::PROVEN, true) ? false : null;
		} catch (Throwable) {
			return null;
		}
	}
}
