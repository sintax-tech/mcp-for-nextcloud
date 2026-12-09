<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Attaching;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\MailAttachmentCopies;
use OCA\Mcp\Modules\Mail\Presentation\MailFileMessages;
use OCA\Mcp\Modules\Mail\Writing\MailSaveBudget;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;

/** Admits all Files paths and materializes a fully verified native attachment batch before saving a draft. */
final class MailDraftFiles {
	/** @param GrantPolicy $grants Effective Mail permission. @param AttachmentFiles $files Protected source. @param MailAttachmentCopies $copies Native copies. @param MailSaveBudget $budget Existing size/memory policy. @param \OCP\App\IAppManager $apps Installed Mail version. */
	public function __construct(private GrantPolicy $grants, private AttachmentFiles $files, private MailAttachmentCopies $copies, private MailSaveBudget $budget, private \OCP\App\IAppManager $apps) {}
	/** @param string $userId Actor. @param list<string> $paths Files paths. @return list<array<string,mixed>> Effect-free attachment plan. */
	public function preview(string $userId, array $paths): array {
		if ($paths === []) { return []; }
		$this->allowed($userId);
		$rows = $this->files->inspect($userId, $paths);
		$this->withinBudget($rows, $this->budget->effective());
		return $rows;
	}
	/**
	 * @param string $userId Actor.
	 * @param list<array<string,mixed>> $rows Current approved metadata.
	 * @return list<array<string,mixed>> Verified metadata, native ids and content digests. No draft has been saved yet.
	 */
	public function prepare(string $userId, array $rows): array {
		if ($rows === []) { return []; }
		$this->allowed($userId);
		$limit = $this->budget->effective();
		$this->withinBudget($rows, $limit);
		$contents = $this->files->contents($userId, $rows, $limit);
		if (count($contents) !== count($rows)) { throw new ToolFailure(MailFileMessages::copyFailed()); }
		$ids = [];
		try {
			foreach ($rows as $index => $row) {
				if (strlen($contents[$index]) !== $row['size']) { throw new \RuntimeException('Attachment size changed'); }
				$id = $this->copies->create($userId, $row, $contents[$index]);
				if ($id <= 0 || in_array($id, $ids, true)) { throw new \RuntimeException('Invalid attachment id'); }
				$ids[] = $id;
			}
			foreach ($ids as $index => $id) {
				if (!$this->copies->verify($userId, $id, $rows[$index], $contents[$index])) { throw new \RuntimeException('Attachment copy mismatch'); }
			}
		} catch (\Throwable $failure) {
			if (!$this->cleanup($userId, $ids)) { throw new ToolFailure(MailFileMessages::cleanupFailed(), 0, $failure); }
			throw new ToolFailure(MailFileMessages::copyFailed(), 0, $failure);
		}
		return array_map(static fn (int $id, int $index): array => $rows[$index] + ['localId' => $id, 'sha256' => hash('sha256', $contents[$index])], $ids, array_keys($ids));
	}
	/** @param string $userId Actor. @param list<int> $ids Only ids created by this attempt. @return bool All copies were removed. */
	public function cleanup(string $userId, array $ids): bool {
		$removed = true;
		foreach ($ids as $id) {
			try { $this->copies->remove($userId, $id); } catch (\Throwable) { $removed = false; }
		}
		return $removed;
	}
	/** @param string $userId Actor. @return void Grant revalidation before both metadata reads and materialization. */
	private function allowed(string $userId): void {
		if (!$this->grants->granted($userId, 'mail', 'draft') || !$this->grants->granted($userId, 'files', 'read')) {
			throw new ToolFailure(MailFileMessages::denied());
		}
		MailDraftFileSupport::assertKept($this->apps);
	}
	/** @param list<array<string,mixed>> $rows Metadata. @param int $limit Captured aggregate budget. @return void Refuse before bytes or native copies are read. */
	private function withinBudget(array $rows, int $limit): void {
		if ($rows !== [] && $limit <= 0) { throw new ToolFailure(MailFileMessages::tooLarge()); }
		$total = 0;
		foreach ($rows as $row) {
			$size = $row['size'] ?? null;
			if (!is_int($size) || $size < 0 || $size > $limit - $total) { throw new ToolFailure(MailFileMessages::tooLarge()); }
			$total += $size;
		}
	}
}
