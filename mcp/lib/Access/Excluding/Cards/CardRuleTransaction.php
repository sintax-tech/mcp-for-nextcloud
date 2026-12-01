<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyOutbox, PolicyUnavailable, ScopeInactive};
use OCA\Mcp\Access\Policy\Transactions\{PolicyExecution, PolicyExecutionContract};
use OCA\Mcp\Db\{IdentityKey, PolicyEventsMapper};
use Throwable;

/** Card participant in the existing policy mutex/CAS/outbox, without another transaction or native I/O under lock. */
final class CardRuleTransaction {
	/** @param PolicyExecutionContract $execution Existing shared PolicyWriter execution facade.
	 * @param CardRuleConfig $config Official app config using that engine's connection.
	 * @param CardRuleActivation $activation Closed until every enforcement consumer is ready.
	 */
	public function __construct(private PolicyExecutionContract $execution, private CardRuleConfig $config,
		private CardRuleActivation $activation = new CardRuleActivation()) {}

	/** @param string $expected Canonical revision. @param string $actor Authenticated actor supplied by the owning adapter.
	 * @param Closure(array,string):mixed $prepare Native admission outside the mutex; no persistence.
	 * @param Closure(?string,string,mixed):CardRuleChange $mutate Local complete mutation using the stable command ID.
	 * @param string|null $undoOf Original validated receipt, only for exact undo actions.
	 * @return array{revision:string,changed:bool,receiptId:?string} Opaque commit metadata without private snapshots.
	 * @throws ScopeInactive|PolicyConflict|PolicyUnavailable For a closed barrier, CAS or storage refusal.
	 * @throws InvalidArgumentException Uniform local admission refusal without content or exception chains.
	 */
	public function commit(string $expected, string $actor, Closure $prepare, Closure $mutate, ?string $undoOf = null): array {
		if (!$this->activation->isActive()) { throw new ScopeInactive('Card exclusions are not active'); }
		try {
			IdentityKey::user($actor);
			$receiptId = null;
			$result = $this->execution->runAdmin($expected, [], $prepare,
				function ($prepared, array $current, string $commandId, PolicyOutbox $outbox) use ($actor, $mutate, $undoOf, &$receiptId): bool {
					$receiptId = null;
					$before = $this->config->read();
					$change = $mutate($before, $commandId, $prepared);
					if (!$change instanceof CardRuleChange) { throw new InvalidArgumentException(); }
					if ($change->raw === $before) { return false; }
					$revision = PolicyExecution::next($current['revision']);
					$update = in_array($change->action, CardRulePayload::UPDATES, true);
					if ($update && $undoOf !== null) { throw new InvalidArgumentException(); }
					$changes = [CardRulePayload::change($before, $change->raw)];
					if ($update) {
						$receipt = CardRulePayload::receipt($actor, $change->action, $current['revision'], $revision, $before, $change->raw);
						$receiptId = $outbox->add(PolicyEventsMapper::KIND_RECEIPT, $receipt);
					}
					$audit = CardRulePayload::audit($actor, $change->action, $current['revision'], $revision, $receiptId, $undoOf, $update ? [] : $changes);
					$outbox->add(PolicyEventsMapper::KIND_AUDIT, $audit);
					$this->config->write($change->raw);
					return true;
				});
			return ['revision' => $result['revision'], 'changed' => $result['changed'], 'receiptId' => $receiptId];
		} catch (PolicyUnavailable $error) { throw new PolicyUnavailable('Card policy storage unavailable', $error->uncertain); }
		catch (PolicyConflict $error) { throw $error; }
		catch (InvalidArgumentException) {
			throw new InvalidArgumentException('Card rule unavailable');
		} catch (Throwable) { throw new PolicyUnavailable('Card policy storage unavailable'); }
	}

}
