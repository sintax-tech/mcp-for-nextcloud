<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Editing\ReplaceSource;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Presentation\XlsxEditingMessages;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * The bytes of the workbook an edit changes, read through the same visibility, scope and read ceiling as files_read
 * and files_replace, and only while its ETag is still the one the plan or the write inspected.
 */
final class XlsxSource {
	/**
	 * @param ActorRoot $roots bound actor roots
	 * @param FilesAccessGuard $visibility current scope and exclusion tags
	 * @param ToolTextContent $text the effective file-read ceiling
	 */
	public function __construct(private ActorRoot $roots, private FilesAccessGuard $visibility, private ToolTextContent $text) {
	}

	/**
	 * @param string $userId actor UID
	 * @param string $path normalized actor-relative path, already inspected
	 * @param string $etag ETag the file must still have
	 * @return string the file as stored
	 * @throws ToolFailure when the file is hidden, is not an XLSX, changed, or is over the read ceiling
	 */
	public function read(string $userId, string $path, string $etag): string {
		return NodeAccess::run(function () use ($userId, $path, $etag): string {
			$file = NodeAccess::requireFile(NodeAccess::get($this->roots->get($userId), $path, $this->visibility));
			if (OfficeDocumentText::kind($file->getName(), (string)$file->getMimetype()) !== 'xlsx') {
				throw new ToolFailure(XlsxEditingMessages::notXlsx());
			}
			NodeAccess::checkEtag($file, $etag);
			// Refused on its reported size, before a byte is read: only a file within the editor's own ceiling is held.
			if ((int)$file->getSize() > XlsxWorkbookEdit::MAX_PACKAGE_BYTES) {
				throw new ToolFailure(XlsxEditingMessages::refusal(XlsxRefusal::WORKBOOK_TOO_LARGE, ''));
			}
			// A change after this read is caught by the ETag the replacement checks right before it writes.
			return ReplaceSource::read($file, min($this->text->maxFileBytes(), XlsxWorkbookEdit::MAX_PACKAGE_BYTES));
		});
	}
}
