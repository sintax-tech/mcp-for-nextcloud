<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Mcp\Batch\{BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Collectives\Integration\{CollectivesGateway, PageAttachments};
use OCA\Mcp\Modules\Collectives\Locating\{PageTree, PageTreeLoader};
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;
use OCA\Mcp\Modules\Collectives\Writing\PlanConfirmation;
use OCA\Mcp\Platform\FileAccess\{AttachmentFiles, CommonMessages, FileNameTaken, PathGuard};
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Files\File;

/**
 * Reads and signs every source and destination of a list of attachments for one page, without making a folder or
 * copying any bytes. One item that cannot be attached refuses the whole list, before the actor is asked.
 */
final class AttachFilesPlan {
	/** Tool whose plan is signed. */
	public const TOOL = 'collectives_attach_files';
	/** Argument with the ordered list. */
	public const FILES = 'files';
	/** Bytes one call may copy in total. */
	public const MAX_TOTAL = 100 * 1024 * 1024;

	/**
	 * @param CollectivesGateway $gateway live native page and collective edit permission
	 * @param PageTreeLoader $trees scoped page lookup
	 * @param AttachmentFiles $files protected Files reads
	 * @param PageAttachments $attachments protected attachment destination
	 * @param PlanConfirmation $confirmation binds the approved sources and destination
	 * @param AttachmentBudget $budget byte ceiling of one copy
	 */
	public function __construct(
		private CollectivesGateway $gateway,
		private PageTreeLoader $trees,
		private AttachmentFiles $files,
		private PageAttachments $attachments,
		private PlanConfirmation $confirmation,
		private AttachmentBudget $budget,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @return array{plan:array<string,mixed>,tree:PageTree,page_id:int,page_etag:string,items:list<array{source:array<string,mixed>,name:string}>,parent_id:int,folder_id:?int,directory:string}
	 *         the signed plan and what its confirmed call compares every item with
	 */
	public function build(string $uid, array $arguments): array {
		$cid = (int)$arguments['collective_id'];
		$pageId = (int)$arguments['page_id'];
		[$tree, $page] = $this->page($uid, $cid, $pageId);
		$items = $this->sources($uid, $arguments[self::FILES]);
		$targets = [];
		foreach ($items as $index => $item) {
			$targets[] = $this->target($uid, $page, $index, $item['name']);
		}
		$total = array_sum(array_map(static fn (array $item): int => $item['source']['size'], $items));
		if ($total > self::MAX_TOTAL) {
			throw new ToolFailure(AttachmentMessages::batchTooLarge(self::MAX_TOTAL));
		}
		if (!PageAttachments::hasRoom($targets[0], $total)) {
			throw new ToolFailure(CommonMessages::insufficientQuota());
		}
		[$parentId, $folderId, $path] = PageAttachments::identity($targets[0]);
		$approved = ['page_id' => $pageId, 'page_etag' => (string)$page->getEtag(), 'items' => $items,
			'parent_id' => $parentId, 'folder_id' => $folderId, 'directory' => dirname($path)];
		$plan = ['action' => self::TOOL, 'collective_id' => $cid, 'page' => $tree->visible($tree->page($pageId))]
			+ BatchPlan::fields(array_map(static fn (array $item): array => ['source_path' => VisibleText::markControls($item['source']['path']),
				'name' => $item['name'], 'size' => $item['source']['size']], $items))
			+ ['total_size' => $total, 'creates_attachment_folder' => $folderId === null,
				'notices' => [AttachmentMessages::copyNotice(), BatchMessages::notAtomic()]];
		return ['plan' => $this->confirmation->sign(self::TOOL, $uid, $plan, ['collective_id' => $cid] + $approved), 'tree' => $tree] + $approved;
	}

	/**
	 * @param string $uid authenticated actor
	 * @param int $cid collective
	 * @param int $pageId page
	 * @return array{PageTree,File} the admitted tree and page, with one opaque refusal for everything else
	 */
	private function page(string $uid, int $cid, int $pageId): array {
		try {
			$this->gateway->assertEditable($cid, $uid, 'edit');
			$tree = $this->trees->load($cid, $uid, 'edit');
			return [$tree, $this->trees->file($tree, $pageId, $uid, 'edit')];
		} catch (ToolFailure) {
			throw new ToolFailure(CommonMessages::notFound());
		}
	}

	/**
	 * @param string $uid authenticated actor
	 * @param list<array<string,mixed>> $files requested items
	 * @return list<array{source:array<string,mixed>,name:string}> readable sources with their attachment names, no two alike
	 */
	private function sources(string $uid, array $files): array {
		$limit = $this->budget->bytes();
		$items = $ids = $names = [];
		foreach ($files as $index => $file) {
			$path = PathGuard::normalize((string)$file['source_path'], BatchMessages::path(self::FILES, $index) . '.source_path');
			try {
				[$source] = $this->files->inspect($uid, [$path]);
			} catch (ToolFailure) {
				throw self::refused($index, CommonMessages::notFound());
			}
			$name = (string)($file['name'] ?? $source['name']);
			$key = self::nameKey($name);
			if ($source['size'] > $limit) {
				throw self::refused($index, AttachmentMessages::tooLarge($limit));
			}
			if (isset($ids[$source['fileId']])) {
				throw self::refused($index, BatchMessages::repeated($ids[$source['fileId']]));
			}
			if (isset($names[$key])) {
				throw self::refused($index, AttachmentMessages::nameRepeated($names[$key]));
			}
			$ids[$source['fileId']] = $names[$key] = $index;
			$items[] = ['source' => $source, 'name' => $name];
		}
		return $items;
	}

	/**
	 * Only a refusal about the name belongs to one item; every other one is about the page and stays as it is.
	 *
	 * @param string $uid authenticated actor
	 * @param File $page admitted page
	 * @param int $index item
	 * @param string $name its attachment name
	 * @return array<string,mixed> free destination
	 */
	private function target(string $uid, File $page, int $index, string $name): array {
		try {
			return $this->attachments->inspect($uid, $page, $name);
		} catch (FileNameTaken|FileTypeDenied $refusal) {
			throw self::refused($index, $refusal->getMessage());
		} catch (ArgumentValidationException $refusal) {
			throw new ArgumentValidationException('Invalid argument: files', BatchMessages::path(self::FILES, $index) . '.name', $refusal->details()['rule']);
		}
	}

	/** @param string $name attachment name @return string array key equal for names a storage may treat as one, whatever their Unicode form */
	private static function nameKey(string $name): string {
		$normal = class_exists(\Normalizer::class) ? \Normalizer::normalize($name) : $name;
		return 'n:' . ($normal === false ? $name : $normal);
	}

	/** @param int $index item @param string $reason client-safe reason @return ToolFailure refusal of the whole list */
	private static function refused(int $index, string $reason): ToolFailure {
		return new ToolFailure(BatchMessages::refused(self::FILES, $index, $reason));
	}
}
