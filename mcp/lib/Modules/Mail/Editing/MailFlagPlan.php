<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Modules\Mail\Presentation\MailFlagMessages;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use OCA\Mcp\Modules\Mail\Presentation\MailMessageRows;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Modules\Mail\MailModule;
use OCA\Mcp\Modules\Mail\Presentation\MailRows;
use OCA\Mcp\Mcp\Confirmation\PlanState;

/**
 * The plan of a flag change and its {@see PlanState}: the message as the Mail app cached it, and its two flags as the mail
 * server has them, read by the caller with {@see \OCA\Mcp\Modules\Mail\Integration\MailFlagStore::read()}. The cache can miss
 * what another mail app did, so its flags are never shown.
 *
 * The plan names the message by its ids, its account and folder and the changes from the current state to the asked one.
 * What identifies it further is shown only to a user who may read it anyway: the account name, address and folder path
 * with `mail.read`, as are the subject, sender and date. The flags grant alone therefore never reads a
 * message through a plan. Subjects and names are the senders' text, marked untrusted.
 *
 * The plan state covers the message's identity as cached (message, folder and account ids, UID, the folder's UID
 * generation, the Message-ID), the asked flags and the state the server had of each: a confirmed call that finds any of
 * them different gets the new plan instead of a change. A state the server did not tell is signed as unknown.
 */
class MailFlagPlan {
	/** MCP tool name of the plan. */
	public const TOOL = 'mail_set_flags';

	/**
	 * Receives the plan states, the grants and the row shaper.
	 *
	 * @param PlanState $states the instance's plan states
	 * @param GrantPolicy $grants who may read what, for the identifying fields
	 * @param MailMessageRows $rows shapes the cached message fields
	 * @return void
	 */
	public function __construct(
		private PlanState $states,
		private GrantPolicy $grants,
		private MailMessageRows $rows,
	) {
	}

	/**
	 * The plan.
	 *
	 * @param string $userId authenticated user UID
	 * @param array{message:object, mailbox:object, account:object} $found the user's own message, folder and account
	 * @param MailFlagRequest $request the asked state
	 * @param array<string, bool|null> $current state on the mail server by flag name, null when unknown
	 * @param bool $changed whether a confirmed call found this instead of the approved plan: a warning says so first
	 * @return array<string, mixed> the plan
	 */
	public function plan(string $userId, array $found, MailFlagRequest $request, array $current, bool $changed = false): array {
		$message = $found['message'];
		$effect = self::effect($current, $request);
		$target = [
			'messageId' => (int)$message->getId(),
			'accountId' => (int)$found['account']->getId(),
			'mailboxId' => (int)$found['mailbox']->getId(),
		];
		$untrusted = $this->grants->granted($userId, MailModule::MODULE, 'read');
		if ($untrusted) {
			$target['account'] = MailRows::text((string)$found['account']->getEmail());
			$target['folder'] = MailRows::text((string)$found['mailbox']->getName());
		}
		if ($untrusted) {
			$summary = $this->rows->summary($message, $target['accountId']);
			$target += ['subject' => $summary['subject'], 'from' => $summary['from'], 'date' => $summary['date']];
		}
		$warnings = [...($changed ? [['message' => MailFlagMessages::planChanged()]] : []),
			...($current === MailFlagRequest::UNKNOWN ? [['message' => MailFlagMessages::stateUnknown()]] : [])];
		return [
			'action' => self::TOOL,
			'target' => $target,
		] + $effect + [
			'message' => $effect['changes'] === [] ? MailFlagMessages::alreadySet() : CommonMessages::planNothingChanged(),
			PlanState::ARGUMENT => $this->state($userId, $found, $request, $current),
		] + ($untrusted ? ['untrustedMailData' => true, 'notice' => MailMessages::UNTRUSTED_NOTICE] : [])
			+ ($warnings === [] ? [] : ['warnings' => $warnings]);
	}

	/**
	 * What the call would do to a message.
	 *
	 * @param array<string, bool|null> $current its state now by flag name, null when unknown
	 * @param MailFlagRequest $request the asked state
	 * @return array{changes:list<array{flag:string, from:string|null, to:string}>, unchanged:list<array{flag:string, state:string}>} the flags that change and those already as asked
	 */
	public static function effect(array $current, MailFlagRequest $request): array {
		$changes = $request->changes($current);
		return [
			'changes' => array_map(static fn (string $flag, bool $set): array => [
				'flag' => $flag,
				'from' => $current[$flag] === null ? null : MailFlagMessages::state($flag, (bool)$current[$flag]),
				'to' => MailFlagMessages::state($flag, $set),
			], array_keys($changes), $changes),
			'unchanged' => array_map(static fn (string $flag): array => ['flag' => $flag, 'state' => MailFlagMessages::state($flag, $request->wanted[$flag])],
				array_keys(array_diff_key($request->wanted, $changes))),
		];
	}

	/**
	 * The plan state of a message and a request.
	 *
	 * @param string $userId authenticated user UID
	 * @param array{message:object, mailbox:object, account:object} $found the user's own message, folder and account
	 * @param MailFlagRequest $request the asked state
	 * @param array<string, bool|null> $current state on the mail server by flag name, null when unknown
	 * @return string the state
	 */
	public function state(string $userId, array $found, MailFlagRequest $request, array $current): string {
		$message = $found['message'];
		return $this->states->of(self::TOOL, $userId, [
			'message' => (int)$message->getId(),
			'mailbox' => (int)$found['mailbox']->getId(),
			'account' => (int)$found['account']->getId(),
			'uid' => (int)$message->getUid(),
			'generation' => MailCacheGeneration::of($found['mailbox']),
			'messageIdHeader' => $message->getMessageId() === null ? null : (string)$message->getMessageId(),
			'wanted' => $request->wanted,
			'current' => array_intersect_key($current, $request->wanted),
		]);
	}
}
