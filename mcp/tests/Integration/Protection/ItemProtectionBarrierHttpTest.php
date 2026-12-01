<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protection;

use OCA\Mcp\Access\Excluding\Events\EventRuleActivation;

/** Preactivation HTTP RED: a missing route, login redirect or uncaught ScopeInactive/500 is NOT a refusal proof. */
final class ItemProtectionBarrierHttpTest extends ItemProtectionHttpTestCase {
	public function testJointBarrierRefusesNativeSelectionsWithoutChangingPolicy(): void {
		self::assertFalse((new EventRuleActivation())->isActive(), 'This commit proves the shipped closed barrier.');
		$before = $this->policyState();
		foreach (['card', 'event', 'occurrence'] as $kind) {
			$response = $this->api('POST', '/api/my/marks', $this->sessions[0],
				$this->target($kind) + ['expectedRevision' => $this->revision()]);
			self::assertSame(['status' => 503, 'json' => ['error' => 'Unavailable']], $response);
			self::assertSame($before, $this->policyState());
		}
		$response = $this->api('POST', '/api/my/marks/references', $this->sessions[0],
			$this->target('occurrence') + ['expectedRevision' => $this->revision()]);
		self::assertSame(['status' => 503, 'json' => ['error' => 'Unavailable']], $response);
		foreach ([['kind' => 'card', 'identifier' => (string)$this->deck['card']],
			['kind' => 'event', 'identifier' => $this->events[0]['uid'], 'eventType' => 'common', 'owner' => $this->scene->uid(0)]] as $rule) {
			$response = $this->api('POST', '/api/protections/items', $this->admin,
				$rule + ['expectedRevision' => $this->revision()]);
			self::assertSame(['status' => 503, 'json' => ['error' => 'Unavailable']], $response);
		}
		self::assertSame($before, $this->policyState());
	}
}
