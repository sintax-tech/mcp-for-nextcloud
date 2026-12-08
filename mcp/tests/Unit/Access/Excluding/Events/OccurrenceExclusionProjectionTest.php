<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Events;

use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionProjection;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use PHPUnit\Framework\TestCase;

/** Administrative JSON is metadata of a rule, never a serialized personal choice or recurrence identity. */
final class OccurrenceExclusionProjectionTest extends TestCase {
	/** @return void UID, RID and owner bytes cannot appear in the opaque administrative projection */
	public function testOnlyRuleMetadataIsProjected(): void {
		$identity = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('scheduled', 'secret-event-uid', null), OccurrenceRecurrenceId::date('20270315'));
		$result = OccurrenceExclusionProjection::administrative(str_repeat('a', 32), $identity, 123);
		self::assertSame(['id' => str_repeat('a', 32), 'type' => 'occurrence.admin.uid', 'rules' => 1, 'createdAt' => 123], $result);
		$json = json_encode($result, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('secret-event-uid', $json);
		self::assertStringNotContainsString('20270315', $json);
		self::assertStringNotContainsString($identity->key(), $json);
	}
}
