<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCA\Mcp\Modules\Files\Reorganization\CopyMoveContext;
use OCA\Mcp\Modules\Files\Reorganization\MoveConflict;
use OCA\Mcp\Modules\Files\Reorganization\FolderExposureGate;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages;

/** Owns files_move planning and confirmation, preserving native authorization and receipts. */
final class MoveHandler {
	/** @param CopyMoveContext $context Shared native checks and final destination policy. */
	public function __construct(private CopyMoveContext $context) {
	}

	/**
	 * Moves or renames a node through the native path, refusing before anything changes when the guards
	 * say no, and reporting afterwards what could be measured.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param string $from source path, user-relative
	 * @param string $to destination path, user-relative
	 * @param string|null $etag ETag the caller read before, null to skip the check
	 * @param bool $confirmedShared whether the caller passed confirm_shared
	 * @return array{from:string, to:string, idBefore:int, idAfter:int, idPreserved:bool, versionsBefore:int|null, versionsAfter:int|null, sharesBefore:int|null, sharesAfter:int|null, access:array<string, mixed>}|array<string, mixed>
	 *   the report, or the shared-write confirmation instead of a report when one is still missing
	 * @throws \InvalidArgumentException for a path with traversal or control characters
	 * @throws ToolFailure for an occupied destination, a stale ETag, a folder into itself or a denied write
	 */
	public function handle(Folder $root, string $userId, string $from, string $to, ?string $etag, bool $confirmedShared): array {
		$check = $this->context->reorganization->inspect($root, $from, $to, $etag, userId: $userId);
		$this->context->policy()->assertProjected($check->source, $check->to);
		FolderExposureGate::assertMove($root, $check->source, $check->to, $this->context->visibilityGuard);
		$this->context->reorganization->assertUnlocked($check->source, $userId);
		if (($payload = $this->context->confirmBoth($check->source, $from, $check->destination, $check->to, $userId, $confirmedShared)) !== null) {
			return $this->context->crossing($check, $userId) + $payload;
		}
		// Everything is read before the move: afterwards the node answers from its new path, and a receipt
		// read too late is a claim about nothing.
		$receipt = $root->getRelativePath($check->source->getPath()) ?? '';
		$idBefore = (int)$check->source->getId();
		$crossPlan = $this->context->crossing($check, $userId);
		$versionsBefore = $check->crossStorage ? $crossPlan['metadataBefore']['versions'] : $this->context->versions($check->source, $userId);
		$sharesBefore = $this->context->report->shares($check->source, $userId);
		try {
			$moved = $this->context->locked(fn (): Node => $this->context->policy()->write($check->source, $check->to, fn (): Node => $this->context->moveTo($root, $check->source, $check->to)), $check->source, $userId);
		} catch (ToolFailure|\OCA\Mcp\Access\Policy\PolicyUnavailable $e) {
			throw $e;
		} catch (\Throwable $e) {
			if (!$check->crossStorage) {
				throw $e;
			}
			return CrossStorageOutcome::failed($root, $receipt, $check->to, $this->context->reorganization, CrossStorageOutcome::reason($e));
		}
		return UncertainWriteFailure::after(fn (): array => $this->moved($check, $moved, $userId, $receipt, $crossPlan, $idBefore, $versionsBefore, $sharesBefore));
	}

	/**
	 * What the move did, read after it.
	 *
	 * @param Inspection $check both ends of the move
	 * @param Node $moved the node in its new place
	 * @param string $userId authenticated user
	 * @param string $from user-relative path before the move
	 * @param array<string, mixed> $crossPlan metadata read before a move between storages
	 * @param int $idBefore id before the move
	 * @param int|null $versionsBefore versions before the move
	 * @param int|null $sharesBefore shares before the move
	 * @return array<string, mixed> the report of {@see self::handle()}
	 * @throws ToolFailure when the item is hidden now
	 */
	private function moved(Inspection $check, Node $moved, string $userId, string $from, array $crossPlan, int $idBefore, ?int $versionsBefore, ?int $sharesBefore): array {
		$this->context->visibilityGuard?->assertVisible($moved);
		$idAfter = (int)$moved->getId();
		$metadataAfter = $check->crossStorage ? $this->context->crossSnapshot($moved, $userId) : [];
		return [
			'from' => $from,
			'to' => $check->to,
			'idBefore' => $idBefore,
			'idAfter' => $idAfter,
			'idPreserved' => $idAfter === $idBefore,
			'versionsBefore' => $versionsBefore,
			'versionsAfter' => $check->crossStorage ? $metadataAfter['versions'] : $this->context->versions($moved, $userId),
			'sharesBefore' => $sharesBefore,
			'sharesAfter' => $this->context->report->shares($moved, $userId),
			'access' => $this->context->access->describe($moved, $userId),
		] + ($check->crossStorage ? ['crossStorage' => true, 'metadataBefore' => $crossPlan['metadataBefore'], 'metadataAfter' => $metadataAfter] : []);
	}

	/**
	 * The plan of `files_move`: where the node goes, what it carries and what still shares it.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param string $from source path, user-relative
	 * @param string $to destination path, user-relative
	 * @param string|null $etag ETag the caller read before, null to skip the check
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException for a path with traversal or control characters
	 * @throws MoveConflict when the destination is taken or the folder would land inside itself
	 * @throws ToolFailure when the source is missing, unreadable, not changeable, or the destination cannot receive
	 */
	public function planMove(Folder $root, string $userId, string $from, string $to, ?string $etag): array {
		$check = $this->context->reorganization->inspect($root, $from, $to, $etag, userId: $userId);
		$this->context->policy()->assertProjected($check->source, $check->to);
		FolderExposureGate::assertMove($root, $check->source, $check->to, $this->context->visibilityGuard);
		$crossPlan = $this->context->crossing($check, $userId);
		return $crossPlan + [
			'action' => 'files_move',
			'from' => $root->getRelativePath($check->source->getPath()) ?? '',
			'to' => $check->to,
			'idBefore' => (int)$check->source->getId(),
			'isDir' => $check->source instanceof Folder,
			'versions' => $check->crossStorage ? $crossPlan['metadataBefore']['versions'] : $this->context->versions($check->source, $userId),
			'access' => $this->context->access->describe($check->source, $userId),
			'shared' => $this->context->sharedOf($userId, $check->source, $check->destination),
			'recoverable' => true,
			'message' => $check->crossStorage ? \OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages::removal() : ReorganizationMessages::planMove(),
		] + ($this->context->locks?->planNotice($check->source, $userId) ?? []);
	}
}
