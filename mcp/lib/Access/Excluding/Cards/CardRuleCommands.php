<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Cards;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/** Complete card-only mutations through the shared policy participant, with native admission before locking. */
final class CardRuleCommands implements CardProtectionCommands {
	/** @param CardRuleTransaction $transaction Shared execution participant. @param CardRuleCodec $codec Closed bounded envelope.
	 * @param ITimeFactory $time Rule creation clock, never card content metadata.
	 */
	public function __construct(private CardRuleTransaction $transaction, private CardRuleCodec $codec, private ITimeFactory $time) {}

	/** @inheritDoc */
	public function markPersonal(string $expectedRevision, string $actorId, string $cardId, Closure $admit): array {
		// Validate the full native identity before invoking any caller-supplied admission callback.
		new CardExclusionRule(str_repeat('0', 32), $actorId, $cardId, 0);
		return $this->transaction->commit($expectedRevision, $actorId, $admit,
			function (?string $raw, string $commandId) use ($actorId, $cardId): CardRuleChange {
				$value = $this->codec->decode($raw);
				foreach ($value->personal as $rule) {
					if ($rule->actor === $actorId && $rule->cardId === $cardId) { return new CardRuleChange(self::PERSONAL_UPDATE, $raw); }
				}
				$personal = [...$value->personal, new CardExclusionRule($commandId, $actorId, $cardId, $this->time->getTime())];
				return new CardRuleChange(self::PERSONAL_UPDATE, $this->codec->encode(new CardRuleDocument($personal, $value->administrative)));
			});
	}

	/** @inheritDoc */
	public function unmarkPersonal(string $expectedRevision, string $actorId, string $markId): array {
		return $this->remove($expectedRevision, $actorId, $markId, false);
	}

	/** @inheritDoc */
	public function addAdministrative(string $expectedRevision, string $adminId, string $cardId): array {
		new CardAdministrativeRule(str_repeat('0', 32), $cardId, 0);
		return $this->transaction->commit($expectedRevision, $adminId, static fn () => null,
			function (?string $raw, string $commandId) use ($cardId): CardRuleChange {
				$value = $this->codec->decode($raw);
				foreach ($value->administrative as $rule) {
					if ($rule->cardId === $cardId) { return new CardRuleChange(self::ADMIN_UPDATE, $raw); }
				}
				$admin = [...$value->administrative, new CardAdministrativeRule($commandId, $cardId, $this->time->getTime())];
				return new CardRuleChange(self::ADMIN_UPDATE, $this->codec->encode(new CardRuleDocument($value->personal, $admin)));
			});
	}

	/** @inheritDoc */
	public function removeAdministrative(string $expectedRevision, string $adminId, string $entryId): array {
		return $this->remove($expectedRevision, $adminId, $entryId, true);
	}

	/** @param string $expected Original receipt revision. @param string $actor Revalidated receipt owner.
	 * @param string $receiptId Original receipt ID. @param string $action Original exact update action.
	 * @param array{key:string,before:?string,after:?string} $change Validated original inverse.
	 * @return array{revision:string,receiptId:?string,changed:bool} No new receipt and no native card write.
	 * @throws InvalidArgumentException Invalid receipt. @throws PolicyConflict Current state differs from the receipt.
	 */
	public function restoreChange(string $expected, string $actor, string $receiptId, string $action, array $change): array {
		if (!PolicyEventsMapper::validId($receiptId) || ($change['key'] ?? null) !== CardRuleConfig::CONFIG_KEY) { throw new InvalidArgumentException('Card rule unavailable'); }
		CardRulePayload::receipt($actor, $action, '0', '1', $change['before'], $change['after']);
		$undo = $action === self::PERSONAL_UPDATE ? self::PERSONAL_UNDO : self::ADMIN_UNDO;
		return $this->transaction->commit($expected, $actor, static fn () => null, static function (?string $raw) use ($change, $undo): CardRuleChange {
			if ($raw !== $change['after']) { throw new PolicyConflict(); }
			return new CardRuleChange($undo, $change['before']);
		}, $receiptId);
	}

	/** @param string $expected Required revision. @param string $actor Admitted session owner/admin.
	 * @param string $id Opaque existing entry. @param bool $admin Already-authorized administrative layer.
	 * @return array Opaque mutation result. @throws InvalidArgumentException Uniform unknown/foreign/wrong-layer refusal.
	 */
	private function remove(string $expected, string $actor, string $id, bool $admin): array {
		if (!PolicyEventsMapper::validId($id)) { throw new InvalidArgumentException('Card rule unavailable'); }
		return $this->transaction->commit($expected, $actor, static fn () => null,
			function (?string $raw) use ($actor, $id, $admin): CardRuleChange {
				$value = $this->codec->decode($raw);
				foreach (['personal', 'administrative'] as $layer) {
					foreach ($value->$layer as $index => $rule) {
						if ($rule->ruleId !== $id) { continue; }
						if (!$admin && ($layer !== 'personal' || $rule->actor !== $actor)) { throw new InvalidArgumentException('Card rule unavailable'); }
						$rows = $value->$layer; unset($rows[$index]); $rows = array_values($rows);
						$document = $layer === 'personal' ? new CardRuleDocument($rows, $value->administrative) : new CardRuleDocument($value->personal, $rows);
						return new CardRuleChange($admin ? self::ADMIN_UPDATE : self::PERSONAL_UPDATE, $this->codec->encode($document));
					}
				}
				throw new InvalidArgumentException('Card rule unavailable');
			});
	}
}
