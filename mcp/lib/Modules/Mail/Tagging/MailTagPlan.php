<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tagging;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use OCA\Mcp\Modules\Mail\Presentation\{MailRows, MailMessages, MailTagMessages};
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** A tag plan binds both identity and the read-back tag catalogue/state, without exposing unselected copies. */
final class MailTagPlan {
	/** Published tool name. */
	public const TOOL = 'mail_set_tags';
	/** @param PlanState $states Instance-signed approval states. */
	public function __construct(private PlanState $states) {}

	/** @param string $userId Actor. @param array<string,mixed> $selection Admitted selection. @param bool $changed Concurrent change detected. @return array<string,mixed> Effect-free preview. */
	public function plan(string $userId, array $selection, bool $changed = false): array {
		$found = $selection['found'];
		return [
			'action' => self::TOOL,
			'target' => ['messageId' => (int)$found['message']->getId(), 'accountId' => (int)$found['account']->getId(), 'mailboxId' => (int)$found['mailbox']->getId(), 'subject' => MailRows::text((string)$found['message']->getSubject())],
			'before' => $selection['before'], 'after' => $selection['after'],
			'message' => CommonMessages::planNothingChanged(),
			'warnings' => array_map(static fn (string $message): array => ['message' => $message], [...($changed ? [MailTagMessages::changed()] : []), MailTagMessages::copies(), MailTagMessages::keywordPlan()]),
			'untrustedMailData' => true, 'notice' => MailMessages::UNTRUSTED_NOTICE,
			PlanState::ARGUMENT => $this->state($userId, $selection),
		];
	}

	/** @param string $userId Actor. @param array<string,mixed> $selection Re-read selection. @return string Bound approval state. */
	public function state(string $userId, array $selection): string {
		$found = $selection['found'];
		return $this->states->of(self::TOOL, $userId, [
			'message' => (int)$found['message']->getId(), 'mailbox' => (int)$found['mailbox']->getId(), 'account' => (int)$found['account']->getId(),
			'uid' => (int)$found['message']->getUid(), 'generation' => MailCacheGeneration::of($found['mailbox']), 'messageIdHeader' => (string)$found['message']->getMessageId(),
			'catalog' => $selection['catalog'], 'before' => $selection['before'], 'after' => $selection['after'],
			'add' => $selection['request']->add, 'remove' => $selection['request']->remove,
		]);
	}
}
