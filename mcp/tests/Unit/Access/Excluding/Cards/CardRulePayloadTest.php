<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardExclusionRule, CardProtectionCommands, CardRuleCodec, CardRuleDocument, CardRulePayload};
use OCA\Mcp\Db\PolicyEventsMapper;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/** Receipts cannot cross an actor, layer, existing identity or complete policy boundary. */
final class CardRulePayloadTest extends TestCase {
	/** @return void One personal addition and its inverse keep exact null key presence. */
	public function testPersonalReceiptAndUndoPreserveExactAbsence(): void {
		$raw = (new CardRuleCodec())->encode(new CardRuleDocument([new CardExclusionRule(str_repeat('a', 32), 'alice', '7', 10)]));
		$receipt = CardRulePayload::receipt('alice', CardProtectionCommands::PERSONAL_UPDATE, '4', '5', null, $raw);
		self::assertSame(['key' => 'excluded_card_objects', 'before' => null, 'after' => $raw], $receipt['changes'][0]);
		$audit = CardRulePayload::audit('alice', CardProtectionCommands::PERSONAL_UNDO, '5', '6', null, str_repeat('b', 32), [CardRulePayload::change($raw, null)]);
		self::assertSame($audit, CardRulePayload::validate(PolicyEventsMapper::KIND_AUDIT, $audit));
	}

	/** @return void A personal receipt cannot hide another actor's rule. */
	public function testForeignPersonalDeltaIsRejected(): void {
		$raw = (new CardRuleCodec())->encode(new CardRuleDocument([new CardExclusionRule(str_repeat('a', 32), 'bob', '7', 10)]));
		$this->expectException(UnexpectedValueException::class);
		CardRulePayload::receipt('alice', CardProtectionCommands::PERSONAL_UPDATE, '0', '1', null, $raw);
	}

	/** @return void An administrator may remove a mark but cannot create a personal mark through that action. */
	public function testAdministrativeAdditionCannotForgeAPersonalMark(): void {
		$raw = (new CardRuleCodec())->encode(new CardRuleDocument([new CardExclusionRule(str_repeat('a', 32), 'alice', '7', 10)]));
		$this->expectException(UnexpectedValueException::class);
		CardRulePayload::receipt('admin', CardProtectionCommands::ADMIN_UPDATE, '0', '1', null, $raw);
	}

	/** @return void Existing rule IDs cannot silently move to a different card. */
	public function testExistingAdministrativeIdCannotBeRepointed(): void {
		$codec = new CardRuleCodec();
		$before = $codec->encode(new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '7', 10)]));
		$after = $codec->encode(new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '8', 10)]));
		$this->expectException(UnexpectedValueException::class);
		CardRulePayload::receipt('admin', CardProtectionCommands::ADMIN_UPDATE, '0', '1', $before, $after);
	}

	/** @return void Unknown action and extra receipt fields fail closed rather than gaining a private log path. */
	public function testReceiptRejectsExtraFields(): void {
		$raw = (new CardRuleCodec())->encode(new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '7', 10)]));
		$receipt = CardRulePayload::receipt('admin', CardProtectionCommands::ADMIN_UPDATE, '0', '1', null, $raw);
		$receipt['title'] = 'private';
		$this->expectException(UnexpectedValueException::class);
		CardRulePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $receipt);
	}
	/** @return void Exact personal actions hide actor and target without logging the private config snapshot. */
	public function testPersonalAuditContextNeverContainsActorOrRuleSnapshots(): void {
		$id = str_repeat('b', 32);
		$audit = CardRulePayload::audit('alice', CardProtectionCommands::PERSONAL_UPDATE, '0', '1', $id, null);
		$context = \OCA\Mcp\Access\Policy\PolicyAuditContext::forEvent($id, $audit);
		self::assertSame(['app' => 'mcp', 'eventId' => $id, 'actor' => null, 'scope' => CardProtectionCommands::PERSONAL_UPDATE,
			'target' => [null], 'fromRevision' => '0', 'revision' => '1', 'receiptId' => $id, 'undoOf' => null, 'result' => 'committed'], $context);
	}

}
