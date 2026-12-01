<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Writing;

use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;
use OCA\Mcp\Modules\Calendar\Approval\OccurrenceWriteContext;
use OCA\Mcp\Modules\Calendar\Composing\{EventAlarms, EventBuilder};
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventRepository, OccurrenceId, OccurrenceLocator, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\{AlarmMessages, EventMapper, OccurrenceMessages};
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Scheduling\ParticipationScheduling;
use OCA\Mcp\Platform\Dav\Calendar;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Property\ICalendar\DateTime;
use Throwable;

/** One conditional DAV update and its independent selected-instance readback; never retries or invents a snapshot. */
final class OccurrenceReceipt {
	/**
	 * @param CalendarDav $dav Native DAV mutation port with plugins.
	 * @param CalendarStore $store Existing read port, never used for writes.
	 * @param EventRepository $events Existing parser.
	 * @param OccurrenceLocator $locator Original-identity lookup after plugin rewriting.
	 * @param EventBuilder $builder Timing of the observed component.
	 * @param EventMapper $mapper Public event presentation.
	 * @param Scheduling $scheduling Honest native scheduling status report.
	 */
	public function __construct(private CalendarDav $dav, private CalendarStore $store, private EventRepository $events,
		private OccurrenceLocator $locator, private EventBuilder $builder, private EventMapper $mapper, private Scheduling $scheduling) {}

	/**
	 * @param Calendar $calendar Admitted writable calendar.
	 * @param StoredEvent $proposed Entire proposed object and just-read ETag.
	 * @param StoredEvent $before Unmodified pre-write object.
	 * @param OccurrenceWriteContext $selected Selected before/proposed snapshots.
	 * @param array<string, mixed> $arguments Validated update input.
	 * @param string $userId Authenticated actor.
	 * @return array<string, mixed> Effective readback, declared partial state, or uncertain identities without a fake snapshot.
	 * @throws CalendarException On a definite native refusal, including an If-Match conflict.
	 */
	public function update(Calendar $calendar, StoredEvent $proposed, StoredEvent $before, OccurrenceWriteContext $selected, array $arguments, string $userId): array {
		$notify = ($arguments['send_invitations'] ?? false) === true;
		$uid = (string)$proposed->master()?->UID;
		try {
			$this->dav->update($userId, $calendar->uri, $proposed->uri, $proposed->etag, $proposed->vcalendar->serialize(), $notify);
		} catch (CalendarException $error) {
			if ($error->getCode() < 500) { throw $error; }
			return $this->uncertain($uid, $selected->id);
		} catch (Throwable) {
			return $this->uncertain($uid, $selected->id);
		}
		try {
			$row = $this->store->object($calendar->id, $proposed->uri);
			$written = $row === null ? null : $this->events->parse($row['data']);
			if ($written === null) { return $this->uncertain($uid, $selected->id); }
			$read = new StoredEvent($proposed->id, $proposed->uri, $row['etag'], $written);
			$observed = $this->locator->find($read, $selected->id->value());
			$other = $this->remainder($before->vcalendar, $uid, $selected->id, $notify) === $this->remainder($written, $uid, $selected->id, $notify);
			$status = $observed->existing && $other && $this->component($selected->after, $notify) === $this->component($observed->event, $notify) ? 'applied' : 'partial';
			$timing = $this->builder->timing($observed->event);
			$scheduling = $selected->participation === null ? $this->scheduling->report($notify, $written, '', $observed->event)
				: (new ParticipationScheduling($this->scheduling))->report($notify, $observed->event, $read->master());
			$item = $this->mapper->toItem($observed->event, $timing['start'], $timing['end'], $calendar, Classification::FULL, $read->master())
				+ ['etag' => $row['etag'], 'scheduling' => $scheduling,
					'occurrenceReceipt' => ['status' => $status, 'otherComponentsUnchanged' => $other, 'message' => OccurrenceMessages::receipt($status)]];
			if (array_key_exists('alarms', $arguments)) {
				$item['alarmReceipt'] = ['scope' => 'occurrence', 'status' => $status,
					'requested' => EventAlarms::inspectEvent($selected->after)['managed'], 'observed' => EventAlarms::inspectEvent($observed->event)['managed'],
					'preservedVerified' => EventAlarms::eventFingerprints($selected->before, false) === EventAlarms::eventFingerprints($observed->event, false),
					'overridesUnchanged' => $other, 'notificationDeliveryVerified' => false, 'message' => AlarmMessages::receipt($status, $uid, false)];
			}
			return SchemaBuilder::result($item);
		} catch (Throwable) {
			return $this->uncertain($uid, $selected->id);
		}
	}

	/** @param string $uid Known UID. @param OccurrenceId $id Known original identity. @return array<string, mixed> Explicit non-retry uncertainty, without dates or proposed content. */
	private function uncertain(string $uid, OccurrenceId $id): array {
		return SchemaBuilder::result(['uid' => $uid, 'recurrenceId' => $id->value(),
			'occurrenceReceipt' => ['status' => 'uncertain', 'otherComponentsUnchanged' => null, 'message' => OccurrenceMessages::receipt('uncertain')]]) + ['isError' => true];
	}

	/** @param VEvent $event Proposed or observed component. @param bool $notify Native scheduling may rewrite status only. @return string Canonical component with native scheduling status omitted when applicable. */
	private function component(VEvent $event, bool $notify): string {
		$copy = clone $event;
		if ($notify) {
			foreach (['ATTENDEE', 'ORGANIZER'] as $name) {
				foreach ($copy->select($name) as $property) { unset($property['SCHEDULE-STATUS']); }
			}
		}
		return $copy->serialize();
	}

	/** @param VCalendar $calendar Before or observed complete object. @param string $uid Selected UID. @param OccurrenceId $id Original identity. @param bool $notify Whether native status rewriting is expected. @return string Every other component and root property, without the selected exception. */
	private function remainder(VCalendar $calendar, string $uid, OccurrenceId $id, bool $notify): string {
		$copy = clone $calendar;
		foreach ($copy->select('VEVENT') as $event) {
			$rid = $event->{'RECURRENCE-ID'};
			if ((string)$event->UID === $uid && $rid instanceof DateTime && $id->matches($rid)) { $copy->remove($event); continue; }
			if ($notify) {
				foreach (['ATTENDEE', 'ORGANIZER'] as $name) {
					foreach ($event->select($name) as $property) { unset($property['SCHEDULE-STATUS']); }
				}
			}
		}
		return $copy->serialize();
	}
}
