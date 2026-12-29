<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Modules\Collectives\Integration\PageAttachments;
use OCA\Mcp\Modules\Collectives\Writing\PlanConfirmation;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;

/** Performs one approved attachment copy after reading both the source and destination again. */
final class AttachFileHandler {
	/**
	 * @param AttachFilePlan $plans fresh, scoped source and destination
	 * @param PlanConfirmation $confirmation approved state
	 * @param AttachmentFiles $files Files-read gate and source read-back
	 * @param PageAttachments $attachments guarded native destination
	 */
	public function __construct(
		private AttachFilePlan $plans,
		private PlanConfirmation $confirmation,
		private AttachmentFiles $files,
		private PageAttachments $attachments,
	) {
	}

	/** @param string $uid authenticated actor @param array<string,mixed> $arguments validated arguments @return array<string,mixed> receipt */
	public function handle(string $uid, array $arguments): array {
		$initial = $this->plans->build($uid, $arguments);
		$this->confirmation->confirm($arguments, $initial['plan']);
		[$bytes] = $this->files->contents($uid, [$initial['source']], $initial['limit']);
		$current = $this->plans->build($uid, $arguments);
		$this->confirmation->confirm($arguments, $current['plan']);
		$receipt = $this->attachments->create($uid, $current['page'], $current['target'], $bytes, $current['pageEtag']);
		unset($receipt['fileId']);
		return $receipt;
	}
}
