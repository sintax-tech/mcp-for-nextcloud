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
use OCA\Mcp\Modules\Files\Reorganization\MovePlanner;
use OCA\Mcp\Platform\FileAccess\FileNameTaken;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\Node;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotPermittedException;
use OCP\Lock\LockedException;

/** Dedicated ordered batch move planning and execution, with complete type preflight before effects. */
final class MoveBatchHandler {
	/** @param CopyMoveContext $context Native inspection, policy and locking services. */
	public function __construct(private CopyMoveContext $context) {
	}

	/**
	 * Validates an ordered batch of folder creations and moves, then runs it. The plan is always rebuilt
	 * here, so a stale plan can never run. A plan that touches shared nodes is returned as a confirmation
	 * until `$confirmedShared` is set; the caller decides whether the user has already said yes. The run
	 * stops at the first failure and records what it did so the batch can be undone.
	 *
	 * A batch whose plan is not ok is refused rather than partly run: the user approved a plan, and
	 * quietly dropping the item that conflicts would leave a state neither they nor the agent asked for.
	 *
	 * If a privacy hook hides a result, the batch is recorded but the generic refusal omits its batch_id.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param list<array{from:string, to:string}> $moves requested moves
	 * @param list<string> $mkdirs folders to create before moving
	 * @param bool $confirmedShared whether the caller passed confirm_shared; without it a plan touching shared
	 *                              nodes comes back as a confirmation instead of running
	 * @param MovePlanner $planner the plan builder
	 * @param BatchStore $store where a run batch is recorded
	 * @param int $now current time
	 * @param string|null $planState plan_state of the approved plan, needed only when a folder had to be checked
	 * @return array<string, mixed> the plan merged with the shared-node confirmation, or the outcome of the run
	 * @throws \InvalidArgumentException for a malformed path
	 * @throws ToolFailure when the plan is not ok, or the run itself failed
	 */
	public function batch(
		Folder $root,
		string $userId,
		array $moves,
		array $mkdirs,
		bool $confirmedShared,
		MovePlanner $planner,
		BatchStore $store,
		int $now,
		?string $planState = null,
	): array {
		$result = $planner->plan($root, $userId, $moves, $mkdirs);
		if (!$result->isOk()) {
			// A folder the batch cannot create is an item without permission too: nothing of the list runs.
			$refusedDirs = array_filter($result->plan['mkdirs'], static fn (array $dir): bool => isset($dir['reason']));
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages::batchNotOk(
				count($result->plan['conflicts']),
				count($result->plan['denied']) + count($refusedDirs),
			));
		}
		$this->context->folderMoves->assertApproved($this->approval($userId, $moves, $mkdirs, $result), $planState,
			fn (): array => $this->planBatch($root, $userId, $moves, $mkdirs, $planner));
		if ($result->confirmation !== null && !$confirmedShared) {
			// The plan travels with the confirmation: the agent shows the user the same list either way.
			return array_merge($result->confirmation, $result->plan);
		}
		$created = $this->context->reorganization->createFolders($root, $mkdirs);
		$moved = [];
		$checked = [];
		foreach ($result->planned as $index => $item) {
			$check = null;
			$uncertain = false;
			try {
				$check = $this->context->reorganization->inspect($root, $item['from'], $item['to'], userId: $userId);
				$folder = $this->context->folderMove($root, $check->source, $check->to, $result->plan['folderChecks'] ?? []);
				$movedNode = $this->move($root, $userId, $check, $folder, $uncertain);
				// Until it is listed, a failure would leave a moved item without a record.
				$uncertain = true;
				$moved[] = ['from' => $item['from'], 'to' => $check->to, 'toId' => (int)$movedNode->getId()]
					+ ($check->crossStorage ? ['crossStorage' => true, 'undoSupported' => false] : []);
				$this->context->visibilityGuard?->assertVisible($movedNode);
				$folder->confirm($movedNode);
				if (($content = $folder->content()) !== null) {
					$checked[] = FolderMoves::entry($item['from'], $check->to, (int)$movedNode->getId(), $content);
				}
			} catch (\Throwable $e) {
				$failure = $e instanceof ToolFailure ? $e->getMessage() : \OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages::moveFailed();
				$batchId = $store->insert(new Batch(null, $userId, $now, $moved, $created, null));
				UncertainWriteFailure::after(fn () => $this->context->reorganization->assertUndoVisible($root, new Batch(null, $userId, $now, $result->planned, $created, null)));
				return ($moved === [] && $created === [] && !$uncertain ? ['outcome' => 'refused'] : []) + [
					'batch_id' => $batchId,
					'moved' => $moved,
					'created_dirs' => $created,
					'failed' => ['from' => $item['from'], 'to' => $item['to'], 'reason' => $failure, 'uncertain' => $uncertain]
						+ ($check?->crossStorage ? CrossStorageOutcome::failed($root, $item['from'], $item['to'], $this->context->reorganization) : []),
					'not_attempted' => array_slice($result->planned, $index + 1),
				] + FolderMoves::receipt($checked);
			}
		}
		$batchId = $store->insert(new Batch(null, $userId, $now, $moved, $created, null));
		UncertainWriteFailure::after(fn () => $this->context->reorganization->assertUndoVisible($root, new Batch(null, $userId, $now, $result->planned, $created, null)));
		return [
			'batch_id' => $batchId,
			'moved' => $moved,
			'created_dirs' => $created,
			'undos' => ($result->plan['undoSupported'] ?? true) ? count($moved) : 0,
		] + FolderMoves::receipt($checked);
	}

	/**
	 * Runs one move and tells a refusal, which comes before the effect, from a failure that may have followed it.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param Inspection $check the item, checked right before
	 * @param FolderMoveOperation $folder content proof of a folder that changes directory
	 * @param bool $uncertain set when the item may have been moved, whole or in part
	 * @return Node the moved node
	 * @throws ToolFailure when the locks, the policy, the destination or the storage refuse it
	 */
	private function move(Folder $root, string $userId, Inspection $check, FolderMoveOperation $folder, bool &$uncertain): Node {
		return NodeAccess::run(function () use ($root, $userId, $check, $folder, &$uncertain): Node {
			$asked = false;
			try {
				// Not an arrow function around it: that would keep its own copy of the mark.
				$move = function () use ($root, $check, $folder, &$asked): Node {
					$asked = true;
					return $this->context->moveTo($root, $check->source, $check->to, $folder);
				};
				return $this->context->locked(fn (): Node => $this->context->policy()->write($check->source, $check->to, $move), $check->source, $userId);
			} catch (ToolFailure|PolicyUnavailable $e) {
				// Between storages a move is a copy and a removal, so only a taken name or a folder kept in place proves that nothing changed.
				$uncertain = $e instanceof PartialWriteFailure || ($asked && $check->crossStorage && !$e instanceof FileNameTaken && !$e instanceof FolderMoveRefused);
				throw $e;
			} catch (\Throwable $e) {
				$uncertain = $check->crossStorage || !($e instanceof LockedException || $e instanceof NotPermittedException
					|| $e instanceof ForbiddenException || $e instanceof NotEnoughSpaceException);
				throw $e;
			}
		});
	}

	/**
	 * The plan of `files_move_batch`: the ordered list the user approved, with everything that blocks it.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param list<array{from:string, to:string}> $moves requested moves
	 * @param list<string> $mkdirs folders the batch would create
	 * @param MovePlanner $planner the plan builder
	 * @return array<string, mixed>
	 */
	public function planBatch(Folder $root, string $userId, array $moves, array $mkdirs, MovePlanner $planner): array {
		$result = $planner->plan($root, $userId, $moves, $mkdirs);
		$plan = $result->plan;
		unset($plan['dryRun']);
		return [
			'action' => 'files_move_batch',
			'order' => array_map(static fn (array $item): array => ['from' => $item['from'], 'to' => $item['to']], $moves),
			'undo' => ($result->plan['undoSupported'] ?? true) ? 'files_undo_batch with the batch_id the run returns' : \OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages::cannotUndo(),
			'requiresSharedConfirmation' => $result->confirmation !== null,
			'message' => \OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages::planBatch(),
		] + $this->approval($userId, $moves, $mkdirs, $result) + $plan;
	}

	/**
	 * @param string $userId authenticated user
	 * @param list<array{from:string, to:string}> $moves requested moves
	 * @param list<string> $mkdirs folders the batch would create
	 * @param MovePlan $result plan with the folders it checked
	 * @return array{plan_state?:string} what binds the approval, none for a refused plan or one without checked folders
	 */
	private function approval(string $userId, array $moves, array $mkdirs, MovePlan $result): array {
		return $this->context->folderMoves->approval('files_move_batch', $userId, [$moves, $mkdirs], $result->isOk() ? $result->plan['folderChecks'] ?? [] : []);
	}

}
