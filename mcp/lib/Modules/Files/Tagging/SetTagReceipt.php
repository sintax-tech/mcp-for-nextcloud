<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tagging;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Files\Presentation\TaggingMessages;
use OCA\Mcp\Modules\Files\Reading\FileMetadataDav;
use Throwable;

/**
 * The receipt of a confirmed files_set_tag, built from what is known after the one write attempt.
 *
 * The file's tags are read back the way files_list_tags reads them. A write the native pipeline acknowledged is a
 * change. A write that raised may still have landed (the native mapper commits the relation before its listeners
 * run), so the read-back decides: the relation in the requested state is a change, the old state is no change, and a
 * read-back that fails too leaves the outcome uncertain (changed: null), never a guessed false. Nothing is retried.
 */
final class SetTagReceipt {
	/** Outcome of a call whose relation already was in the requested state. */
	public const NOTHING_TO_DO = 'nothing_to_do';
	/** Outcome of a call whose relation is known to be in the requested state now. */
	public const CHANGED = 'changed';
	/** Outcome of a call whose write raised while the read-back shows the old state. */
	public const NOT_CHANGED = 'not_changed';
	/** Outcome of a call whose write raised and whose read-back failed. */
	public const UNCERTAIN = 'uncertain';

	/**
	 * @param FileMetadataDav $dav the native read-back of the file's tag relation
	 * @param FilesAccessGuard $guard source of the MCP exclusion tag IDs for the read-back
	 */
	public function __construct(
		private FileMetadataDav $dav,
		private FilesAccessGuard $guard,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array{file_id:int,tag:array{id:string,name:string},assigned:bool,path:string} $built the plan the call confirmed
	 * @param bool|null $acknowledged null when nothing was written, true when the native write was acknowledged, false when it raised
	 * @return array<string,mixed> changed, outcome, path, tag, assigned and tags, plus error when the write raised
	 */
	public function after(string $uid, array $built, ?bool $acknowledged): array {
		try {
			$tags = FileTagList::parse((string)$this->dav->tags($uid, $built['file_id'])->body, $this->guard->getHiddenTagIds());
			$now = in_array($built['tag']['id'], array_column($tags, 'id'), true);
		} catch (Throwable) {
			[$tags, $now] = [null, null];
		}
		[$changed, $outcome] = match (true) {
			$acknowledged === null => [false, self::NOTHING_TO_DO],
			$acknowledged, $now === $built['assigned'] => [true, self::CHANGED],
			$now === null => [null, self::UNCERTAIN],
			default => [false, self::NOT_CHANGED],
		};
		$receipt = ['changed' => $changed, 'outcome' => $outcome, 'path' => $built['path'], 'tag' => FileTagList::display($built['tag']),
			'assigned' => $now, 'tags' => $tags === null ? null : array_map(FileTagList::display(...), $tags)] + VisibleText::displayPath($built['path']);
		if ($acknowledged === false) {
			$receipt['error'] = $now === null ? TaggingMessages::writeUncertain() : TaggingMessages::writeFailed();
		}
		return $receipt;
	}
}
