<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages};
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Tools\Results\{PartialWriteFailure, ToolFailure};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Collectives\Integration\{AttachmentFolderUnconfirmed, AttachmentTargetChanged, PageAttachments};
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;
use OCA\Mcp\Modules\Collectives\Writing\PlanConfirmation;
use OCA\Mcp\Platform\FileAccess\{AttachmentFiles, CommonMessages, FileNameTaken, NodeAccess};
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Copies an approved list of files into the attachments of one page, one after the other. Every item passes the same
 * gates as a single attachment right before its own write. A refusal that belongs to one item lets the next ones go on;
 * anything about the page, the server or an unconfirmed write ends the call, and the receipt says what was done.
 */
final class AttachFilesHandler {
	/**
	 * @param AttachFilesPlan $plans fresh, scoped sources and destination
	 * @param PlanConfirmation $confirmation approved state
	 * @param AttachmentFiles $files Files-read gate and source read-back
	 * @param PageAttachments $attachments guarded native destination
	 * @param AttachFilesDestination $destination the approved page, admitted again for every item
	 * @param AttachmentBudget $budget byte ceiling of one copy, read again for every item
	 * @param BatchClock $clock time one call may use
	 * @param LoggerInterface $logger class and code of an unexpected failure, never its message
	 */
	public function __construct(
		private AttachFilesPlan $plans,
		private PlanConfirmation $confirmation,
		private AttachmentFiles $files,
		private PageAttachments $attachments,
		private AttachFilesDestination $destination,
		private AttachmentBudget $budget,
		private BatchClock $clock,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $arguments validated arguments
	 * @return array<string,mixed> batch receipt
	 * @throws PlanChanged when the approved state is gone and nothing was written
	 */
	public function handle(string $uid, array $arguments): array {
		$end = $this->clock->start();
		$approved = $this->plans->build($uid, $arguments);
		$this->confirmation->confirm($arguments, $approved['plan']);
		$outcome = new AttachFilesOutcome(array_column($approved['items'], 'name'), $approved['folder_id']);
		foreach ($approved['items'] as $index => $item) {
			if (!$this->clock->allowsAnother($end)) {
				$outcome->stop(new ToolFailure(BatchMessages::nothingInTime()), BatchMessages::timeUp());
				break;
			}
			if (!$this->attach($uid, $approved, $index, $item, $outcome)) {
				break;
			}
		}
		if ($outcome->cause !== null && $outcome->nothingDone()) {
			throw $outcome->cause instanceof AttachmentTargetChanged ? new PlanChanged($this->plans->build($uid, $arguments)['plan']) : $outcome->cause;
		}
		return $outcome->toArray(['title' => $approved['plan']['page']['title'], 'collective_id' => $approved['plan']['collective_id'],
			'page_id' => $approved['page_id']], $this->destination->review($uid, $approved, $outcome->copies));
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $approved what the plan found
	 * @param int $index item
	 * @param array{source:array<string,mixed>,name:string} $item its source and attachment name
	 * @param AttachFilesOutcome $outcome record of the call
	 * @return bool whether the next item may start
	 */
	private function attach(string $uid, array $approved, int $index, array $item, AttachFilesOutcome $outcome): bool {
		try {
			$limit = $this->budget->bytes();
			if ($item['source']['size'] > $limit) {
				throw new ToolFailure(AttachmentMessages::noRoomInMemory());
			}
			$bytes = $this->read(fn (): array => $this->files->contents($uid, [$item['source']], $limit))[0];
			$ready = $this->place($uid, $approved, $item, $outcome);
		} catch (FileNameTaken|FileTypeDenied|SourceUnavailable $failure) {
			$outcome->receipt->failed($index, $failure->getMessage());
			return true;
		} catch (ArgumentValidationException $failure) {
			$outcome->receipt->failed($index, $failure->details()['rule']);
			return true;
		} catch (\Throwable $failure) {
			return $outcome->stop($failure, $this->reason($failure));
		}
		return $this->write($uid, $approved, $index, $item['source'], $ready, $bytes, $outcome);
	}

	/**
	 * @template T
	 * @param \Closure(): T $read one protected read of a source
	 * @return T
	 * @throws SourceUnavailable when the source refuses it
	 */
	private function read(\Closure $read): mixed {
		try {
			return NodeAccess::run($read);
		} catch (ToolFailure $failure) {
			throw new SourceUnavailable($failure->getMessage());
		}
	}

	/**
	 * The last look at a source, under the page lock and right before something is written because of it: grant, scope,
	 * exclusions, download permission and revision.
	 *
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $source approved source
	 * @throws SourceUnavailable when it is no longer the approved one
	 */
	private function assertSource(string $uid, array $source): void {
		if ($this->read(fn (): array => $this->files->inspect($uid, [$source['path']])) !== [$source]) {
			throw new SourceUnavailable(CommonMessages::notFound());
		}
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $approved what the plan found
	 * @param array{source:array<string,mixed>,name:string} $item item about to be written
	 * @param AttachFilesOutcome $outcome record of the call; learns of the folder this creates
	 * @return array<string,mixed> page and destination, with the attachment folder in place
	 */
	private function place(string $uid, array $approved, array $item, AttachFilesOutcome $outcome): array {
		$ready = $this->destination->ready($uid, $approved, $item, $outcome->folderId);
		if ($outcome->folderId !== null) {
			return $ready;
		}
		try {
			$outcome->folderRequested($this->attachments->createFolder($uid, $ready['page'], $ready['target'], $approved['page_etag'],
				fn () => $this->assertSource($uid, $item['source'])));
		} catch (AttachmentFolderUnconfirmed $failure) {
			$outcome->folderRequested(null);
			throw $failure;
		}
		return $this->destination->ready($uid, $approved, $item, $outcome->folderId);
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $approved what the plan found
	 * @param int $index item
	 * @param array<string,mixed> $source approved source of the item
	 * @param array<string,mixed> $ready page and destination of the item
	 * @param string $bytes source content
	 * @param AttachFilesOutcome $outcome record of the call
	 * @return bool whether the next item may start
	 */
	private function write(string $uid, array $approved, int $index, array $source, array $ready, string $bytes, AttachFilesOutcome $outcome): bool {
		$asked = false;
		try {
			$copy = $this->attachments->create($uid, $ready['page'], $ready['target'], $bytes, $approved['page_etag'],
				function () use ($uid, $source, &$asked): void {
					$this->assertSource($uid, $source);
					$asked = true;
				});
		} catch (FileNameTaken|FileTypeDenied|SourceUnavailable $failure) {
			$outcome->receipt->failed($index, $failure->getMessage());
			return true;
		} catch (AttachmentTargetChanged $failure) {
			return $outcome->stop($failure, $this->reason($failure));
		} catch (\Throwable $failure) {
			$reason = $this->reason($failure);
			if (!$asked) {
				return $outcome->stop($failure, $reason);
			}
			if (self::wroteNothing($failure)) {
				$outcome->receipt->failed($index, $reason);
				return $outcome->stop($failure, $reason);
			}
			$outcome->receipt->uncertain($index, $failure instanceof PartialWriteFailure ? $reason : AttachmentMessages::uncertain());
			return $outcome->stop($failure, AttachmentMessages::stoppedUncertain());
		}
		if ($copy['status'] === 'applied') {
			$outcome->applied($index, $copy);
			return true;
		}
		$outcome->receipt->uncertain($index, (string)$copy['message']);
		$outcome->receipt->stop(AttachmentMessages::stoppedUncertain());
		return false;
	}

	/** @param \Throwable $failure what a copy ended in @return bool whether Nextcloud refused it before writing; "not found" may also mean written and hidden */
	private static function wroteNothing(\Throwable $failure): bool {
		return $failure instanceof LockedException
			|| ($failure instanceof ToolFailure && !$failure instanceof PartialWriteFailure && $failure->getMessage() !== CommonMessages::notFound());
	}

	/** @param \Throwable $failure what ended the call @return string client-safe reason; an unexpected failure is logged without its message */
	private function reason(\Throwable $failure): string {
		if ($failure instanceof LockedException) {
			return NodeAccess::lockFailure($failure)->getMessage();
		}
		if ($failure instanceof PolicyUnavailable) {
			return AttachmentMessages::policyUnavailable();
		}
		if ($failure instanceof AttachmentTargetChanged) {
			return AttachmentMessages::pageChanged();
		}
		if ($failure instanceof ToolFailure) {
			return $failure->getMessage();
		}
		$this->logger->warning('Attaching a list of files stopped', ['app' => 'mcp', 'exception_class' => $failure::class, 'code' => $failure->getCode()]);
		return AttachmentMessages::unexpected();
	}
}
