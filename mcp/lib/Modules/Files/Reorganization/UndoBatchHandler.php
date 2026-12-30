<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Modules\Files\Reorganization\CopyMoveContext;
use OCA\Mcp\Modules\Files\Reorganization\BatchStore;
use OCA\Mcp\Modules\Files\Reorganization\Batch;
use OCA\Mcp\Modules\Files\Reorganization\FileTypePreflight;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCP\Files\Folder;
use OCP\Files\Node;

/** Dedicated ordered inverse batch planning and execution, with complete type preflight before effects. */
final class UndoBatchHandler {
	/** @param CopyMoveContext $context Native inspection, policy and locking services. */
	public function __construct(private CopyMoveContext $context) {
	}

	/**
	 * Gives a batch back what it moved, and removes the folders it created while they are still empty.
	 *
	 * The whole batch is checked before anything moves: undoing half of it would overwrite what the user did
	 * afterwards and still leave a mess, so a single divergence refuses the whole thing and names the item.
	 * The only removal here is an empty folder this batch created, which is why the delete is written here
	 * and not in a helper — the allowance is scoped to this method on purpose.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param int $batchId the batch to undo
	 * @param BatchStore $store where the batch is recorded
	 * @param int $now current time
	 * @param string|null $planState plan_state of the approved plan, needed only when a folder had to be checked
	 * @return array{batch_id:int, undone:int, removed_dirs:list<string>, kept_dirs:list<string>, conflicts:list<array{from:string, to:string, reason:string}>}
	 * @throws ToolFailure when the batch is not this user's, is gone, or was already undone
	 */
	public function undoBatch(Folder $root, string $userId, int $batchId, BatchStore $store, int $now, ?string $planState = null): array {
		[$stored, $batch] = $this->open($userId, $batchId, $store, $now);
		[$folderChecks, $conflicts] = $this->examine($root, $stored, $batch, $userId);
		if ($conflicts !== []) {
			return ['batch_id' => $batchId, 'undone' => 0, 'removed_dirs' => [], 'kept_dirs' => [], 'conflicts' => $conflicts] + self::unsettled($stored->uncertain());
		}
		$this->context->folderMoves->assertApproved($this->context->folderMoves->approval('files_undo_batch', $userId, [$batchId], $folderChecks), $planState,
			fn (): array => $this->planUndoBatch($root, $userId, $batchId, $store, $now));
		$approval = $this->context->folderMoves->approved($folderChecks);
		// A way back that lands in a folder this batch created needs that folder again, and recreating only
		// what is actually missing keeps the undo from bringing back a folder the user emptied on purpose.
		$recreated = $this->context->reorganization->createFolders($root, $this->context->reorganization->missingRecordedParents($root, $batch));
		$undone = 0;
		$checked = [];
		$attempt = new MoveAttempt($this->context);
		foreach (array_reverse($batch->moves) as $move) {
			$uncertain = false;
			$returned = false;
			try {
				$this->context->reorganization->assertPathsVisible($root, [$move['to'], $move['from']]);
				$node = NodeAccess::run(fn () => NodeAccess::get($root, $move['to']));
				$parent = $this->context->destination($root, $move['from']);
				if ($node->getStorage()->getId() !== $parent->getStorage()->getId()) {
					throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages::cannotUndo());
				}
				$folder = $this->context->folderMove($root, $node, $move['from'], $approval);
				$back = $attempt->move($root, $userId, $node, $move['from'], false, $folder, $uncertain);
				$returned = true;
				$undone++;
				$this->context->reorganization->assertPathsVisible($root, [$move['to'], $move['from']]);
				$folder->confirm($back);
				if (($content = $folder->content()) !== null) {
					$checked[] = FolderMoves::entry($move['to'], $move['from'], (int)$back->getId(), $content);
				}
			} catch (\Throwable $e) {
				// Every condition was checked above, so this is a lock or a permission that changed in
				// between. The row keeps only what did not go back: an item that already moved is no longer
				// in its destination, and leaving it there would make the next attempt read that absence as
				// a conflict and refuse the batch for good. So the retry picks up exactly the rest. Any exception
				// counts, as in the run of the batch: one Nextcloud has no typed answer for leaves the same state,
				// and what it says is not repeated to the caller.
				//
				// One that may have gone back is neither: trying it again could act on whatever is there by then, so the
				// row keeps it apart and no later undo touches it.
				$lost = !$returned && $uncertain && ($e instanceof PartialWriteFailure || !$this->untouched($root, $move));
				$unsettled = [...$stored->uncertain(), ...($lost ? [['uncertain' => true] + $move] : [])];
				$store->keepRemaining($batchId, $userId, [...array_slice($batch->moves, 0, count($batch->moves) - $undone - ($lost ? 1 : 0)), ...$unsettled]);
				UncertainWriteFailure::after(fn () => $this->context->reorganization->assertUndoVisible($root, $stored));
				$reason = match (true) {
					$e instanceof ToolFailure => $e->getMessage(),
					$lost => ReorganizationMessages::undoUncertain(),
					default => ReorganizationMessages::moveFailed(),
				};
				return ['batch_id' => $batchId, 'undone' => $undone, 'removed_dirs' => [], 'kept_dirs' => [],
					'conflicts' => [['from' => $move['from'], 'to' => $move['to'], 'reason' => $reason] + ($lost ? ['uncertain' => true] : [])]]
					+ ($recreated === [] && !$lost ? [] : ['partial' => true]) + self::unsettled($unsettled) + FolderMoves::receipt($checked);
			}
		}
		// All moves have returned; a later privacy refusal must not leave them
		// pending in the record and make every retry report absent destinations.
		$store->keepRemaining($batchId, $userId, $stored->uncertain());
		[$removed, $kept] = UncertainWriteFailure::after(function () use ($root, $batch, $stored): array {
			$this->context->reorganization->assertUndoVisible($root, $stored);
			$removed = [];
			$kept = [];
			// Deepest first: a folder cannot go while something the undo just emptied is still inside it.
			foreach ($this->context->reorganization->byDepth($batch->dirs) as $dir) {
				$this->context->reorganization->assertPathsVisible($root, [$dir]);
				$relative = ltrim($dir, '/');
				if (!$root->nodeExists($relative)) {
					continue;
				}
				$folder = $root->get($relative);
				if (!$folder instanceof Folder || !$folder->isDeletable() || $folder->getDirectoryListing() !== []) {
					$kept[] = $dir;
					continue;
				}
				NodeAccess::run(fn () => NodeAccess::mutate(fn () => $folder->delete(), $this->context->visibilityGuard));
				$this->context->reorganization->assertPathsVisible($root, [$dir]);
				$removed[] = $dir;
			}
			$this->context->reorganization->assertUndoVisible($root, $stored);
			return [$removed, $kept];
		});
		$store->markUndone($batchId, $userId, $now);
		return [
			'batch_id' => $batchId,
			'undone' => $undone,
			'removed_dirs' => $removed,
			'kept_dirs' => $kept,
			'conflicts' => [],
		] + self::unsettled($stored->uncertain()) + FolderMoves::receipt($checked);
	}

	/**
	 * @param string $userId authenticated user
	 * @param int $batchId batch to undo
	 * @param BatchStore $store where the batch is recorded
	 * @param int $now current time
	 * @return array{Batch, Batch} the batch as recorded, and with only the moves an undo may still try
	 * @throws ToolFailure when the batch is not this user's, is gone, or was already undone
	 */
	private function open(string $userId, int $batchId, BatchStore $store, int $now): array {
		$batch = $store->find($batchId, $userId);
		// A batch of somebody else and one past its lifetime answer the same way, so nothing leaks about
		// which ids ever existed.
		if ($batch === null || $batch->createdAt < $now - BatchStore::LIFETIME_SECONDS) {
			throw new ToolFailure(ReorganizationMessages::batchNotFound());
		}
		if ($batch->isUndone()) {
			throw new ToolFailure(ReorganizationMessages::batchAlreadyUndone());
		}
		return [$batch, $batch->pending()];
	}

	/**
	 * Everything that can stop the undo. The conflicts come last: they carry paths and reasons, and none may be published
	 * for a hidden item or beside a folder that is not proved.
	 *
	 * @param Folder $root the user's folder
	 * @param Batch $stored batch as recorded
	 * @param Batch $batch the same with only the moves to undo
	 * @param string $userId authenticated user
	 * @return array{list<array{from:string, to:string, id:int, state:string, items:int}>, list<array{from:string, to:string, reason:string}>} folders proved and conflicts found
	 * @throws ToolFailure when an item is hidden or a folder is not proved
	 */
	private function examine(Folder $root, Batch $stored, Batch $batch, string $userId): array {
		$this->context->folderMoves->assertConfigured();
		$this->context->reorganization->assertUndoVisible($root, $stored);
		$folderChecks = $this->checkFolders($root, $batch);
		$conflicts = $this->context->reorganization->undoConflicts($root, $batch, $userId);
		try {
			$types = (new FileTypePreflight($this->context))->moves($root, $batch->moves, $this->context->policy()->snapshot(), true);
			$conflicts = array_merge($conflicts, $types);
		} catch (\OCA\Mcp\Access\FileTypes\FileWritePolicyUnavailable $e) {
			$conflicts[] = ['from' => '', 'to' => '', 'reason' => $e->getMessage()];
		}
		return [$folderChecks, $conflicts];
	}

	/** @param list<array{from:string, to:string}> $moves moves an undo may already have put back @return array{uncertain?:list<array{from:string, to:string}>} field of the plan and the receipt, none without them */
	private static function unsettled(array $moves): array {
		return $moves === [] ? [] : ['uncertain' => array_map(static fn (array $move): array => ['from' => $move['from'], 'to' => $move['to']], $moves)];
	}

	/** @param Folder $root the user's folder @param array{from:string, to:string, toId:int} $move move that failed on its way back @return bool whether Nextcloud still shows the item where the batch left it and nothing where it came from */
	private function untouched(Folder $root, array $move): bool {
		try {
			return (int)$root->get(ltrim($move['to'], '/'))->getId() === $move['toId'] && !$root->nodeExists(ltrim($move['from'], '/'));
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Proves the folders that would go back to another directory. One that may not go back is not read: it is a conflict,
	 * described after this check.
	 *
	 * @param Folder $root the user's folder
	 * @param Batch $batch batch already checked for hidden items
	 * @return list<array{from:string, to:string, id:int, state:string, items:int}> one entry per folder that needed proof
	 * @throws FolderMoveRefused when one of them is not proved
	 */
	private function checkFolders(Folder $root, Batch $batch): array {
		$moves = array_map(static fn (array $move): array => ['from' => $move['to'], 'to' => $move['from']], $batch->moves);
		return $this->context->folderMoves->checkAll($root, $moves, function (int $index) use ($root, $batch): ?Node {
			try {
				$this->context->writable($root, $batch->moves[$index]['to']);
			} catch (ToolFailure) {
				return null;
			}
			return $this->context->reorganization->wayBack($root, $batch, $batch->moves[$index]);
		});
	}

	/**
	 * The plan of `files_undo_batch`: what would go back, what would be removed and what blocks the undo.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param int $batchId batch to undo
	 * @param BatchStore $store where the batch is recorded
	 * @param int $now current time
	 * @return array<string, mixed>
	 * @throws ToolFailure when the batch is not this user's, is gone, or was already undone
	 */
	public function planUndoBatch(Folder $root, string $userId, int $batchId, BatchStore $store, int $now): array {
		[$stored, $batch] = $this->open($userId, $batchId, $store, $now);
		[$folderChecks, $conflicts] = $this->examine($root, $stored, $batch, $userId);
		$crossStorage = array_filter($batch->moves, static fn (array $move): bool => ($move['crossStorage'] ?? false) === true) !== [];
		[$removed, $kept] = $crossStorage ? [[], $batch->dirs] : $this->context->reorganization->emptyDirs($root, $batch);
		return [
			'action' => 'files_undo_batch',
			'batch_id' => $batchId,
			'count' => count($batch->moves),
			'undo' => array_map(
				static fn (array $move): array => ['to' => $move['to'], 'from' => $move['from']],
				array_reverse($batch->moves),
			),
			'removed_dirs' => $removed,
			'kept_dirs' => $kept,
			'conflicts' => $conflicts,
			'ok' => $conflicts === [],
			'recoverable' => !$crossStorage,
			'message' => $crossStorage ? \OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages::cannotUndo() : ReorganizationMessages::planUndoBatch(),
		] + ($crossStorage ? ['undoSupported' => false] : []) + self::unsettled($stored->uncertain()) + FolderMoves::receipt($folderChecks)
			+ $this->context->folderMoves->approval('files_undo_batch', $userId, [$batchId], $conflicts === [] ? $folderChecks : []);
	}

}
