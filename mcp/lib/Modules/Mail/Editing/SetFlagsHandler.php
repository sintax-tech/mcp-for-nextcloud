<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\Integration\MailFlagEvent;
use OCA\Mcp\Modules\Mail\Presentation\MailFlagMessages;
use OCA\Mcp\Modules\Mail\Editing\MailFlagPlan;
use OCA\Mcp\Modules\Mail\Editing\MailFlagRequest;
use OCA\Mcp\Modules\Mail\Integration\MailFlagStore;
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;

/**
 * Backs `mail_set_flags`: read/unread and flagged/not flagged on one message of the user, as asked, never toggled.
 *
 * A call without `confirm` gets the plan ({@see MailFlagPlan}), with the state the mail server has now. A confirmed call
 * resolves the message again through the user's own accounts ({@see MailMessageLocator}), requires the `plan_state` of the
 * plan and reads the state again, up to right before the change, on the one connection of the call ({@see MailFlagStore}).
 * When the message, its state or the arguments are not the approved ones it writes nothing and answers with a new plan made
 * of that same reading ({@see PlanChanged}); a state the server does not tell refuses the call. Then it sets the flags on
 * that selection and tells the Mail app of each change as its own flag action does ({@see MailFlagEvent}), so its cache
 * follows.
 */
final class SetFlagsHandler {
	/** MCP tool name this handler serves. */
	public const TOOL = MailFlagPlan::TOOL;

	/** @param FlagMessageContext $context per-call collaborators, including the actor timezone */
	public function __construct(private FlagMessageContext $context) {}

	/**
	 * The confirmed change.
	 *
	 * @param array<string, mixed> $arguments validated tool arguments: message_id, seen, flagged, plan_state
	 * @param string $userId authenticated user UID
	 * @return array{content:list<array{type:string, text:string}>} MCP result
	 * @throws ArgumentValidationException when no flag is asked or plan_state is missing
	 * @throws PlanChanged when the message, its state or the arguments are not the ones of the approved plan
	 * @throws ToolFailure when the message is not the user's, changed on the server, is gone, has an unknown state or the server failed
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function handle(array $arguments, string $userId): array {
		[$locator, $plans, $store, $events, $services] = $this->context->forUser($userId);
		$request = MailFlagRequest::from($arguments);
		PlanState::require($arguments);
		$found = $locator->locate($userId, (int)$arguments['message_id']);
		$eventClass = $services->flagEventClass($userId);
		$session = $store->open($userId, $found['account'], $found['mailbox']);
		try {
			// Read twice: a server may tell a selection of another client's change only along with an answer. Each reading must
			// be the approved state, and the second one comes right before the change.
			for ($reading = 1; $reading <= 2; $reading++) {
				$current = $session->current($found['message']);
				if (!PlanState::matches($plans->state($userId, $found, $request, $current), $arguments)) {
					throw new PlanChanged($plans->plan($userId, $found, $request, $current, true));
				}
			}
			$changed = $request->changes($current);
			$session->store($found['message'], $changed);
			$missing = [];
			if ($changed !== [] && $services->versionProfile()->needsProfile()) {
				try {
					$missing = $request->changes($session->current($found['message']));
				} catch (\Throwable $error) {
					throw new UncertainWriteFailure(MailFlagMessages::unavailable(), 0, $error);
				}
			}
		} finally {
			$session->close();
		}
		$notes = [];
		foreach (array_diff_key($changed, $missing) as $flag => $set) {
			try {
				$events->dispatch($eventClass, $found['account'], $found['mailbox'], $found['message'], $flag, $set);
			} catch (\Throwable) {
				// The server already holds the change; the Mail app catches its cache up at its next synchronization.
				$notes = [MailFlagMessages::cacheBehind()];
			}
		}
		if ($missing !== []) {
			throw new UncertainWriteFailure(MailFlagMessages::unavailable());
		}
		if ($changed === []) {
			$notes[] = MailFlagMessages::alreadySet();
		}
		$after = array_replace($current, $changed);
		return ToolResult::json([
			'messageId' => (int)$found['message']->getId(),
			'changed' => array_map(static fn (string $flag, bool $set): array => ['flag' => $flag, 'to' => MailFlagMessages::state($flag, $set)],
				array_keys($changed), $changed),
			'flags' => ['seen' => $after['seen'], 'flagged' => $after['flagged']],
		] + ($notes === [] ? [] : ['notes' => array_values(array_unique($notes))]));
	}
}
