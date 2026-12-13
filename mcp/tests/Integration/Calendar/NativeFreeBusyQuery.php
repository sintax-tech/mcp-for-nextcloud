<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCP\IUser;
use PHPUnit\Framework\Assert;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use SimpleXMLElement;

/** Reads native CalDAV availability through an authenticated scheduling outbox. */
final class NativeFreeBusyQuery {
	/**
	 * @param IUser $organizer account issuing the scheduling request
	 * @param IUser $attendee account whose availability is queried
	 * @param DateTimeImmutable $start inclusive start of the window
	 * @param DateTimeImmutable $end exclusive end of the window
	 * @return bool native availability for the requested account
	 */
	public static function isFree(IUser $organizer, IUser $attendee, DateTimeImmutable $start, DateTimeImmutable $end): bool {
		$login = LoginFactory::basic($organizer->getUID());
		$outbox = Http::BASE . '/remote.php/dav/calendars/' . rawurlencode($login->uid) . '/outbox/';
		$utc = new DateTimeZone('UTC');
		$request = new VCalendar();
		$request->METHOD = 'REQUEST';
		$request->add('VFREEBUSY', [
			'UID' => 'mcp-native-query',
			'DTSTAMP' => new DateTimeImmutable('now', $utc),
			'DTSTART' => $start->setTimezone($utc),
			'DTEND' => $end->setTimezone($utc),
			'ORGANIZER' => 'mailto:' . $organizer->getEMailAddress(),
			'ATTENDEE' => 'mailto:' . $attendee->getEMailAddress(),
		]);
		$body = $request->serialize();
		$request->destroy();
		$response = Http::request('POST', $outbox, ['Authorization: ' . $login->authorization(), 'Content-Type: text/calendar'], $body);
		Assert::assertSame(200, $response['status'], $response['body']);
		$xml = new SimpleXMLElement($response['body']);
		$status = $xml->xpath('//*[local-name()="request-status"]');
		Assert::assertCount(1, $status);
		Assert::assertSame('2.0;Success', (string)$status[0]);
		$data = $xml->xpath('//*[local-name()="calendar-data"]');
		Assert::assertCount(1, $data);
		$calendar = Reader::read((string)$data[0]);
		try {
			return $calendar->VFREEBUSY->isFree($start, $end);
		} finally {
			$calendar->destroy();
		}
	}
}
