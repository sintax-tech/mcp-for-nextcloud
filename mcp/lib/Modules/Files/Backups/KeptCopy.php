<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Backups;

use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\ExpectedFile;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * The pre-write copy a failed write names. The file may have changed between being read and being copied, with the same
 * size and ETag, so the copy is called the original only after its bytes are compared with the ones read. They are
 * compared when a failure asks, outside any lock, and only once.
 */
final class KeptCopy {
	/** @var bool|null the answer of {@see self::holds()}, once asked */
	private ?bool $holds = null;

	/**
	 * @param Folder $root the user's folder
	 * @param string $path user-relative path of the copy, or empty when copies are suspended
	 * @param ExpectedFile $expected the original as it was read
	 */
	public function __construct(private Folder $root, public readonly string $path, private ExpectedFile $expected) {
	}

	/** @return bool whether the copy holds the original; one that cannot be read is not known to. A suspension has none to doubt */
	public function holds(): bool {
		return $this->holds ??= $this->path === '' || $this->compare();
	}

	/** @return string closing sentence of a refusal: where the original is, or that the copy may not be it */
	public function note(): string {
		return EditingMessages::originalKept($this->path, $this->holds());
	}

	/** @return bool the comparison itself */
	private function compare(): bool {
		try {
			$node = $this->root->get(ltrim($this->path, '/'));
			return $node instanceof File && $this->expected->isHeldBy($node);
		} catch (\Throwable) {
			return false;
		}
	}
}
