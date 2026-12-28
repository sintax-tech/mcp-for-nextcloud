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
		$rows = $this->store->cards($book->id);
		$file = '';
		foreach ($rows as $row) {
			$file .= self::card($row);
		}
		$size = strlen($file);
		$limit = $this->limit->bytes();
		if ($size > $limit) {
			throw new ToolFailure(Translator::t('The address book has %1$s contacts and %2$s KiB, and the limit for a file in the answer is %3$s KiB. Nothing was exported. Export it in the Contacts app.',
				[(string)count($rows), (string)ceil($size / 1024), (string)floor($limit / 1024)]));
		}
		return ToolResult::resource('nc://contacts/' . rawurlencode($book->uri) . '.vcf', 'text/vcard', $file, [
			'addressbook' => $book->path,
			'name' => VisibleText::markControls($book->name),
			'contacts' => count($rows),
			'size' => $size,
			'mimeType' => 'text/vcard',
			'sha256' => hash('sha256', $file),
		]);
	}

	/**
	 * @param array{uri:string, etag:string, data:string} $row stored contact
	 * @return string its text as stored, ending in a line break
	 * @throws ToolFailure when it is not bounded as one card, which would damage the contacts around it in the file
	 */
	private static function card(array $row): string {
		$text = trim($row['data'], "\r\n");
		if (preg_match('/\ABEGIN:VCARD\s/i', $text) !== 1 || preg_match('/\nEND:VCARD\s*\z/i', $text) !== 1) {
			throw new ToolFailure(Translator::t('The contact %s is damaged, so the address book was not exported. Correct or delete it in the Contacts app and try again.',
				[VisibleText::markControls($row['uri'])]));
		}
		return $text . "\r\n";
	}
}
