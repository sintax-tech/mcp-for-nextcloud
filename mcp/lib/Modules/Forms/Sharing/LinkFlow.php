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
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Forms\Editing\EditValues;
use OCA\Mcp\Modules\Forms\Integration\ShareAudience;
use OCA\Mcp\Modules\Forms\Integration\ShareNative;
use OCA\Mcp\Modules\Forms\Integration\StructureState;
use OCA\Mcp\Modules\Forms\Presentation\FormsMessages;
use OCA\Mcp\Modules\Forms\Presentation\LinkMessages;
use OCA\Mcp\Modules\Forms\Presentation\SettingsPlan;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Modules\Forms\Presentation\SharePlan;
use OCP\IURLGenerator;
use OCP\Share\IShare;

/** Confirms public access and proves the native ACL before disclosing a newly created credential once. */
final class LinkFlow {
	public const CREATE = 'forms_create_link';
	public const REVOKE = 'forms_revoke_link';

	/**
	 * @param ShareNative $native Actor-bound owner-only Forms sharing graph.
	 * @param ShareAudience $audience Current administrator sharing rules.
	 * @param PlanState $tokens Inert signed snapshot.
	 * @param IURLGenerator $urls Official native response route.
	 */
	public function __construct(private ShareNative $native, private ShareAudience $audience,
		private PlanState $tokens, private IURLGenerator $urls) {}

	/**
	 * @param string $tool Published public-link tool.
	 * @param array<string,mixed> $arguments Validated proposal.
	 * @param string $actor Authenticated owner.
	 * @return array<string,mixed> Credential-free, signed plan.
	 */
	public function preview(string $tool, array $arguments, string $actor): array {
		return $this->prepare($tool, $arguments, $actor)[2];
	}

	/**
	 * @param string $tool Published public-link tool.
	 * @param array<string,mixed> $arguments Validated confirmation.
	 * @param string $actor Authenticated owner.
	 * @return array<string,mixed> Observed receipt or the shared confirmation request.
	 * @throws ToolFailure When the change is refused before the native call.
	 * @throws UncertainWriteFailure When the native change was attempted and could not be verified.
	 */
	public function handle(string $tool, array $arguments, string $actor): array {
		if (($arguments['confirm'] ?? null) !== true) {
			throw new ToolFailure(ShareMessages::refused());
		}
		PlanState::require($arguments);
		[$state, $before, $plan] = $this->prepare($tool, $arguments, $actor);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
			throw new PlanChanged($plan);
		}
		if (($arguments['confirm_shared'] ?? null) !== true) {
			return ToolResult::json(['requiresConfirmation' => true, 'scope' => 'shared', 'target' => $plan['target'],
				PlanState::ARGUMENT => $plan[PlanState::ARGUMENT], 'message' => LinkMessages::confirm()]);
		}

		try {
			$shareId = $tool === self::REVOKE ? $arguments['share_id'] : null;
			$response = $this->native->applyLink($state, $shareId);
			$after = $this->native->openLink($actor, $arguments['form_id']);
			$rows = $this->snapshot($after['shares']);
			if ($shareId !== null) {
				unset($before[$shareId]);
				if ($response->getStatus() === 200 && $response->getData() === $shareId && $rows === $before) {
					return ToolResult::json(['status' => 'applied', 'removedShareId' => $shareId, 'notice' => LinkMessages::revoke()]);
				}
			} elseif ($response->getStatus() === 201 && is_array($response->getData())) {
				$receipt = $this->created($response->getData(), $before, $rows, $after['shares']);
				if ($receipt !== null) {
					return ToolResult::json($receipt);
				}
			}
		} catch (\Throwable) {
			// Never attach a native message, stack or response that could carry the credential.
		}
		throw new UncertainWriteFailure(LinkMessages::uncertain());
	}

	/**
	 * @param string $tool Published public-link tool.
	 * @param array<string,mixed> $arguments Validated proposal.
	 * @param string $actor Authenticated owner.
	 * @return array{array,array,array} Native collaborators, exact redacted ACL and public plan.
	 */
	private function prepare(string $tool, array $arguments, string $actor): array {
		$id = $arguments['form_id'];
		$state = $this->native->openLink($actor, $id);
		$form = $state['form'];
		if ($state['archived'] || StructureState::lockedByOther(['lockedBy' => $form->getLockedBy(), 'lockedUntil' => $form->getLockedUntil()], $actor)) {
			throw new ToolFailure(ShareMessages::refused());
		}
		$rows = $this->snapshot($state['shares']);
		$before = null;
		if ($tool === self::CREATE) {
			$this->audience->publicLink($actor, $state['config']);
		} else {
			$shareId = $arguments['share_id'];
			if (($rows[$shareId]['shareType'] ?? null) !== IShare::TYPE_LINK) {
				throw new ToolFailure(ShareMessages::refused());
			}
			$before = ['shareId' => $shareId, 'permissions' => $rows[$shareId]['permissions']];
		}
		$conditions = array_intersect_key($form->read(), array_flip(['state', 'opens', 'expires', 'maxSubmissions']));
		$plan = ['action' => $tool, 'target' => SharePlan::target($form), 'before' => $before, 'shared' => true, 'noChange' => false,
			'after' => $before === null ? ['permissions' => ['submit']] : null,
			'lock' => ['nativeDurationSeconds' => 900, 'obtainedByPreview' => false],
			'notes' => [$tool === self::CREATE ? LinkMessages::audience() : LinkMessages::revoke()], 'notice' => FormsMessages::NOTICE];
		$plan['participation'] = SettingsPlan::visible($conditions + ['opens' => 0, 'expires' => 0]);
		$plan['participation']['maxSubmissions'] = ($conditions['maxSubmissions'] ?? 0) > 0
			? $conditions['maxSubmissions'] : LinkMessages::noLimit();
		$basis = [$id, $form->getTitle(), $rows, $conditions, $before];
		$plan[PlanState::ARGUMENT] = $this->tokens->of($tool, $actor, EditValues::canonical($basis));
		if (strlen(SharePlan::render($plan)) > 131072) {
			throw new ToolFailure(ShareMessages::refused());
		}
		return [$state, $rows, $plan];
	}

	/**
	 * @param array $shares Raw native ACL, projected without the link token.
	 * @return array<int,array> Technical ACL keyed by ID for confirmation and readback.
	 */
	private function snapshot(array $shares): array {
		$result = [];
		foreach ($shares as $share) {
			if ($share['shareType'] === IShare::TYPE_LINK) {
				unset($share['shareWith']);
			}
			sort($share['permissions'], SORT_STRING);
			$result[$share['id']] = $share;
		}
		ksort($result, SORT_NUMERIC);
		return ShareReadback::technical($result);
	}

	/**
	 * @param array $created Native 201 response data.
	 * @param array $before Redacted authorized ACL seen in the plan.
	 * @param array $after Redacted observed ACL.
	 * @param array $shares Raw persisted ACL, used only to match the just-created credential.
	 * @return array|null The one allowed credential receipt, or null when persistence cannot be proven.
	 */
	private function created(array $created, array $before, array $after, array $shares): ?array {
		$id = $created['id'] ?? null;
		$token = $created['shareWith'] ?? null;
		if (!is_int($id) || $id < 1 || isset($before[$id]) || !is_string($token) || preg_match('/\A[A-Za-z0-9]{24}\z/', $token) !== 1
			|| ($after[$id] ?? null) !== ['id' => $id, 'shareType' => IShare::TYPE_LINK, 'permissions' => ['submit']]) {
			return null;
		}
		unset($after[$id]);
		if ($after !== $before) {
			return null;
		}
		foreach ($shares as $share) {
			if ($share['id'] === $id && hash_equals($token, $share['shareWith'])) {
				return ['status' => 'applied', 'shareId' => $id,
					'url' => $this->urls->linkToRouteAbsolute('forms.page.publicLinkView', ['hash' => $token]), 'notice' => LinkMessages::secret()];
			}
		}
		return null;
	}
}
