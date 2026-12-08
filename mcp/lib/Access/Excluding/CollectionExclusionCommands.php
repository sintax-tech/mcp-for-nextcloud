<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use Closure;
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyOutbox, PolicyUnavailable, ScopeInactive};
use OCA\Mcp\Access\Policy\Transactions\{PolicyExecution, PolicyExecutionContract};
use OCA\Mcp\Db\{IdentityKey, PolicyEventsMapper};
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/** Administrative participant in the existing policy mutex, revision CAS, transaction and outbox. */
final class CollectionExclusionCommands {
	private CollectionExclusionConfig $config;

	/**
	 * @param PolicyExecutionContract $execution Shared engine; never a separate transaction.
	 * @param IAppConfig $config Official app config on that engine connection.
	 * @param ITimeFactory $time Rule creation clock, never a content or synchronization timestamp.
	 * @param CollectionExclusionActivation $activation Closed until every consumer enforces the rules.
	 * @param CollectionResources|null $resources Native metadata-only admission, required for additions.
	 */
	public function __construct(private PolicyExecutionContract $execution, IAppConfig $config, private ITimeFactory $time,
		private CollectionExclusionActivation $activation = new CollectionExclusionActivation(), private ?CollectionResources $resources = null) {
		$this->config = new CollectionExclusionConfig($config);
	}

	/** @param string $expected Canonical revision. @param string $actor Administrator UID.
	 * @param CollectionIdentity $identity Native collection to exclude.
	 * @return array{revision:string,changed:bool,receiptId:?string} Durable result or unchanged no-op.
	 * @throws ScopeInactive|PolicyUnavailable When enforcement or native admission is unavailable.
	 */
	public function add(string $expected, string $actor, CollectionIdentity $identity): array {
		return $this->commit($expected, $actor, function () use ($actor, $identity): void {
			($this->resources ?? throw new PolicyUnavailable('Collection admission unavailable'))->assertSelectable($actor, $identity);
		}, function (?string $raw, string $commandId) use ($identity): ?string {
			$document = $raw === null ? ['v' => 1, 'rules' => []] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
			foreach ($document['rules'] as $rule) {
				if ($rule['kind'] === $identity->kind && $rule['resourceId'] === $identity->resourceId) { return $raw; }
			}
			$document['rules'][] = ['ruleId' => $commandId, 'kind' => $identity->kind,
				'resourceId' => $identity->resourceId, 'createdAt' => $this->time->getTime()];
			return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		});
	}

	/** @param string $expected Canonical revision. @param string $actor Administrator UID.
	 * @param string $ruleId Opaque rule ID; removing an orphan does not require its native collection to exist.
	 * @return array{revision:string,changed:bool,receiptId:?string} Durable result or unchanged no-op.
	 */
	public function remove(string $expected, string $actor, string $ruleId): array {
		return $this->commit($expected, $actor, static fn () => null, static function (?string $raw) use ($ruleId): ?string {
			if ($raw === null) { return null; }
			$document = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
			$rules = array_values(array_filter($document['rules'], static fn (array $rule): bool => $rule['ruleId'] !== $ruleId));
			if (count($rules) === count($document['rules'])) { return $raw; }
			$document['rules'] = $rules;
			return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		});
	}

	/** @param string $expected Receipt's exact revision. @param string $actor Validated owning administrator.
	 * @param string $receiptId Validated receipt ID. @param array{key:string,before:?string,after:?string} $change Validated snapshot pair.
	 * @return array{revision:string,changed:bool,receiptId:?string} Restoration, without issuing another receipt.
	 * @throws PolicyConflict When current raw presence/value differs from the receipt's after state.
	 */
	public function restoreChange(string $expected, string $actor, string $receiptId, array $change): array {
		CollectionExclusionReceipt::receipt($actor, '0', '1', $change['before'], $change['after']);
		if (($change['key'] ?? null) !== CollectionExclusionStore::CONFIG_KEY || !PolicyEventsMapper::validId($receiptId)) {
			throw new \InvalidArgumentException('Invalid collection undo');
		}
		return $this->commit($expected, $actor, static fn () => null, static function (?string $raw) use ($change): ?string {
			if ($raw !== $change['after']) { throw new PolicyConflict(); }
			return $change['before'];
		}, $receiptId);
	}

	/** @param string $expected Required revision. @param string $actor Administrator UID.
	 * @param Closure $prepare Native work outside the mutex. @param Closure(?string,string):?string $mutate Local pure snapshot change.
	 * @param string|null $undoOf Validated original receipt, if restoring.
	 * @return array{revision:string,changed:bool,receiptId:?string} Same transaction's durable outcome.
	 */
	private function commit(string $expected, string $actor, Closure $prepare, Closure $mutate, ?string $undoOf = null): array {
		if (!$this->activation->isActive()) { throw new ScopeInactive('Collection exclusions are not active'); }
		IdentityKey::user($actor);
		$receiptId = null;
		$result = $this->execution->runAdmin($expected, [], $prepare,
			function ($snapshot, array $current, string $commandId, PolicyOutbox $outbox) use ($actor, $mutate, $undoOf, &$receiptId): bool {
				$receiptId = null;
				$before = $this->config->read();
				$after = $mutate($before, $commandId);
				if ($before === $after) { return false; }
				$revision = PolicyExecution::next($current['revision']);
				$payload = CollectionExclusionReceipt::receipt($actor, $current['revision'], $revision, $before, $after);
				$this->config->write($after);
				if ($undoOf === null) { $receiptId = $outbox->add(PolicyEventsMapper::KIND_RECEIPT, $payload); }
				$outbox->add(PolicyEventsMapper::KIND_AUDIT, CollectionExclusionReceipt::audit($actor, $current['revision'], $revision,
					$receiptId, $undoOf, $undoOf === null ? [] : $payload['changes']));
				return true;
			});
		return ['revision' => $result['revision'], 'changed' => $result['changed'], 'receiptId' => $receiptId];
	}
}
