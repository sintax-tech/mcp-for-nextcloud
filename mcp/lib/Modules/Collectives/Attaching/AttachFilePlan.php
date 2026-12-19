<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Collectives\Integration\{CollectivesGateway, PageAttachments};
use OCA\Mcp\Modules\Collectives\Locating\PageTreeLoader;
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;
use OCA\Mcp\Modules\Collectives\Writing\PlanConfirmation;
use OCA\Mcp\Platform\FileAccess\{AttachmentFiles, CommonMessages, PathGuard, UploadSizeLimit};
use OCA\Mcp\Platform\Php\IniQuantity;
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Files\File;
use OCP\IConfig;

/** Reads and signs the one source and exact native destination without making a folder or copying any bytes. */
final class AttachFilePlan {
	/** Tool whose plan is signed. */
	public const TOOL = 'collectives_attach_file';

	/**
	 * @param CollectivesGateway $gateway live native page and collective edit permission
	 * @param PageTreeLoader $trees scoped page lookup
	 * @param AttachmentFiles $files protected Files reads
	 * @param PageAttachments $attachments protected attachment destination
	 * @param PlanConfirmation $confirmation binds the approved source and destination
	 * @param IConfig $config existing upload limit
	 */
	public function __construct(
		private CollectivesGateway $gateway,
		private PageTreeLoader $trees,
		private AttachmentFiles $files,
		private PageAttachments $attachments,
		private PlanConfirmation $confirmation,
		private IConfig $config,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @return array{plan:array<string,mixed>,page:File,source:array<string,mixed>,target:array<string,mixed>,limit:int,pageEtag:string}
	 */
	public function build(string $uid, array $arguments): array {
		$cid = (int)$arguments['collective_id'];
		$pageId = (int)$arguments['page_id'];
		try {
			$this->gateway->assertEditable($cid, $uid, 'edit');
			$tree = $this->trees->load($cid, $uid, 'edit');
			$page = $this->trees->file($tree, $pageId, $uid, 'edit');
			$path = PathGuard::normalize((string)$arguments['source_path'], 'source_path');
			[$source] = $this->files->inspect($uid, [$path]);
		} catch (ToolFailure) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		$name = (string)($arguments['name'] ?? $source['name']);
		$limit = $this->budget();
		if ($source['size'] > $limit) {
			throw new ToolFailure(AttachmentMessages::tooLarge($limit));
		}
		$target = $this->attachments->inspect($uid, $page, $name);
		$plan = ['action' => self::TOOL, 'collective_id' => $cid, 'page' => $tree->visible($tree->page($pageId)),
			'source_path' => VisibleText::markControls($path), 'name' => $name, 'size' => $source['size'],
			'creates_attachment_folder' => $target['folder'] === null, 'notices' => [AttachmentMessages::copyNotice()]];
		$pageEtag = (string)$page->getEtag();
		$state = ['collective_id' => $cid, 'page_id' => $pageId, 'page_etag' => $pageEtag,
			'source' => $source, 'target' => PageAttachments::identity($target)];
		return ['plan' => $this->confirmation->sign(self::TOOL, $uid, $plan, $state), 'page' => $page,
			'source' => $source, 'target' => $target, 'limit' => $limit, 'pageEtag' => $pageEtag];
	}

	/** @return int checkout byte ceiling, also bounded by headroom for the in-process binary copy */
	private function budget(): int {
		$configured = UploadSizeLimit::configured($this->config);
		// Keep the same byte ceiling as checkout, including its PHP post ceiling, for this in-process copy.
		$post = UploadSizeLimit::postBytes();
		$memory = IniQuantity::parse((string)ini_get('memory_limit'));
		// Leave headroom for Nextcloud hooks and copies of the PHP string in the native writer.
		$available = $memory->unlimited() ? $configured
			: intdiv(max(0, $memory->bytes() - memory_get_usage(true) - 16 * 1024 * 1024), 3);
		return min($configured, $post > 0 ? $post : $configured, $available);
	}
}
