<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tagging;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Mail\Integration\MailTagGateway;
use OCA\Mcp\Modules\Mail\Presentation\MailTagMessages;

/** One native attempt per changed tag, followed by a native read-back; failures never cause retry or rollback. */
final class SetTagsHandler {
	/** @param MailTagSelection $selection Scoped re-admission. @param MailTagPlan $plans Approval state. @param MailTagGateway $tags Native effect and read-back. */
	public function __construct(private MailTagSelection $selection, private MailTagPlan $plans, private MailTagGateway $tags) {}

	/** @param array<string,mixed> $arguments Confirmed request. @param string $userId Actor. @return array<string,mixed> Receipt; uncertain effects are explicit. @throws PlanChanged If approval no longer matches. */
	public function handle(array $arguments, string $userId): array {
		PlanState::require($arguments);
		$selection = $this->selection->load($arguments, $userId);
		if (!PlanState::matches($this->plans->state($userId, $selection), $arguments)) { throw new PlanChanged($this->plans->plan($userId, $selection, true)); }
		$before = array_column($selection['before'], 'id');
		$failed = false;
		try {
			foreach (array_intersect($selection['request']->remove, $before) as $id) { $this->tags->apply($userId, $selection['found'], $id, false); }
			foreach (array_diff($selection['request']->add, $before) as $id) { $this->tags->apply($userId, $selection['found'], $id, true); }
		} catch (\Throwable) { $failed = true; }
		try { $after = $this->tags->read($userId, $selection['found']['message']); } catch (\Throwable) { $after = null; $failed = true; }
		$verified = !$failed && $after === $selection['after'];
		return ToolResult::json([
			'messageId' => (int)$selection['found']['message']->getId(), 'outcome' => $verified ? 'verified' : 'uncertain',
			'before' => $selection['before'], 'tags' => $after,
			'notes' => [...($verified ? [] : [MailTagMessages::uncertain()]), MailTagMessages::copies(), MailTagMessages::local()],
		]);
	}
}
