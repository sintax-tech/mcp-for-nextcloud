<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;
use OCA\Mcp\Modules\Calendar\Approval\OccurrenceWriteContext;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, EventRepository, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\CancelOccurrenceMessages;
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Writing\CalendarDav;
use OCA\Mcp\Platform\Dav\Calendar;

/** One If-Match PUT and an independent cancellation receipt; there is no DELETE, retry or rollback. */
final class CancellationReceipt {
	/** @param CalendarDav $dav Native write pipeline. @param CalendarStore $store Native read port. @param EventRepository $events Existing safe parser. @param Scheduling $scheduling Observed native delivery annotations only. */
	public function __construct(private CalendarDav $dav, private CalendarStore $store, private EventRepository $events, private Scheduling $scheduling) {}

	/** @param Calendar $calendar Admitted collection. @param StoredEvent $proposed Prepared object and just-read ETag. @param StoredEvent $before Unmodified admitted snapshot. @param OccurrenceWriteContext $selected Original instance and proposed cancellation. @param array<string, mixed> $arguments Confirmed cancellation inputs. @param string $actor Explicit authenticated UID. @return array<string, mixed> Readback result or declared partial/uncertain state, never a guessed snapshot. @throws CalendarException A definite native refusal, including concurrent If-Match. */
	public function write(Calendar $calendar, StoredEvent $proposed, StoredEvent $before, OccurrenceWriteContext $selected, array $arguments, string $actor): array {
		$notify = ($arguments['send_invitations'] ?? false) === true;
		$uid = (string)$before->master()?->UID;
		$mode = $selected->cancellation['mode'];
		if ($mode === 'already-cancelled') {
			return SchemaBuilder::result(['uid' => $uid, 'calendar' => $calendar->path, 'etag' => $before->etag,
				'recurrenceId' => $selected->id->value(), 'cancelled' => true, 'alreadyCancelled' => true,
				'cancellationReceipt' => ['status' => 'applied', 'objectPreserved' => true, 'otherComponentsUnchanged' => true,
					'message' => CancelOccurrenceMessages::scheduling($mode, $selected->cancellation['existing'])],
				'scheduling' => ['requested' => $notify, 'attempted' => false, 'imipEnabled' => $this->scheduling->imipEnabled(),
					'message' => CancelOccurrenceMessages::scheduling($mode, $selected->cancellation['existing'])]]);
		}
		try { $this->dav->update($actor, $calendar->uri, $proposed->uri, $proposed->etag, $proposed->vcalendar->serialize(), $notify); }
		catch (CalendarException $error) { if ($error->getCode() < 500) { throw $error; } return $this->uncertain($uid, $selected); }
		catch (\Throwable) { return $this->uncertain($uid, $selected); }
		try {
			$row = $this->store->object($calendar->id, $proposed->uri);
			$written = $row === null ? null : $this->events->parse($row['data']);
			if ($written === null || (string)$written->getBaseComponent()?->UID !== $uid) { return $this->uncertain($uid, $selected); }
			$cancelled = CancellationReadback::cancelled($written, $uid, $selected->id);
			$other = CancellationReadback::preserved($before->vcalendar, $written, $uid, $selected->id, $mode, $notify, $selected->cancellation['existing']);
			$status = $cancelled && $other && CancellationReadback::matches($proposed->vcalendar, $written, $notify) ? 'applied' : 'partial';
			$component = null;
			foreach ($written->select('VEVENT') as $event) {
				$rid = $event->{'RECURRENCE-ID'};
				if ((string)$event->UID === $uid && $rid instanceof \Sabre\VObject\Property\ICalendar\DateTime && $selected->id->matches($rid)) { $component = $event; break; }
			}
			$result = SchemaBuilder::result(['uid' => $uid, 'calendar' => $calendar->path, 'etag' => $row['etag'],
				'recurrenceId' => $selected->id->value(), 'cancelled' => $cancelled, 'alreadyCancelled' => false,
				'cancellationReceipt' => ['status' => $status, 'objectPreserved' => true, 'otherComponentsUnchanged' => $other, 'message' => CancelOccurrenceMessages::receipt($status)],
				'scheduling' => $this->scheduling->report($notify, $written, '', $component) + ['attempted' => $notify]]);
			return $status === 'applied' ? $result : $result + ['isError' => true];
		} catch (\Throwable) { return $this->uncertain($uid, $selected); }
	}

	/** @param string $uid Already admitted UID. @param OccurrenceWriteContext $selected Already admitted original identity. @return array<string, mixed> No newly observed dates, content or delivery claim. */
	private function uncertain(string $uid, OccurrenceWriteContext $selected): array {
		return SchemaBuilder::result(['uid' => $uid, 'recurrenceId' => $selected->id->value(), 'cancelled' => null,
			'cancellationReceipt' => ['status' => 'uncertain', 'objectPreserved' => null, 'otherComponentsUnchanged' => null,
				'message' => CancelOccurrenceMessages::receipt('uncertain')]]) + ['isError' => true];
	}
}
