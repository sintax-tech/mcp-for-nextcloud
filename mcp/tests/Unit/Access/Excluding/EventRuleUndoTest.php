<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use PHPUnit\Framework\TestCase;

/** Receipts authorize only their own actor, layer, lifetime and exact revision; they expose no snapshot. */
final class EventRuleUndoTest extends TestCase {
	/** @return void Unknown, foreign, administrative, expired and reused receipts are uniformly refused by personal undo. */
	public function testPersonalUndoEnforcesActorLayerLifetimeAndSingleUse(): void {
		$f = new EventRuleFixture($this);
		$first = $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'uid'), static fn () => null);
		foreach ([[str_repeat('f', 32), 'alice', false], [$first['receiptId'], 'bob', false], [$first['receiptId'], 'alice', true]] as [$id, $actor, $admin]) {
			try { $f->undo->restore($id, $first['revision'], $actor, $admin); self::fail('Foreign or cross-layer undo admitted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Protection receipt unavailable', $error->getMessage()); }
		}
		$result = $f->undo->restore($first['receiptId'], $first['revision'], 'alice', false);
		self::assertTrue($result['changed']);
		self::assertNull($f->raw());
		try { $f->undo->restore($first['receiptId'], $result['revision'], 'alice', false); self::fail('Reused receipt admitted'); }
		catch (InvalidArgumentException $error) { self::assertSame('Protection receipt unavailable', $error->getMessage()); }
		$second = $f->commands->addPersonal($result['revision'], 'alice', EventExclusionIdentity::personal('alice', 'uid'), static fn () => null);
		$f->policy->now += ReceiptRestorer::RECEIPT_TTL;
		try { $f->undo->restore($second['receiptId'], $second['revision'], 'alice', false); self::fail('Expired receipt admitted'); }
		catch (InvalidArgumentException $error) { self::assertSame('Protection receipt unavailable', $error->getMessage()); }
	}

	/** @return void Removing a private mark and undoing it never removes an existing administrative protection. */
	public function testPersonalRemoveAndUndoPreserveAdministrativeRules(): void {
		$f = new EventRuleFixture($this);
		$a = $f->commands->addAdministrative($f->policy->revision(), 'root', EventExclusionIdentity::administrative('scheduled', 'uid', null));
		$b = $f->commands->addPersonal($a['revision'], 'alice', EventExclusionIdentity::personal('alice', 'uid'), static fn () => null);
		$rules = $f->document->decode($f->raw())['rules'];
		$c = $f->commands->removePersonal($b['revision'], 'alice', $rules[1]->id);
		self::assertSame($rules[0]->identity->key(), $f->document->decode($f->raw())['rules'][0]->identity->key());
		$f->undo->restore($c['receiptId'], $c['revision'], 'alice', false);
		self::assertCount(2, $f->document->decode($f->raw())['rules']);
		self::assertSame($rules[0]->identity->key(), $f->document->decode($f->raw())['rules'][0]->identity->key());
	}

	/** @return void Admin removal may target a private opaque entry; only that administrator may undo it in the admin layer. */
	public function testAdministrativeUndoRestoresRemovedPrivateRuleWithoutReturningItsIdentity(): void {
		$f = new EventRuleFixture($this);
		$a = $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'private-uid'), static fn () => null);
		$id = $f->document->decode($f->raw())['rules'][0]->id;
		$b = $f->commands->removeAdministrative($a['revision'], 'root', $id);
		$result = $f->undo->restore($b['receiptId'], $b['revision'], 'root', true);
		self::assertSame(['revision', 'changed', 'receiptId'], array_keys($result));
		self::assertStringNotContainsString('private-uid', json_encode($result));
		self::assertSame($id, $f->document->decode($f->raw())['rules'][0]->id);
	}
}
