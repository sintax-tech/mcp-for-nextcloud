<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Tests\Unit\Modules\Activity\ActivityProjectionRig;
use PHPUnit\Framework\TestCase;

/** Talk's room IDs in Activity remain omitted, rather than becoming tokens or historical names. */
final class TalkActivityOmissionTest extends TestCase {
	public function testCallAndInvitationActivitiesRemainOmittedWithoutAResourceLookup(): void {
		$rig = new ActivityProjectionRig($this);
		$view = $rig->projection->begin('alice', null);
		foreach (['call', 'invitation'] as $subject) {
			$row = ['app' => 'spreed', 'type' => 'spreed', 'object_type' => 'room', 'object_id' => 42,
				'object_name' => 'Historical private name', 'subject' => $subject, 'subjectparams' => '{"room":42}'];
			$this->assertNull($rig->projection->project($view, $row));
		}
		$this->assertSame([], $rig->lookups);
		$this->assertSame([], $rig->eventReads);
		$this->assertSame(0, $rig->rootReads);
	}
}
