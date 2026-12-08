<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTimeZone;
use OCA\DAV\CalDAV\TipBroker;
use Psr\Container\ContainerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property\ICalendar\DateTime as DateProperty;

/**
 * Projects the messages of the running pin's TipBroker, the broker the scheduling plugin calls before delivering
 * (sabre/dav Schedule\Plugin::processICalendarChange: parseEvent, then deliver). Only parseEvent runs, on clones;
 * deliver is never called, so nothing is sent and the caller's objects stay as they are.
 */
final class NativeInvitationForecast {
	/** @param ContainerInterface $container Resolves the running pin's broker lazily. */
	public function __construct(private ContainerInterface $container) {}

	/**
	 * @param VCalendar $after Proposed object.
	 * @param VCalendar|null $before Stored object, or null on create.
	 * @param list<string> $addresses Native calendar-user-address-set of the scheduling principals.
	 * @return list<array{uid:string, method:string, sender:string, recipient:string, instances:list<string>, significantChange:bool}> One entry per native message.
	 * @throws \Throwable On any native failure; the calling port maps it safely.
	 */
	public function messages(VCalendar $after, ?VCalendar $before, array $addresses): array {
		$broker = $this->container->get(TipBroker::class);
		$out = [];
		foreach ($broker->parseEvent(clone $after, $addresses, $before === null ? null : clone $before) as $message) {
			$out[] = ['uid' => (string)$message->uid, 'method' => (string)$message->method, 'sender' => (string)$message->sender,
				'recipient' => (string)$message->recipient, 'instances' => $this->instances($message->message),
				'significantChange' => (bool)$message->significantChange];
		}
		return $out;
	}

	/** @param mixed $message Native generated VCALENDAR. @return list<string> `series` and the original identities the message carries. */
	private function instances(mixed $message): array {
		if (!$message instanceof VCalendar) { return []; }
		$out = [];
		foreach ($message->select('VEVENT') as $event) {
			$rid = $event->{'RECURRENCE-ID'};
			if (!$rid instanceof DateProperty) { $out[] = 'series'; continue; }
			// A TZID value comes back in its own zone: converted to its UTC instant, never relabeled; a DATE stays a civil day.
			$utc = new DateTimeZone('UTC');
			$value = $rid->getDateTime($utc);
			$out[] = $rid->hasTime() ? $value->setTimezone($utc)->format('Y-m-d\TH:i:s\Z') : $value->format('Y-m-d');
		}
		return $out;
	}
}
