<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Modules\Contacts\Moving\CopiedCard;
use OCA\Mcp\Modules\Contacts\Writing\ContactDav;
use Throwable;

/** The one native write of an import and its read-back. */
final class ImportWrite {
	/** HTTP status of a precondition the server found false: the contact there is somebody else's change. */
	private const PRECONDITION_FAILED = 412;

	/**
	 * @param ContactStore $store read-only storage port, for the read-back
	 * @param ContactDav $dav native conditional CardDAV writer
	 * @param CopiedCard $copies comparison of the stored text with the text sent
	 */
	public function __construct(private ContactStore $store, private ContactDav $dav, private CopiedCard $copies) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param AddressBook $book destination address book
	 * @param string $uri object URI of the contact; for a new one, a random one no other contact can have
	 * @param string $text card to store
	 * @param array{uri:string, etag:string, data:string}|null $row contact it replaces, or null for a new one
	 * @return array{0:ImportOutcome, 1:array{uri:string, etag:string, data:string}|null} the outcome and the contact as stored, when it was read
	 * @throws Throwable when the write was refused or certainly changed nothing
	 */
	public function run(string $userId, AddressBook $book, string $uri, string $text, ?array $row): array {
		$failure = null;
		try {
			$row === null ? $this->dav->put($userId, $book->uri, $uri, $text) : $this->dav->update($userId, $book->uri, $uri, $row['etag'], $text);
		} catch (Throwable $error) {
			if ($error instanceof ToolFailure && $error->getCode() === self::PRECONDITION_FAILED) {
				throw $error;
			}
			$failure = $error;
		}
		try {
			$stored = $this->store->card($book->id, $uri);
		} catch (Throwable) {
			return [ImportOutcome::Uncertain, null];
		}
		if ($failure === null) {
			return [match (true) {
				$stored === null => ImportOutcome::Uncertain,
				$this->copies->matches($text, $stored['data']) => ImportOutcome::Imported,
				default => ImportOutcome::StoredDiffers,
			}, $stored];
		}
		// The contact as it was, or still absent, proves that nothing was written. Anything else, even the text sent, does not prove
		// how it got there: a creation the server answered as an update (204) also ends here.
		return ($stored['etag'] ?? null) === ($row['etag'] ?? null) ? throw $failure : [ImportOutcome::Uncertain, null];
	}
}
