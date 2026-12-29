<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Platform\Dav\DavResult;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Modules\Contacts\Writing\ContactDav;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * Address books in memory for the effect contract of Contacts: the read port the module reads through and the
 * CardDAV write port it writes through, over the same cards, so a confirmed write is visible to the next read and to
 * the observed state. The ETag of a card is the hash of its text; a write whose If-Match is stale, or a create over
 * an existing card, is refused the way the embedded CardDAV dispatcher refuses a 412. Every write request is logged.
 */
final class MemoryContacts implements ContactStore, ContactDav {
	/** @var list<array{id:int, uri:string, displayName:string, ownerPrincipal:string, readOnly:bool}> address books */
	public array $books = [];
	/** @var array<int, array<string, array{uri:string, etag:string, data:string}>> cards by book id and URI */
	public array $cards = [];
	/** @var list<string> write requests as "<operation> <book>/<card>", in order */
	public array $log = [];
	/** @var list<int> books whose UID index was asked, in order */
	public array $searched = [];
	/** @var (\Closure(string): string)|null what the server does to a new card before storing it */
	public ?\Closure $onStore = null;
	/** @var (\Closure(): void)|null what happens right after a new card is stored; it may throw */
	public ?\Closure $afterStore = null;
	/** @var (\Closure(): void)|null what happens when a replacement reaches the server; it may throw */
	public ?\Closure $onUpdate = null;
	/** @var (\Closure(): void)|null what happens when a removal reaches the server; it may throw */
	public ?\Closure $onDelete = null;
	/** @var (\Closure(int): mixed)|null what happens when a contact of a book is read; it may throw */
	public ?\Closure $onRead = null;

	/**
	 * @param int $id book id
	 * @param string $uri book URI
	 * @param string $name display name
	 * @param string $owner owner principal
	 * @return self this store
	 */
	public function addBook(int $id, string $uri, string $name, string $owner): self {
		$this->books[] = ['id' => $id, 'uri' => $uri, 'displayName' => $name, 'ownerPrincipal' => $owner, 'readOnly' => false];
		$this->cards[$id] ??= [];
		return $this;
	}

	/**
	 * @param int $bookId book id
	 * @param string $uri card URI
	 * @param string $data vCard text
	 * @return string the ETag of the stored card
	 */
	public function plant(int $bookId, string $uri, string $data): string {
		$this->cards[$bookId][$uri] = ['uri' => $uri, 'etag' => '"' . md5($data) . '"', 'data' => $data];
		return $this->cards[$bookId][$uri]['etag'];
	}

	/** {@inheritDoc} */
	public function books(string $principal): array {
		return $this->books;
	}

	/** {@inheritDoc} */
	public function cards(int $bookId): array {
		return array_values($this->cards[$bookId] ?? []);
	}

	/** {@inheritDoc} */
	public function uris(int $bookId): array {
		return array_map(strval(...), array_keys($this->cards[$bookId] ?? []));
	}

	/** {@inheritDoc} */
	public function withUid(int $bookId, string $uid): array {
		$this->searched[] = $bookId;
		$indexed = array_filter($this->cards[$bookId] ?? [], static fn (array $row): bool => preg_match('/^UID:(.*?)\r?$/m', $row['data'], $found) === 1
			&& mb_strcut($found[1], 0, 254) === mb_strcut($uid, 0, 254));
		return array_column($indexed, 'data');
	}

	/** {@inheritDoc} */
	public function card(int $bookId, string $uri): ?array {
		if ($this->onRead !== null) {
			($this->onRead)($bookId);
		}
		return $this->cards[$bookId][$uri] ?? null;
	}

	/** {@inheritDoc} */
	public function put(string $userId, string $bookUri, string $uri, string $vcard): DavResult {
		$this->log[] = 'put ' . $bookUri . '/' . $uri;
		$id = $this->bookId($bookUri);
		if (isset($this->cards[$id][$uri])) {
			throw new ToolFailure(CommonMessages::conflict(), 412);
		}
		$etag = $this->plant($id, $uri, $this->onStore === null ? $vcard : ($this->onStore)($vcard));
		if ($this->afterStore !== null) {
			($this->afterStore)();
		}
		return new DavResult(201, $etag);
	}

	/** {@inheritDoc} */
	public function update(string $userId, string $bookUri, string $uri, string $etag, string $vcard): DavResult {
		$this->log[] = 'update ' . $bookUri . '/' . $uri;
		if ($this->onUpdate !== null) {
			($this->onUpdate)();
		}
		$id = $this->bookId($bookUri);
		if (($this->cards[$id][$uri]['etag'] ?? null) !== $etag) {
			throw new ToolFailure(CommonMessages::conflict(), 412);
		}
		return new DavResult(204, $this->plant($id, $uri, $vcard));
	}

	/** {@inheritDoc} */
	public function delete(string $userId, string $bookUri, string $uri, string $etag): DavResult {
		$this->log[] = 'delete ' . $bookUri . '/' . $uri;
		if ($this->onDelete !== null) {
			($this->onDelete)();
		}
		$id = $this->bookId($bookUri);
		if (($this->cards[$id][$uri]['etag'] ?? null) !== $etag) {
			throw new ToolFailure(CommonMessages::conflict(), 412);
		}
		unset($this->cards[$id][$uri]);
		return new DavResult(204);
	}

	/**
	 * @return array{cards: array<int, array<string, string>>, dav: list<string>} the text of every card by book and
	 *     URI, and the write requests
	 */
	public function state(): array {
		return ['cards' => array_map(static fn (array $rows): array => array_map(static fn (array $row): string => $row['data'], $rows),
			$this->cards), 'dav' => $this->log];
	}

	/**
	 * @param string $bookUri address-book URI
	 * @return int its id
	 * @throws ToolFailure when no such book exists, as the dispatcher answers a 404
	 */
	private function bookId(string $bookUri): int {
		foreach ($this->books as $book) {
			if ($book['uri'] === $bookUri) {
				return $book['id'];
			}
		}
		throw new ToolFailure(CommonMessages::notFound(), 404);
	}
}
