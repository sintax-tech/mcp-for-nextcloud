<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Writing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\ContentOverwrite;
use OCA\Mcp\Platform\FileAccess\OverwriteRefused;
use OCA\Mcp\Platform\FileAccess\OverwriteUnconfirmed;
use OCP\Files\File;
use OCP\Files\IRootFolder;

/** {@see UnchangedWrite} for the modules that edit their own files without a pre-write copy. */
final class UncopiedOverwrite implements ContentOverwrite {
	/**
	 * @param IRootFolder $roots actor roots
	 * @param UnchangedWrite $writes the write that compares the file under the server's lock
	 */
	public function __construct(private IRootFolder $roots, private UnchangedWrite $writes) {
	}

	/** {@inheritDoc} */
	public function assertLocking(File $file): void {
		$this->writes->assertLocking($file);
	}

	/** {@inheritDoc} */
	public function overwrite(string $userId, File $file, ?array $read, #[\SensitiveParameter] string $content): void {
		$root = $this->roots->getUserFolder($userId);
		$path = $root->getRelativePath($file->getPath());
		if ($path === null) {
			throw new OverwriteRefused(CommonMessages::notFound());
		}
		try {
			$this->writes->assertLocking($file);
			$this->writes->put($root, $path, $file, $read === null ? ExpectedFile::unread($file) : ExpectedFile::measured($file, $read), $content, '');
		} catch (ToolFailure $e) {
			throw new OverwriteRefused($e->getMessage(), 0, $e);
		} catch (UncheckedWrite $e) {
			throw new OverwriteUnconfirmed(EditingMessages::writeUnconfirmed(''), 0, $e);
		}
	}
}
