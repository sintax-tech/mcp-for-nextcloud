<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protection;

use OCA\Mcp\Access\Excluding\Events\EventRuleActivation;

/** Joint-activation replacement of the SAME closed-barrier proof in the preceding commit. No flag or DI override. */
final class ItemProtectionBarrierHttpTest extends ItemProtectionHttpTestCase {
	/**
	 * Exercise test joint barrier admits native selections only after production activation.
	 * @return void No value is returned.
	 */
	public function testJointBarrierAdmitsNativeSelectionsOnlyAfterProductionActivation(): void {
		self::assertTrue((new EventRuleActivation())->isActive(), 'Apply this commit only with joint production activation.');
		foreach (['/api/my/marks', '/api/my/marks/references', '/api/my/marks/candidates/card', '/api/my/marks/candidates/event'] as $path) {
			self::assertSame(200, $this->api('GET', $path, $this->sessions[0])['status']);
		}
		self::assertSame(200, $this->api('GET', '/api/protections/items', $this->admin)['status']);
		$native = $this->nativeEvent();
		$card = $this->nativeCard();
		foreach (['card', 'event', 'occurrence'] as $kind) {
			$this->mutate('POST', '/api/my/marks', $this->sessions[0],
				$this->target($kind) + ['expectedRevision' => $this->revision()]);
		}
		self::assertCount(3, $this->marks()['items']);
		$reference = $this->api('POST', '/api/my/marks/references', $this->sessions[0],
			$this->target('occurrence') + ['expectedRevision' => $this->revision()]);
		self::assertSame(200, $reference['status']);
		self::assertMatchesRegularExpression('/^event-admission:[0-9a-f]{32}$/D', $reference['json']['reference']);
		foreach ([['kind' => 'card', 'identifier' => (string)$this->deck['card']],
			['kind' => 'event', 'identifier' => $this->events[0]['uid'], 'eventType' => 'common', 'owner' => $this->scene->uid(0)]] as $rule) {
			$this->assertOpaque($this->mutate('POST', '/api/protections/items', $this->admin,
				$rule + ['expectedRevision' => $this->revision()]));
		}
		self::assertSame($native, $this->nativeEvent());
		self::assertSame($card, $this->nativeCard());
	}
}
