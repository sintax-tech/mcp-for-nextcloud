<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Access\Visibility\HiddenTagAssignments;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Integration\ExclusiveFolderMove;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Lock\ILockingProvider;

/**
 * The folder moves of D7: which ones need their content proved, the check of the plan and the approval it is bound to.
 *
 * files_move, files_move_batch and files_undo_batch share it. {@see FolderMoveOperation} makes the definitive check.
 */
final class FolderMoves {
	/**
	 * @param FolderContentScan $scan complete content check
	 * @param ExclusiveFolderMove $native native lock and mount limits
	 * @param HiddenTagAssignments $assignments direct tags by recorded file id
	 * @param PlanState $states signer of the approved state
	 * @param FilesAccessGuard|null $guard visibility policy of the operation
	 */
	public function __construct(private FolderContentScan $scan, private ExclusiveFolderMove $native,
		private HiddenTagAssignments $assignments, private PlanState $states, private ?FilesAccessGuard $guard = null) {
	}

	/** @return void @throws ToolFailure the generic not found, when the exclusion setting cannot be read */
	public function assertConfigured(): void {
		if ($this->guard !== null && !$this->guard->isConfigurationValid()) {
			throw new ToolFailure(CommonMessages::notFound());
		}
	}

	/**
	 * Checks a folder before its move, with its path locked against a rename or removal meanwhile. Children can still
	 * arrive under a shared lock, which is why the move checks again under the exclusive one.
	 *
	 * @param Folder $root the user's folder
	 * @param Node $source node already authorized for this move
	 * @param string $to destination path, user-relative
	 * @param int $limit most items accepted inside
	 * @return FolderContent|null what it holds, null when the move needs no proof
	 * @throws FolderMoveRefused when an item is excluded or something cannot be checked
	 */
	public function check(Folder $root, Node $source, string $to, int $limit = ReorganizationLimits::NODES): ?FolderContent {
		if (!FolderExposureGate::changesParent($root, $source, $to, $this->guard)) {
			return null;
		}
		if (!$source instanceof Folder) {
			throw FolderMoveRefused::unproved();
		}
		// First of all: listing a folder with a mount inside may create a folder there.
		if (!$this->native->provable($source, rtrim($root->getPath(), '/') . '/' . ltrim($to, '/'))) {
			throw FolderMoveRefused::unproved();
		}
		$source->lock(ILockingProvider::LOCK_SHARED);
		try {
			return $this->scan->read($source, $limit);
		} finally {
			$source->unlock(ILockingProvider::LOCK_SHARED);
		}
	}

	/**
	 * Checks every folder of a batch before any effect; the ceiling counts the items of all of them together.
	 *
	 * @param Folder $root the user's folder
	 * @param list<array{from:string, to:string}> $moves moves in the direction they would run
	 * @param callable(int): ?Node $admit authorized source of the move at that position, null when its own checks refuse it and report it
	 * @return list<array{from:string, to:string, id:int, state:string, items:int}> one entry per folder that needed proof
	 * @throws FolderMoveRefused when one folder is not proved, for the whole batch, without naming it and after reading them all
	 */
	public function checkAll(Folder $root, array $moves, callable $admit): array {
		$this->assertConfigured();
		if (!FolderExposureGate::active($this->guard)) {
			return [];
		}
		$checks = [];
		$left = ReorganizationLimits::NODES;
		$refused = null;
		foreach ($moves as $index => $move) {
			$source = $admit($index);
			try {
				$content = $source === null ? null : $this->check($root, $source, $move['to'], $left);
			} catch (FolderMoveRefused $failure) {
				$refused ??= $failure;
				$left -= $failure->scanned();
				continue;
			}
			if ($content !== null) {
				$left -= $content->items();
				$checks[] = self::entry($move['from'], $move['to'], (int)$source->getId(), $content);
			}
		}
		return $refused === null ? $checks : throw $refused;
	}

	/** @param string $from source path @param string $to destination path @param int $id folder id @param FolderContent $content what was found @return array{from:string, to:string, id:int, state:string, items:int} one checked folder */
	public static function entry(string $from, string $to, int $id, FolderContent $content): array {
		return ['from' => $from, 'to' => $to, 'id' => $id, 'state' => $content->state(), 'items' => $content->items()];
	}

	/** @param list<array{from:string, to:string, id:int, state:string, items:int}> $checks folders proved under their lock and after the move @return array{folderChecks?:list<array<string, mixed>>, folderCheckLimit?:string} fields of a batch or undo, none without checked folders */
	public static function receipt(array $checks): array {
		return $checks === [] ? [] : ['folderChecks' => $checks, 'folderCheckLimit' => FolderMoveMessages::limit()];
	}

	/** @param list<array{id:int, state:string}> $checks folders of the approved plan @return FolderMoveApproval what the moves of this run are held to, to be asked for right after {@see self::assertApproved()} */
	public function approved(array $checks): FolderMoveApproval {
		return new FolderMoveApproval(array_column($checks, 'state', 'id'), FolderMoveApproval::tagsOf($this->guard));
	}

	/**
	 * @param Folder $root the user's folder
	 * @param Node $source node about to move
	 * @param string $to destination path, user-relative
	 * @param string $target the same destination, absolute
	 * @param FolderMoveApproval $approval what the approved plan checked; an exclusion activated or removed after it stops the move
	 * @return FolderMoveOperation the check around its native move
	 * @throws FolderMoveRefused when the folder needs a proof the person was not told about, or no longer the one they approved
	 */
	public function operation(Folder $root, Node $source, string $to, string $target, FolderMoveApproval $approval): FolderMoveOperation {
		$applies = FolderExposureGate::changesParent($root, $source, $to, $this->guard);
		$covered = $approval->covers((int)$source->getId());
		if ($applies && (!$covered || !$source instanceof Folder)) {
			throw FolderMoveRefused::unproved();
		}
		if ($covered && !$applies) {
			throw FolderMoveRefused::changed();
		}
		return new FolderMoveOperation($this->native, $this->scan, $this->assignments, $this->guard, $approval, $root, $applies ? $source : null, $target);
	}

	/**
	 * What binds the approval: the call, each folder with what it holds (empty or not, without the count) and the
	 * excluded tags. An exclusion set up or changed after the plan therefore needs a new one.
	 *
	 * @param string $tool tool of the plan
	 * @param string $userId authenticated user
	 * @param array<string, mixed> $effect arguments that change the effect
	 * @param list<array{from:string, to:string, id:int, state:string, items:int}> $checks folders that needed proof
	 * @return array{plan_state?:string} the field of the plan, none when no folder needed proof
	 */
	public function approval(string $tool, string $userId, array $effect, array $checks): array {
		if ($checks === []) {
			return [];
		}
		return [PlanState::ARGUMENT => $this->states->of($tool, $userId, [
			'effect' => $effect,
			'folders' => array_map(static fn (array $check): array => array_diff_key($check, ['items' => true]), $checks),
			'tags' => FolderMoveApproval::tagsOf($this->guard),
		])];
	}

	/**
	 * @param array{plan_state?:string} $expected {@see self::approval()} of the state found now
	 * @param string|null $given plan_state of the confirmed call
	 * @param callable(): array<string, mixed> $plan the plan of the state found now
	 * @return void
	 * @throws PlanChanged when a folder needs proof and the call does not carry the approval of this state, or the call carries one and no folder needs proof any more
	 */
	public function assertApproved(array $expected, ?string $given, callable $plan): void {
		if ($expected === [] ? $given === null : PlanState::matches($expected[PlanState::ARGUMENT], [PlanState::ARGUMENT => $given])) {
			return;
		}
		$fresh = $plan();
		throw new PlanChanged(['warnings' => [['message' => FolderMoveMessages::planChanged()], ...($fresh['warnings'] ?? [])]] + $fresh);
	}
}
