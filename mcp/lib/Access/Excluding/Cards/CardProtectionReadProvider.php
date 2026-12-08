<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\ItemProtectionReadProvider;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\{IdentityKey, PolicyStateMapper};
use Throwable;

/** Card-only local projection under the facade's existing mutex; no session/native I/O or independent engine. */
final class CardProtectionReadProvider implements ItemProtectionReadProvider {
	/** @param CardRuleConfig $config Official local config, on the shared transaction connection.
	 * @param PolicyStateMapper $state Shared revision singleton.
	 * @param CardRuleCodec $codec Complete bounded card document codec.
	 */
	public function __construct(private CardRuleConfig $config, private PolicyStateMapper $state, private CardRuleCodec $codec = new CardRuleCodec()) {}

	/** {@inheritDoc} */
	public function family(): string { return PersonalMarkTarget::CARD; }

	/** {@inheritDoc} */
	public function snapshot(string $actorId, array $targets, array $contexts = []): array {
		try {
			IdentityKey::user($actorId);
			if (!array_is_list($targets) || count($targets) > 50 || $contexts !== []) { throw new PolicyUnavailable(); }
			foreach ($targets as $target) {
				if (!$target instanceof PersonalMarkTarget || $target->kind !== PersonalMarkTarget::CARD) { throw new PolicyUnavailable(); }
			}
			$value = $this->codec->decode($this->config->read());
			$revision = $this->state->state()['revision'];
			if (!is_string($revision) || preg_match('/^(0|[1-9][0-9]*)$/D', $revision) !== 1) { throw new PolicyUnavailable(); }
			$marks = []; $own = []; $administrative = [];
			foreach ($value->personal as $rule) {
				if ($rule->actor !== $actorId) { continue; }
				$own[$rule->cardId] = true;
				$marks[] = ['id' => $rule->ruleId, 'kind' => PersonalMarkTarget::CARD, 'createdAt' => $rule->createdAt, 'cardId' => $rule->cardId];
			}
			foreach ($value->administrative as $rule) { $administrative[$rule->cardId] = true; }
			$status = [];
			foreach ($targets as $target) {
				$status[$target->key()] = ['markedByYou' => isset($own[$target->cardId]), 'protectedByAdministrator' => isset($administrative[$target->cardId])];
			}
			return ['revision' => $revision,
				'entries' => (new CardExclusionAdminView())->project([...$value->personal, ...$value->administrative])['rules'],
				'marks' => $marks, 'status' => $status];
		} catch (Throwable) { throw new PolicyUnavailable('Card protection snapshot unavailable'); }
	}
}
