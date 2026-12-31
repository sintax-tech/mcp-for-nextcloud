<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Mcp\Batch\BatchReceipt;
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;

/** What one confirmed list of attachments has done so far. One instance lives for one call. */
final class AttachFilesOutcome {
	/** The attachment folder was there before the call. */
	public const EXISTING = 'existing';
	/** This call created the attachment folder. */
	public const CREATED = 'created';
	/** The attachment folder may have been created. */
	public const UNCERTAIN = 'uncertain';
	/** There is no attachment folder. */
	public const MISSING = 'missing';

	/** Outcome of each item. */
	public readonly BatchReceipt $receipt;
	/** Attachment folder the items go to, null while there is none. */
	public ?int $folderId;
	/** Why the call stopped before every item was tried, null when it did not. */
	public ?\Throwable $cause = null;
	/** @var array<int, array{name:string,fileId:int}> verified copies, by item */
	public array $copies = [];
	private string $folder;
	/** @var array<int, string> Markdown of the verified copies, by item */
	private array $markdown = [];

	/** @param list<string> $names attachment names, in order @param int|null $folderId folder the plan found */
	public function __construct(array $names, ?int $folderId) {
		$this->receipt = new BatchReceipt($names);
		$this->folderId = $folderId;
		$this->folder = $folderId === null ? self::MISSING : self::EXISTING;
	}

	/** @param int|null $folderId folder this call created, null when Nextcloud was asked and it cannot be confirmed */
	public function folderRequested(?int $folderId): void {
		$this->folderId = $folderId;
		$this->folder = $folderId === null ? self::UNCERTAIN : self::CREATED;
	}

	/** @param int $index item @param array<string,mixed> $copy verified receipt of {@see \OCA\Mcp\Modules\Collectives\Integration\PageAttachments::create()} */
	public function applied(int $index, array $copy): void {
		$this->receipt->applied($index, array_intersect_key($copy, array_flip(['name', 'size', 'mimetype', 'markdown'])));
		$this->copies[$index] = ['name' => $copy['name'], 'fileId' => $copy['fileId']];
		$this->markdown[$index] = $copy['markdown'];
	}

	/** @param \Throwable $cause what ended the call @param string $reason client-safe reason @return bool always false: no further item starts */
	public function stop(\Throwable $cause, string $reason): bool {
		$this->cause = $cause;
		$this->receipt->stop($reason);
		return false;
	}

	/** @return bool whether nothing was tried or created, so the call may still end in a plain refusal */
	public function nothingDone(): bool {
		return $this->receipt->untouched() && in_array($this->folder, [self::EXISTING, self::MISSING], true);
	}

	/**
	 * @param array<string,mixed> $facts the page the list belongs to
	 * @param array{hidden:list<int>,replaced:list<int>}|null $review copies that may not be shown any more or whose name another file has, null when the page may not be shown either
	 * @return array<string,mixed> the receipt, with only counts and positions for whatever is hidden now
	 */
	public function toArray(array $facts, ?array $review): array {
		foreach ($review['replaced'] ?? [] as $index) {
			$this->receipt->doubted($index, AttachmentMessages::uncertain());
		}
		if ($review === null) {
			$this->receipt->conceal(null);
			// A folder this call asked for is its own effect, so it is told even when the page is not.
			return $this->receipt->toArray(in_array($this->folder, [self::CREATED, self::UNCERTAIN], true) ? ['attachment_folder' => $this->folder] : []);
		}
		$this->receipt->conceal($review['hidden']);
		return $this->receipt->toArray($facts + ['attachment_folder' => $this->folder,
			'markdown' => implode("\n\n", array_diff_key($this->markdown, array_flip([...$review['hidden'], ...$review['replaced']])))]);
	}
}
