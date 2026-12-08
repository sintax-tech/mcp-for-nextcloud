<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, EventBuilder};
use OCA\Mcp\Modules\Calendar\Deletion\{CancellationReceipt, CancellationSelector, CancelOccurrenceDraft, OccurrenceCancellation, OccurrenceCancellationPolicy};
use OCA\Mcp\Modules\Calendar\Editing\OccurrencePolicy;
use OCA\Mcp\Modules\Calendar\Locating\{Classification, EventRepository, OccurrenceLocator};
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity;
use OCA\Mcp\Tests\Unit\Tools\Calendar\ScopeStub;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/** The cancellation flow over the same ACL, store, fake DAV and approval services as existing Calendar tests. */
abstract class CancellationCase extends OccurrenceEditingCase {
	/** New operation's own draft, with no inherited whole-object DELETE dispatch. */
	protected CancelOccurrenceDraft $cancellations;
	/** Native admission is independent of the fake effect and can be revoked after preview. */
	protected RecurrenceCapacity $cancelCapacity;

	/** @return void Existing fixtures remain in place; cancellation gets its own explicit three-grant policy. */
	protected function setUp(): void {
		parent::setUp();
		$this->recurrenceGrants = ['delete', 'recurrence', 'occurrence.delete'];
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturnCallback(fn (string $uid, string $module, string $operation): bool => $module === 'calendar' && in_array($operation, $this->recurrenceGrants, true));
		$events = new EventRepository($this->store, new Classification(), EventRuleDoubles::fromRaw($this, fn () => $this->eventPolicyRaw));
		$time = $this->createMock(ITimeFactory::class); $time->method('now')->willReturn(new \DateTimeImmutable(self::NOW));
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (): string => $this->sendInvitations);
		$people = new AttendeeResolver($this->users());
		$this->cancelCapacity = $this->createMock(RecurrenceCapacity::class);
		$this->cancellations = new CancelOccurrenceDraft(ScopeStub::access($this->store, $this->scope), new SharedGuard($this->users()), $events,
			new CancellationSelector(new OccurrenceLocator()), new OccurrenceCancellationPolicy($grants, new OccurrencePolicy($grants, $people)),
			new OccurrenceCancellation(new EventBuilder()), new CancellationReceipt($this->dav, $this->store, $events, new Scheduling($config)), $time, $this->cancelCapacity);
	}

	/** @param array<string, mixed> $arguments Cancellation input. @return array<string, mixed> User-facing cancellation plan, never the effect. */
	protected function cancelPlan(array $arguments): array {
		return $this->approval->preview('calendar_cancel_occurrence', $this->cancellations, $arguments, 'alice');
	}

	/** @param array<string, mixed> $arguments Confirmed cancellation input. @return array<string, mixed> Real approval and one cancellation dispatch. */
	protected function cancelEffect(array $arguments): array {
		return $this->approval->execute($this->cancellations, $arguments, 'alice');
	}
}
