<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Sharing;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Forms\Editing\EditValues;
use OCA\Mcp\Modules\Forms\Integration\FormsCalls;
use OCA\Mcp\Modules\Forms\Integration\ShareAudience;
use OCA\Mcp\Modules\Forms\Integration\ShareNative;
use OCA\Mcp\Modules\Forms\Integration\ShareUploads;
use OCA\Mcp\Modules\Forms\Integration\StructureState;
use OCA\Mcp\Modules\Forms\Presentation\FormsMessages;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Modules\Forms\Presentation\SharePlan;
use OCP\Share\IShare;

/** Plans and verifies exact native form ACL changes without exposing public credentials. */
final class ShareFlow {
	public const LIST = 'forms_list_shares';
	public const ADD = 'forms_share';
	public const UPDATE = 'forms_update_share';
	public const REMOVE = 'forms_unshare';
	public const INSTANCE = 'forms_set_instance_access';
	public const PERMISSIONS = ['submit', 'edit', 'results'];
	private const PRESERVED = ['results_delete', 'embed'];

	/**
	 * @param ShareNative $native Gateway for authorized Forms reads and writes.
	 * @param ShareAudience $audience Owner and recipient sharing constraints.
	 * @param ShareUploads $uploads Native upload folder preflight and readback.
	 * @param ShareReadback $readback Native ACL and linked file verification.
	 * @param PlanState $tokens Actor-bound confirmation state.
	 */
	public function __construct(private ShareNative $native, private ShareAudience $audience,
		private ShareUploads $uploads, private ShareReadback $readback, private PlanState $tokens) {}

	/**
	 * @param int $id Exact form ID.
	 * @param string $actor Authenticated owner user ID.
	 * @return array<string,mixed> Owner-only, credential-free listing.
	 */
	public function listing(int $id, string $actor): array {
		$state = $this->native->open($actor, $id);
		$shares = $this->shares($state);
		$public = false;
		$rows = [];
		foreach ($shares as $share) {
			if ($share['shareType'] === IShare::TYPE_LINK) {
				$public = true;
			} else {
				$rows[] = SharePlan::row($share);
			}
		}
		return ToolResult::json(['target' => SharePlan::target($state['form']), 'shares' => $rows,
			'instanceAccess' => $state['access'], 'hasPublicLink' => $public, 'notice' => FormsMessages::NOTICE]);
	}

	/**
	 * @param string $tool Published sharing tool name.
	 * @param array<string,mixed> $arguments Validated proposal.
	 * @param string $actor Authenticated owner user ID.
	 * @return array<string,mixed> Inert, signed proposal.
	 */
	public function preview(string $tool, array $arguments, string $actor): array {
		return $this->prepare($tool, $arguments, $actor)[2];
	}

	/**
	 * @param string $tool Published sharing tool name.
	 * @param array<string,mixed> $arguments Validated confirmation and plan state.
	 * @param string $actor Authenticated owner user ID.
	 * @return array<string,mixed> Observed receipt, or safe refusal on a stale plan or incomplete native effect.
	 */
	public function handle(string $tool, array $arguments, string $actor): array {
		if (($arguments['confirm'] ?? null) !== true) {
			throw new ToolFailure(ShareMessages::refused());
		}
		PlanState::require($arguments);
		[$state, $change, $plan] = $this->prepare($tool, $arguments, $actor);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
			throw new PlanChanged($plan);
		}
		if ($plan['noChange']) {
			return ToolResult::json(['status' => 'not_attempted', 'observed' => $plan['after'], 'notice' => FormsMessages::NOTICE]);
		}
		if (($arguments['confirm_shared'] ?? null) !== true) {
			return ToolResult::json(['requiresConfirmation' => true, 'scope' => 'shared', 'target' => $plan['target'],
				PlanState::ARGUMENT => $plan[PlanState::ARGUMENT], 'message' => ShareMessages::confirm()]);
		}
		try {
			$response = $this->native->apply($state, $change);
			$id = $arguments['form_id'];
			$observed = $this->native->open($actor, $id);
			$newId = null;
			if ($tool === self::ADD && $response->getStatus() === 201 && is_array($response->getData())) {
				$newId = $response->getData()['id'] ?? null;
			}
			$rows = $this->shares($observed);
			$accepted = $tool === self::ADD
				? is_int($newId) && $newId > 0 && !isset($state['rows'][$newId])
				: $response->getStatus() === 200 && $response->getData() === ($change['before']['id'] ?? $id);
			if (!$accepted) {
				return ToolResult::error(ShareMessages::uncertain());
			}
			$result = $this->readback->verify($state, $observed, $rows, $change, $newId);
			if ($result !== null) {
				$receipt = ['status' => 'applied', 'observed' => $result, 'notice' => FormsMessages::NOTICE];
				if (isset($change['fileLink'])) {
					$receipt['notes'] = [ShareMessages::revoke(), ShareMessages::spreadsheet()];
				}
				return ToolResult::json($receipt);
			}
		} catch (\Throwable) {
			// Native Forms may persist an ACL even if the cascading upload share or notification fails.
		}
		return ToolResult::error(ShareMessages::uncertain());
	}

	/**
	 * @param string $tool Published sharing tool name.
	 * @param array<string,mixed> $arguments Validated proposal.
	 * @param string $actor Authenticated owner user ID.
	 * @return array{array,array,array} Private base, desired change and public plan.
	 */
	private function prepare(string $tool, array $arguments, string $actor): array {
		return FormsCalls::run(function () use ($tool, $arguments, $actor): array {
			$state = $this->native->open($actor, $arguments['form_id']);
			$form = $state['form'];
			if ($state['archived'] || StructureState::lockedByOther(['lockedBy' => $form->getLockedBy(), 'lockedUntil' => $form->getLockedUntil()], $actor)) {
				throw new ToolFailure(ShareMessages::refused());
			}
			$state['rows'] = $this->shares($state);
			$change = $tool === self::INSTANCE ? $this->instance($state, $arguments, $actor)
				: $this->direct($tool, $state, $arguments, $actor);
			$before = $change['before'];
			$after = $change['after'];
			$notes = $change['notes'];
			$plan = ['action' => $tool, 'target' => SharePlan::target($form), 'before' => $before, 'after' => $after,
				'noChange' => $change['noChange'], 'shared' => true, 'notes' => $notes, 'notice' => FormsMessages::NOTICE,
				'lock' => ['nativeDurationSeconds' => 900, 'obtainedByPreview' => false]];
			if ($tool !== self::INSTANCE) {
				$plan['before'] = $before === null ? null : SharePlan::row($before);
				$plan['after'] = $after === null ? null : SharePlan::row($after);
			}
			$rows = ShareReadback::technical($state['rows']);
			foreach ($rows as &$row) {
				if (!in_array($row['shareType'], SharePlan::TYPES, true)) {
					unset($row['shareWith']);
				}
			}
			unset($row);
			$basis = [$form->getTitle(), $state['access'], $rows, $change, $arguments['form_id']];
			$plan[PlanState::ARGUMENT] = $this->tokens->of($tool, $actor, EditValues::canonical($basis));
			if (strlen(SharePlan::render($plan)) > 131072) {
				throw new ToolFailure(ShareMessages::refused());
			}
			return [$state, $change, $plan];
		});
	}

	/**
	 * @param string $tool Direct ACL operation.
	 * @param array<string,mixed> $state Native form and ACL snapshot.
	 * @param array<string,mixed> $arguments Validated ACL arguments.
	 * @param string $actor Authenticated owner user ID.
	 * @return array One closed direct ACL change, retaining permissions outside the MCP write scope.
	 */
	private function direct(string $tool, array $state, array $arguments, string $actor): array {
		$before = null;
		if ($tool === self::ADD) {
			$type = $arguments['recipient_type'];
			$recipient = ['shareType' => SharePlan::TYPES[$type], 'shareWith' => $arguments['recipient_id']];
			foreach ($state['rows'] as $row) {
				if ($row['shareType'] === $recipient['shareType'] && $row['shareWith'] === $recipient['shareWith']) {
					throw new ToolFailure(ShareMessages::duplicate());
				}
			}
		} else {
			$before = $state['rows'][$arguments['share_id']] ?? null;
			$type = $before === null ? false : array_search($before['shareType'], SharePlan::TYPES, true);
			if ($type === false) {
				throw new ToolFailure(ShareMessages::refused());
			}
			$recipient = $before;
		}
		$previous = $before['permissions'] ?? [];
		$next = $tool === self::REMOVE ? [] : $this->permissions($arguments['permissions'], $previous);
		$expands = array_diff($next, $previous) !== [];
		$reduces = $tool === self::REMOVE || array_diff($previous, $next) !== [];
		$noChange = !$expands && !$reduces;
		$hasResults = in_array('results', $next, true);
		$hadResults = in_array('results', $previous, true);
		$members = [];
		$after = $tool === self::REMOVE ? null : array_replace($recipient, ['permissions' => $next]);
		if ($expands) {
			$audience = $this->audience->direct($actor, $type, $recipient['shareWith'], $state['get']);
			$members = $audience['members'];
			$after['displayName'] = $audience['label'];
		}
		$notes = $tool === self::ADD ? [ShareMessages::activity()] : [];
		if ($hasResults && !$noChange) {
			$notes[] = ShareMessages::results();
		}
		$change = ['before' => $before, 'after' => $after, 'members' => $members, 'noChange' => $noChange,
			'expands' => $expands, 'upload' => null];
		if ($reduces || (!$noChange && $tool === self::UPDATE && !$hasResults)) {
			$notes[] = ShareMessages::revoke();
			$notes[] = ShareMessages::spreadsheet();
			$change['fileLink'] = ['before' => $state['form']->getFileId()];
		}
		if (!$noChange && ($hasResults || $hadResults)) {
			$change['upload'] = $this->uploads->inspect($state, $recipient, $expands && $hasResults);
		}
		return $change + ['notes' => $notes];
	}

	/**
	 * @param array<string,mixed> $state Native form and instance access snapshot.
	 * @param array<string,mixed> $arguments Validated access flags.
	 * @param string $actor Authenticated owner user ID.
	 * @return array Instance-wide submission and discoverability change.
	 */
	private function instance(array $state, array $arguments, string $actor): array {
		$access = ['permitAllUsers' => $arguments['permit_all_users'], 'showToAllUsers' => $arguments['show_to_all_users']];
		if ($access['showToAllUsers'] && !$access['permitAllUsers']) {
			throw new ToolFailure(ShareMessages::instanceDenied());
		}
		if (array_diff_assoc(array_filter($access), $state['access']) !== []) {
			$this->audience->instance($actor, $state['config'], $access);
		}
		return ['access' => $access, 'before' => $state['access'], 'after' => $access,
			'notes' => $access['permitAllUsers'] ? [ShareMessages::everyone()] : [ShareMessages::revoke()], 'noChange' => $state['access'] === $access];
	}

	/**
	 * @param list<string> $requested Editable requested permissions.
	 * @param list<string> $previous Complete native permissions on the existing ACL.
	 * @return list<string> Canonical native permissions after preserving flags MCP cannot modify.
	 */
	private function permissions(array $requested, array $previous): array {
		if (!array_is_list($requested) || !in_array('submit', $requested, true)
			|| array_diff($requested, self::PERMISSIONS) !== [] || count(array_unique($requested)) !== count($requested)) {
			throw new ToolFailure(ShareMessages::refused());
		}
		$preserved = array_intersect($previous, self::PRESERVED);
		if (in_array('results_delete', $preserved, true) && !in_array('results', $requested, true)) {
			throw new ToolFailure(ShareMessages::preserve());
		}
		$permissions = [...$requested, ...$preserved];
		sort($permissions, SORT_STRING);
		return $permissions;
	}

	/**
	 * @param array<string,mixed> $state Native sharing snapshot.
	 * @return array<int,array> Sorted ACLs with stable permission order, including private link state for verification.
	 */
	private function shares(array $state): array {
		$shares = [];
		foreach ($state['shares'] as $row) {
			sort($row['permissions'], SORT_STRING);
			$shares[$row['id']] = $row;
		}
		ksort($shares, SORT_NUMERIC);
		return $shares;
	}

}
