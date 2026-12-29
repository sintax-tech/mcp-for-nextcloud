<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Collectives\Integration\{AttachmentTargetChanged, CollectivesGateway, PageAttachments};
use OCA\Mcp\Modules\Collectives\Locating\PageTreeLoader;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\File;

/** Admits the approved page again before each item of a list and gives the item its place in the approved folder. */
final class AttachFilesDestination {
	/**
	 * @param CollectivesGateway $gateway live native collective edit permission
	 * @param PageTreeLoader $trees scoped page lookup
	 * @param PageAttachments $attachments protected attachment destination
	 */
	public function __construct(
		private CollectivesGateway $gateway,
		private PageTreeLoader $trees,
		private PageAttachments $attachments,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $approved what {@see AttachFilesPlan::build()} answered
	 * @param array{source:array<string,mixed>,name:string} $item item about to be copied
	 * @param int|null $folderId attachment folder the plan found or this call created, null while there is none
	 * @return array{page:File,target:array<string,mixed>} the page and the free destination, both read now
	 * @throws AttachmentTargetChanged when the page or the folder is no longer the approved one
	 * @throws ToolFailure when the name, the locks or the quota refuse the item
	 */
	public function ready(string $uid, array $approved, array $item, ?int $folderId): array {
		try {
			$this->gateway->assertEditable($approved['tree']->collectiveId, $uid, 'edit');
			$page = $this->trees->file($approved['tree'], $approved['page_id'], $uid, 'edit');
		} catch (ToolFailure) {
			throw new AttachmentTargetChanged();
		}
		if ((string)$page->getEtag() !== $approved['page_etag']) {
			throw new AttachmentTargetChanged();
		}
		try {
			$target = $this->attachments->inspect($uid, $page, $item['name']);
		} catch (ToolFailure $failure) {
			throw $failure->getMessage() === CommonMessages::notFound() ? new AttachmentTargetChanged() : $failure;
		}
		if (PageAttachments::identity($target) !== [$approved['parent_id'], $folderId, rtrim($approved['directory'], '/') . '/' . $item['name']]) {
			throw new AttachmentTargetChanged();
		}
		if (!PageAttachments::hasRoom($target, $item['source']['size'])) {
			throw new ToolFailure(CommonMessages::insufficientQuota());
		}
		return ['page' => $page, 'target' => $target];
	}

	/**
	 * Reads again what the receipt may still say, since access can end while the call runs.
	 *
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $approved what {@see AttachFilesPlan::build()} answered
	 * @param array<int,string> $names attachment names of the finished copies, by item
	 * @return list<int>|null items whose copy may not be shown, or null when not even the page may
	 */
	public function concealed(string $uid, array $approved, array $names): ?array {
		try {
			$this->gateway->collective($approved['tree']->collectiveId, $uid, 'edit');
			return $this->attachments->concealed($this->trees->file($approved['tree'], $approved['page_id'], $uid, 'edit'), $names);
		} catch (\Throwable) {
			// The copies are done: a page that cannot be checked is left out of the receipt, never the receipt itself.
			return null;
		}
	}
}
