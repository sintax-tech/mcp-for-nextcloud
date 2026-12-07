<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use Closure;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use InvalidArgumentException;
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyOutbox, PolicyUnavailable, ScopeInactive};
use OCA\Mcp\Access\Policy\Transactions\{PolicyExecution, PolicyExecutionContract};
use OCA\Mcp\Db\{IdentityKey, PolicyEventsMapper};
use Throwable;

/** Calendar participant in the existing policy mutex/CAS/outbox, without another transaction or native I/O under lock. */
final class EventRuleTransaction {
	/** @param PolicyExecutionContract $execution Existing shared PolicyWriter execution facade.
	 * @param EventRuleConfig $config Official app config using that engine's connection.
	 * @param EventRuleActivation $activation Closed until every enforcement consumer is ready.
	 * @param ITimeFactory|null $time Mandatory active-participant clock; null is admitted only for a closed discovery fixture.
	 */
	public function __construct(private PolicyExecutionContract $execution, private EventRuleConfig $config,
		private EventRuleActivation $activation = new EventRuleActivation(), private ?ITimeFactory $time = null) {}

	/** @param string $expected Canonical revision. @param string $actor Authenticated actor supplied by the owning adapter.
	 * @param Closure(array,string):mixed $prepare Native admission outside the mutex; no persistence.
	 * @param Closure(?string,string,mixed,?string,int):EventRuleChange $mutate Local complete mutation using the stable command ID.
	 * @param string|null $undoOf Original validated receipt, only for exact undo actions.
	 * @return array{revision:string,changed:bool,receiptId:?string} Opaque commit metadata without private snapshots.
	 * @throws ScopeInactive|PolicyConflict|PolicyUnavailable|EventRuleLimit For a closed barrier, CAS, storage or capacity refusal.
	 * @throws InvalidArgumentException Uniform local admission refusal without content or exception chains.
	 */
	public function commit(string $expected, string $actor, Closure $prepare, Closure $mutate, ?string $undoOf = null): array {
		if (!$this->activation->isActive()) { throw new ScopeInactive('Event exclusions are not active'); }
		try {
			IdentityKey::user($actor);
			$receiptId = null;
			$result = $this->execution->runAdmin($expected, [], $prepare,
				function ($prepared, array $current, string $commandId, PolicyOutbox $outbox) use ($actor, $mutate, $undoOf, &$receiptId): bool {
					$receiptId = null;
					$before = $this->config->read();
					$now = $this->time?->getTime() ?? throw new PolicyUnavailable('Event policy clock unavailable');
					$document = new EventRuleDocument(EventRuleRegistry::calendar());
					$value = $document->decode($before);
					$live = array_values(array_filter($value['admissionRefs'], static fn ($ref): bool => $ref->createdAt + ReceiptRestorer::RECEIPT_TTL > $now));
					$prunedAt = count($live) !== count($value['admissionRefs']) ? $now : null;
					$currentRaw = $prunedAt === null ? $before : $document->encode($value['rules'], $live);
					$change = $mutate($currentRaw, $commandId, $prepared, $before, $now);
					if (!$change instanceof EventRuleChange) { throw new InvalidArgumentException(); }
					if ($change->raw === $currentRaw) { return false; }
					$revision = PolicyExecution::next($current['revision']);
					$update = in_array($change->action, EventRulePayload::UPDATES, true);
					if ($update && $undoOf !== null) { throw new InvalidArgumentException(); }
					$changes = [EventRulePayload::auditChange($before, $change->raw, $now)];
					if ($update) {
						$receipt = EventRulePayload::receipt($actor, $change->action, $current['revision'], $revision, $before, $change->raw, $prunedAt);
						$receiptId = $outbox->add(PolicyEventsMapper::KIND_RECEIPT, $receipt);
					}
					$audit = EventRulePayload::audit($actor, $change->action, $current['revision'], $revision, $receiptId, $undoOf, $update ? [] : $changes);
					$outbox->add(PolicyEventsMapper::KIND_AUDIT, $audit);
					$this->config->write($change->raw);
					return true;
				});
			return ['revision' => $result['revision'], 'changed' => $result['changed'], 'receiptId' => $receiptId];
		} catch (PolicyUnavailable $error) { throw new PolicyUnavailable('Event policy storage unavailable', $error->uncertain); }
		catch (PolicyConflict|EventRuleLimit $error) { throw $error; }
		catch (InvalidArgumentException $error) {
			$message = in_array($error->getMessage(), ['Event rule unavailable', 'Event reference unavailable'], true) ? $error->getMessage() : 'Event rule unavailable';
			throw new InvalidArgumentException($message);
		} catch (Throwable) { throw new PolicyUnavailable('Event policy storage unavailable'); }
	}

	/** @return array{revision:string,raw:?string} One complete policy snapshot read under the existing mutex, without revision mutation.
	 * @throws PolicyUnavailable For an unusable engine, corrupt config or uncertain read.
	 */
	public function snapshot(): array {
		try {
			$value = null;
			$this->execution->runInternal([], static fn () => null, function ($prepared, array $current) use (&$value): bool {
				$value = ['revision' => $current['revision'], 'raw' => $this->config->read()];
				return false;
			});
			return $value ?? throw new PolicyUnavailable();
		} catch (PolicyUnavailable $error) { throw new PolicyUnavailable('Event policy storage unavailable', $error->uncertain); }
		catch (Throwable) { throw new PolicyUnavailable('Event policy storage unavailable'); }
	}
}
