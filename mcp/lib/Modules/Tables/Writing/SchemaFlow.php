<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

use OCA\Mcp\Modules\Tables\Presentation\SchemaSnapshot;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Confirmation\{PlanState, PlanChanged};
use OCA\Mcp\Mcp\Tools\Results\{ToolResult, ToolFailure};
use OCA\Mcp\Modules\Tables\Integration\{SchemaGateway, SchemaAction, SchemaActionDetails, TablesWriteCapabilities};
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, SchemaMessages};
use OCA\Mcp\Modules\Tables\Checking\{TableScopeRefusal, TableScopeUnavailable};
use OCA\Mcp\Modules\Tables\Presentation\TablesMessages;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** Stateless prepare/confirm/observe protocol shared by schema and sharing handlers. */
class SchemaFlow {
	/**
	 * @param SchemaGateway $gateway Native boundary.
	 * @param PlanState $states Existing stateless plan binding.
	 * @param GrantPolicy $grants Grants renewed on every phase.
	 * @param TablesSessionGuard $session Caller guard, including update_column.
	 * @param TablesWriteCapabilities $capabilities Fail-closed API profile.
	 * @param CapabilityRegistry $registry Request-scoped cached capability answers.
	 */
	public function __construct(private SchemaGateway $gateway, private PlanState $states, private GrantPolicy $grants,
		private TablesSessionGuard $session, private TablesWriteCapabilities $capabilities, private CapabilityRegistry $registry) {}
	/**
	 * @param SchemaAction $action Tool-specific action.
	 * @param array<string,mixed> $args Arguments.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Effect-free plan.
	 */
	public function preview(SchemaAction $action, array $args, string $uid): array {
		$p = $this->prepare($action, $args, $uid);
		return $this->plan($action, $p, $uid);
	}
	/**
	 * @param SchemaAction $action Tool-specific action.
	 * @param array<string,mixed> $args Arguments.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Confirmed effect or confirmation request.
	 */
	public function handle(SchemaAction $action, array $args, string $uid): array {
		if (($args['confirm'] ?? false) !== true) return ToolResult::json($this->preview($action, $args, $uid));
		PlanState::require($args);
		$p = $this->prepare($action, $args, $uid);
		$plan = $this->plan($action, $p, $uid);
		if (!PlanState::matches($plan['plan_state'], $args)) throw new PlanChanged($plan);
		if ($p['shared'] && ($args['confirm_shared'] ?? false) !== true) return ToolResult::json($plan + ['message' => $p['sharedMessage'] ?? SchemaMessages::shared()]);
		$returned = null;
		$failed = false;
		if (!$p['noop']) {
			try {
				$returned = $this->gateway->apply($action, $p, $uid);
			} catch (TableScopeRefusal|TableScopeUnavailable $e) {
				throw $e;
			} catch (SchemaTargetChanged) {
				// Nothing was sent yet: the plan of what the column is now needs its own approval.
				throw new PlanChanged($this->plan($action, $this->prepare($action, $args, $uid), $uid));
			} catch (\Throwable) {
				$failed = true;
			}
		}
		try {
			$this->admit($action, $uid);
			$observed = $this->gateway->observe($action, $p, $returned, $uid);
		} catch (\Throwable) {
			return ToolResult::json(['status' => 'unverified', 'message' => $action instanceof SchemaActionDetails ? $action->unverifiedMessage() : SchemaMessages::uncertain()]);
		}
		$relationChanged = $observed['relationChanged'] ?? false;
		unset($observed['relationChanged']);
		// A relation the user no longer reads is absent from the receipt, which is not a difference by itself.
		$expected = SchemaSnapshot::relation($observed) === [] ? SchemaSnapshot::withoutRelation($p['after']) : $p['after'];
		$different = [...SchemaReceiptComparison::differences($expected, $observed), ...($relationChanged ? ['relation'] : [])];
		$matches = $different === [];
		return ToolResult::json(['status' => $matches ? 'observed' : 'different', 'differentFields' => $different, 'attemptFailed' => $failed, 'noop' => $p['noop'], 'observed' => SchemaSnapshot::display($observed), ...($relationChanged ? ['message' => RelationMessages::changedMeanwhile()] : []), 'notice' => TablesMessages::UNTRUSTED_NOTICE]);
	}
	/**
	 * @param SchemaAction $action Tool-specific action.
	 * @param array<string,mixed> $args Arguments.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Revalidated preparation.
	 */
	private function prepare(SchemaAction $action, array $args, string $uid): array {
		$args = SchemaRequest::of($action->name(), $args);
		$this->admit($action, $uid);
		return $this->gateway->prepare($action, $args, $uid, $this->capabilities->profile() ?? throw new ToolFailure(SchemaMessages::incompatible()));
	}
	/**
	 * @param SchemaAction $action Tool-specific action.
	 * @param string $uid Caller.
	 * @return void
	 */
	private function admit(SchemaAction $action, string $uid): void {
		$share = $action->operation() === 'share';
		if (!$this->grants->granted($uid, 'tables', $share ? 'share' : 'schema')) throw new ToolFailure(CommonMessages::forbidden());
		$this->session->assertCaller($uid);
		$key = $action instanceof SchemaActionDetails ? $action->capability() : ($share ? 'tables.native_sharing_api' : 'tables.native_schema_api');
		if (!$this->registry->supports($key)) throw new ToolFailure(SchemaMessages::incompatible());
	}
	/**
	 * @param SchemaAction $action Tool-specific action.
	 * @param array<string,mixed> $p Preparation.
	 * @param string $uid Caller.
	 * @return array<string,mixed> Bounded public plan.
	 */
	private function plan(SchemaAction $action, array $p, string $uid): array {
		$intent = $p['arguments'];
		unset($intent['confirm'], $intent['confirm_shared'], $intent['plan_state']);
		$shown = ['intent' => $intent, 'version' => $p['version'], 'profile' => $p['profile'], 'shared' => $p['shared'],
			'before' => $p['before'], 'after' => $p['after'], 'preserved' => $p['preserved'] ?? [], 'views' => $p['views'] ?? [], 'rewrittenFields' => $p['rewrittenFields'] ?? []];
		if (isset($p['target'])) $shown['target'] = $p['target'];
		if (isset($p['relation'])) $shown['relation'] = [$p['relation'], hash('sha256', json_encode($p['relationState'], JSON_THROW_ON_ERROR))];
		// Another answer about the relations of a view is another warning, so it needs its own confirmation.
		if (isset($p['relationUse'])) $shown['relationUse'] = $p['relationUse'];
		if ($action instanceof SchemaActionDetails) $shown += $action->planState($p);
		if (strlen(json_encode($shown, JSON_THROW_ON_ERROR)) > 60000) SchemaRequest::invalid('patch');
		$details = $action instanceof SchemaActionDetails ? $action->planDetails($p) : [
			'before' => SchemaSnapshot::display($p['before']), 'after' => SchemaSnapshot::display($p['after']),
			'notes' => [SchemaMessages::notice(), ...$action->notes(), ...($p['notes'] ?? [])],
		];
		return ['requiresConfirmation' => true, 'action' => 'tables_' . $action->name(), 'target' => isset($p['target']) ? SchemaSnapshot::display($p['target']) : $intent, ...(isset($p['relation']) ? ['relation' => $p['relation']] : []),
			'before' => $details['before'], 'after' => $details['after'],
			'views' => array_map(SchemaSnapshot::display(...), $p['views'] ?? []), 'rewrittenFields' => $p['rewrittenFields'] ?? [], 'shared' => $p['shared'], 'recoveryGuaranteed' => false, 'backupCreated' => false, 'noop' => $p['noop'], 'notes' => $details['notes'],
			'notice' => TablesMessages::UNTRUSTED_NOTICE,
			'plan_state' => $this->states->of('tables_' . $action->name(), $uid, $shown)];
	}
}
