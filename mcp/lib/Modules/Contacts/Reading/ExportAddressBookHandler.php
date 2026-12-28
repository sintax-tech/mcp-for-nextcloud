<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Reading;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Contacts\Locating\ContactAccess;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;
use OCA\Mcp\Platform\Text\VisibleText;

/** Exports every contact of one address book as a single vCard file, whole or not at all. */
final class ExportAddressBookHandler {
	/** Contacts read at a time. One can carry a photo of several megabytes, so few are held before the limit is checked. */
	private const BATCH = 10;

	/**
	 * @param ContactAccess $access address books the user can see
	 * @param ContactStore $store read-only storage port
	 * @param InlineTransferLimit $limit the size limit of a file inside an answer
	 */
	public function __construct(private ContactAccess $access, private ContactStore $store, private InlineTransferLimit $limit) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array{content: list<array<string, mixed>>} how many contacts there are, and the file as an embedded resource
	 * @throws ToolFailure when the book is not visible or is the accounts catalog, a stored contact is damaged, or the file is over the limit
	 */
	public function handle(string $userId, array $arguments): array {
		if ($this->access->isSystemPath($userId, $arguments['addressbook'])) {
			throw new ToolFailure(Translator::t('The accounts catalog cannot be exported. Choose another address book.'));
		}
		$book = $this->access->resolve($userId, $arguments['addressbook']);
		$uris = $this->store->uris($book->id);
		$file = $this->file($book->id, $uris, $this->limit->bytes());
		return ToolResult::resource('nc://contacts/' . rawurlencode($book->uri) . '.vcf', 'text/vcard', $file, [
			'addressbook' => $book->path,
			'name' => VisibleText::markControls($book->name),
			'contacts' => count($uris),
			'size' => strlen($file),
			'mimeType' => 'text/vcard',
			'sha256' => hash('sha256', $file),
		]);
	}

	/**
	 * @param int $bookId address book
	 * @param list<string> $uris its contacts
	 * @param int $limit largest file, in bytes
	 * @return string every contact, one after the other
	 * @throws ToolFailure when the file passes the limit, before the other contacts are read, or a contact is damaged or was removed meanwhile
	 */
	private function file(int $bookId, array $uris, int $limit): string {
		$file = '';
		foreach (array_chunk($uris, self::BATCH) as $batch) {
			$rows = $this->store->some($bookId, $batch);
			if (count($rows) !== count($batch)) {
				throw new ToolFailure(Translator::t('The address book changed while it was read; nothing was exported. Try again.'));
			}
			foreach ($rows as $row) {
				$file .= self::card($row);
				if (strlen($file) > $limit) {
					throw new ToolFailure(Translator::t('The address book has %1$s contacts and passes the limit of %2$s KiB for a file in the answer. Nothing was exported. Export it in the Contacts app.',
						[(string)count($uris), (string)floor($limit / 1024)]));
				}
			}
		}
		return $file;
	}

	/**
	 * @param array{uri:string, etag:string, data:string} $row stored contact
	 * @return string its text as stored, ending in a line break
	 * @throws ToolFailure when it is not bounded as one card, which would change the number of contacts or damage the ones around it
	 */
	private static function card(array $row): string {
		$text = trim($row['data'], "\r\n");
		$lines = preg_replace(['/\r\n?/', '/\n[ \t]/'], ["\n", ''], $text) ?? '';
		if (preg_match('/\ABEGIN:VCARD[ \t]*\n.*\nEND:VCARD[ \t]*\z/is', $lines) !== 1 || preg_match_all('/^(?:BEGIN|END):VCARD[ \t]*$/im', $lines) !== 2) {
			throw new ToolFailure(Translator::t('The contact %s is damaged, so the address book was not exported. Correct or delete it in the Contacts app and try again.',
				[VisibleText::markControls($row['uri'])]));
		}
		return $text . "\r\n";
	}
}
