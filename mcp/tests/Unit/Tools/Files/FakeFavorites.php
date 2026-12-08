<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use LogicException;
use OCP\ITagManager;
use OCP\ITags;

/**
 * The native per-user favorites of both pins, in memory: ITagManager::load('files', …, user) gives that user's ITags,
 * whose getFavorites() lists the user's favorite file IDs, or false when the store fails ({@see self::$failing}).
 * Only the favorites part of ITags is used by the app; every other method refuses to run.
 */
final class FakeFavorites implements ITagManager, ITags {
	/** @var array<string,list<int>> favorite file IDs per user */
	public array $favorites = [];
	/** @var list<string> users whose favorites cannot be read (getFavorites() answers false) */
	public array $failing = [];
	/** @var list<string> every load, as type:user */
	public array $loads = [];
	/** The user of the ITags the last load returned. */
	private string $user = '';

	/** {@inheritDoc} */
	public function load($type, $defaultTags = [], $includeShared = false, $userId = null) {
		$this->loads[] = $type . ':' . $userId;
		$tags = clone $this;
		$tags->user = (string)$userId;
		return $type === 'files' && $includeShared === false && $userId !== null ? $tags : null;
	}

	/** {@inheritDoc} */
	public function getFavorites() {
		return in_array($this->user, $this->failing, true) ? false : ($this->favorites[$this->user] ?? []);
	}

	/** {@inheritDoc} */
	public function addToFavorites($objid) {
		throw new LogicException('Favorites are read only in this double');
	}

	/** {@inheritDoc} */
	public function removeFromFavorites($objid) {
		throw new LogicException('Favorites are read only in this double');
	}

	/** {@inheritDoc} */
	public function isEmpty(): bool {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function getTag(string $id) {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function getTags(): array {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function getTagsForObjects(array $objIds) {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function getIdsForTag($tag) {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function hasTag(string $name): bool {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function userHasTag(string $name, string $user): bool {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function add(string $name) {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function rename($from, string $to): bool {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function addMultiple($names, bool $sync = false, ?int $id = null): bool {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function purgeObjects(array $ids) {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function tagAs($objid, $tag, ?string $path = null) {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function unTag($objid, $tag, ?string $path = null) {
		throw new LogicException('Not used by the app');
	}

	/** {@inheritDoc} */
	public function delete($names) {
		throw new LogicException('Not used by the app');
	}
}
