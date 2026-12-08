<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Cards\{CardProtectionCommands, CardProtectionUndo};
use OCA\Mcp\Access\Excluding\Facade\FacadeReceipts;
use OCA\Mcp\Access\Excluding\Events\EventRulePayload;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\PolicyEventsMapper;
use PHPUnit\Framework\TestCase;

/** Exact family dispatch never tries successive mutation services or turns an audit event into undo. */
final class FacadeReceiptsTest extends TestCase {
	/** @return void Exact own receipt selects one family; the family's loader retains final authorization. */
	public function testCardReceiptRoutesByExactActionAndLayer(): void {
		$f = new FacadeFixture($this);
		$id = str_repeat('a', 32);
		$events = $this->createMock(PolicyEventsMapper::class);
		$events->expects(self::once())->method('find')->with($id)->willReturn($this->event($id));
		$cards = $this->createMock(CardProtectionUndo::class);
		$cards->expects(self::once())->method('personal')->with('alice', $id)
			->willReturn(['revision' => '8', 'changed' => true, 'receiptId' => null]);
		$cards->expects(self::never())->method('administrative');
		$dispatch = new FacadeReceipts($events, $cards, $f->events->undo);
		self::assertSame('8', $dispatch->undo('alice', $id, false)['revision']);
	}

	/** @return void Foreign, wrong-layer, audit, unknown action and reference-consume events never reach undo. */
	public function testNonReceiptsAndForeignActionsHaveOneGenericRefusal(): void {
		$f = new FacadeFixture($this);
		$f->cardUndo->expects(self::never())->method('personal');
		$f->cardUndo->expects(self::never())->method('administrative');
		$id = str_repeat('a', 32);
		foreach (['foreign', 'admin', 'audit', 'prefix', 'reference'] as $case) {
			$event = $this->event($id);
			if ($case === 'foreign') {
				$event['payload']['actor'] = 'bob';
			} elseif ($case === 'audit') {
				$event['kind'] = PolicyEventsMapper::KIND_AUDIT;
			} else {
				$event['payload']['action'] = match ($case) {
					'admin' => CardProtectionCommands::ADMIN_UPDATE,
					'prefix' => CardProtectionCommands::PERSONAL_UPDATE . '.guessed',
					default => EventRulePayload::REF_CONSUME,
				};
			}
			$events = $this->createMock(PolicyEventsMapper::class);
			$events->method('find')->willReturn($event);
			try {
				(new FacadeReceipts($events, $f->cardUndo, $f->events->undo))->undo('alice', $id, false);
				self::fail('Non-receipt dispatched');
			} catch (InvalidArgumentException $error) {
				self::assertSame('Protection receipt unavailable', $error->getMessage());
			}
		}
	}

	/** @return void Storage uncertainty propagates without a fallback family or permissive result. */
	public function testReceiptStorageFailureCloses(): void {
		$f = new FacadeFixture($this);
		$events = $this->createMock(PolicyEventsMapper::class);
		$events->method('find')->willThrowException(new \RuntimeException('private database details'));
		$this->expectException(PolicyUnavailable::class);
		(new FacadeReceipts($events, $f->cardUndo, $f->events->undo))->undo('alice', str_repeat('a', 32), false);
	}

	/**
	 * @param string $id Opaque receipt ID.
	 * @return array Minimal dispatch header; family undo owns complete payload, TTL and CAS validation.
	 */
	private function event(string $id): array {
		return ['id' => $id, 'kind' => PolicyEventsMapper::KIND_RECEIPT, 'status' => 'pending', 'createdAt' => 1,
			'attempts' => 0, 'payload' => ['actor' => 'alice', 'action' => CardProtectionCommands::PERSONAL_UPDATE, 'revision' => '7']];
	}
}
