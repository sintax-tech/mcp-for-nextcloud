<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Access\Policy\{PolicyOutbox, PolicyUnavailable, ScopeInactive};
use OCA\Mcp\Access\Policy\Transactions\{PolicyExecution, PolicyExecutionContract};
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Db\{GroupResourceScopeMapper, IdentityKey, PolicyEventsMapper};

/** One focused participant in the policy writer's existing transaction, mutex, revision CAS and outbox. */
final class GroupScopeWriter implements GroupScopeWriterContract {
	/**
	 * @param PolicyExecutionContract $execution Shared transaction entry points, not a second engine.
	 * @param GroupResourceScopeMapper $scopes Group-only persistence on that connection.
	 * @param GroupScopeSource|null $source Native directory admission; unavailable is never permissive.
	 * @param GroupScopeActivation $activation Code-defined family barrier; open only for integrated group scope consumers.
	 */
	public function __construct(
		private PolicyExecutionContract $execution,
		private GroupResourceScopeMapper $scopes,
		private ?GroupScopeSource $source,
		private GroupScopeActivation $activation = new GroupScopeActivation(),
	) {}

	/** {@inheritDoc} */
	public function setGroupResourceScope(string $expectedRevision, string $actor, string $gid, string $module, ?array $items): array {
		return $this->commit($expectedRevision, $actor, $gid, $module, $items, null);
	}

	/**
	 * Called only by the receipt loader after checking owner, expiry and exact revision; does not issue a new receipt.
	 * @param string $expectedRevision Revision named by the validated receipt.
	 * @param string $actor Administrator owning that receipt.
	 * @param string $receiptId Validated receipt event ID.
	 * @param array{gid:string,module:string,before:?array,after:?array} $change Validated original change.
	 * @return array{revision:string,changed:bool,receiptId:?string} Result over the same policy transaction.
	 */
	public function restoreChange(string $expectedRevision, string $actor, string $receiptId, array $change): array {
		GroupScopePayload::receipt($actor, '0', '1', $change);
		if (!PolicyEventsMapper::validId($receiptId)) { throw new \InvalidArgumentException('Invalid group receipt'); }
		return $this->commit($expectedRevision, $actor, $change['gid'], $change['module'], $change['before'], $receiptId);
	}

	/**
	 * @param string $expected Required policy revision.
	 * @param string $actor Administrator UID.
	 * @param string $gid Target GID.
	 * @param string $module Registered family.
	 * @param list<string>|null $items New set, or absence.
	 * @param string|null $undoOf Validated receipt being undone, if any.
	 * @return array{revision:string,changed:bool,receiptId:?string} Durable result or an honest uncertain failure.
	 */
	private function commit(string $expected, string $actor, string $gid, string $module, ?array $items, ?string $undoOf): array {
		IdentityKey::user($actor);
		IdentityKey::group($gid);
		ScopeFamilies::for($module);
		if (!$this->activation->isActive($module)) { throw new ScopeInactive('Group resource scope is not active for this module'); }
		$items = $items === null ? null : GroupScope::normalize($module, $items);
		$source = $this->source ?? throw new PolicyUnavailable('Group scope source unavailable');
		$receiptId = null;
		// GID is never in the user cache list. Directory work stays outside the mutex on every engine attempt.
		$result = $this->execution->runAdmin($expected, [], fn () => $source->assertWritable($gid, $items === null || $undoOf !== null),
			function ($snapshot, array $current, string $commandId, PolicyOutbox $outbox) use ($actor, $gid, $module, $items, $undoOf, &$receiptId): bool {
				$receiptId = null;
				$revision = PolicyExecution::next($current['revision']);
				try {
					$before = $this->scopes->forModule($gid, $module)?->items;
					if ($before === $items) { return false; }
					$this->scopes->replace($gid, $module, $items, $revision);
				} catch (\UnexpectedValueException $e) { throw new PolicyUnavailable('Invalid stored group scope', previous: $e); }
				$change = ['gid' => $gid, 'module' => $module, 'before' => $before, 'after' => $items];
				if ($undoOf === null) {
					$receiptId = $outbox->add(PolicyEventsMapper::KIND_RECEIPT, GroupScopePayload::receipt($actor, $current['revision'], $revision, $change));
				}
				$outbox->add(PolicyEventsMapper::KIND_AUDIT, GroupScopePayload::audit($actor, $current['revision'], $revision, $receiptId, $undoOf, $undoOf === null ? [] : [$change]));
				return true;
			});
		return ['revision' => $result['revision'], 'changed' => $result['changed'], 'receiptId' => $receiptId];
	}
}
