<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use Closure;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{PersonalEventPointer, PersonalEventSelection, PersonalEventSnapshot, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\IdentityKey;
use OCA\Mcp\Modules\Calendar\Writing\DavPathBuilder;
use OCA\Mcp\Platform\Dav\{CapturingSapi, PrincipalPin, Session};
use OCP\IUserSession;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\IProperties;
use Sabre\DAV\Server;
use Sabre\DAVACL\IACL;
use Sabre\HTTP\{Request, Response};
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\{Reader, TimeZoneUtil};
use Throwable;

/** Original actor-readable ICS through a fresh native GET; neither MCP filters nor a direct SQL/content backend. */
final class NativePersonalEventSource implements PersonalEventSource {
	private const PRINCIPALS = 'principals/users/';
	private const TIMEZONE = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

	/** @param Closure():Server $serverFactory Existing non-public embedded CalDAV factory, explicitly bound by Registration.
	 * @param IUserSession $session Native enabled session; arbitrary requested principals are refused before I/O.
	 */
	public function __construct(private Closure $serverFactory, private IUserSession $session) {}

	/** @param string $actorId Exact enabled session UID. @param PersonalEventSelection $selection Chosen object and expected UID.
	 * @return PersonalEventSnapshot Original unexpanded native content, owner and calendar timezone, for internal use only.
	 * @throws InvalidArgumentException Uniform native missing/denied/mismatching selection, without an exception chain.
	 * @throws PolicyUnavailable Indeterminate native pipeline/metadata, sanitized without raw data or previous exceptions.
	 */
	public function read(string $actorId, PersonalEventSelection $selection): PersonalEventSnapshot {
		return $this->readPointer($actorId, new PersonalEventPointer($selection->calendarUri, $selection->objectUri), $selection->uid);
	}

	/** {@inheritDoc} */
	public function readPointer(string $actorId, PersonalEventPointer $pointer, string $uid): PersonalEventSnapshot {
		try {
			$user = $this->session->getUser();
			if ($user === null || !$user->isEnabled() || $user->getUID() !== $actorId) { throw new InvalidArgumentException(); }
			try { $path = DavPathBuilder::objectPath($actorId, $pointer->calendarUri, $pointer->objectUri); }
			catch (Throwable) { throw new InvalidArgumentException(); }
			$server = ($this->serverFactory)();
			(new PrincipalPin(new Session($this->session)))->pin($server, $actorId);
			$request = new Request('GET', $server->getBaseUri() . $path, ['Accept' => 'text/calendar']);
			$request->setBaseUrl($server->getBaseUri());
			$response = new Response();
			$server->httpRequest = $request;
			$server->httpResponse = $response;
			CapturingSapi::reset();
			$server->sapi = new CapturingSapi();
			// All native beforeMethod, ACL and CLASS handling runs; do not bypass it with node->get().
			$server->invokeMethod($request, $response, false);
			if (in_array($response->getStatus(), [401, 403, 404, 410], true)) { throw new InvalidArgumentException(); }
			if ($response->getStatus() !== 200) { throw new PolicyUnavailable(); }
			try { $calendar = Reader::read($response->getBodyAsString()); }
			catch (Throwable) { throw new PolicyUnavailable(); }
			if (!$calendar instanceof VCalendar || $calendar->select('VEVENT') === []) { throw new PolicyUnavailable(); }
			foreach ($calendar->select('VEVENT') as $event) {
				if (!isset($event->UID) || (string)$event->UID !== $uid) { throw new InvalidArgumentException(); }
			}
			return $this->snapshot($server, $actorId, $pointer, $calendar);
		} catch (DavException $error) {
			if (in_array($error->getHTTPCode(), [401, 403, 404, 410], true)) { throw new InvalidArgumentException('Event selection unavailable'); }
			throw new PolicyUnavailable('Native event selection unavailable');
		} catch (InvalidArgumentException) { throw new InvalidArgumentException('Event selection unavailable'); }
		catch (Throwable) { throw new PolicyUnavailable('Native event selection unavailable'); }
	}

	/** @param Server $server Fresh server which already authorized the successful GET.
	 * @param string $actorId Session owner of the calendar home. @param PersonalEventPointer $pointer Exact collection locator.
	 * @param VCalendar $calendar Original actor-readable object.
	 * @return PersonalEventSnapshot Metadata from the native collection, never from the client or its requested owner.
	 * @throws PolicyUnavailable Missing/invalid native metadata, without leaking it through an error chain.
	 */
	private function snapshot(Server $server, string $actorId, PersonalEventPointer $pointer, VCalendar $calendar): PersonalEventSnapshot {
		try {
			$node = $server->tree->getNodeForPath(DavPathBuilder::calendarPath($actorId, $pointer->calendarUri));
			if (!$node instanceof IACL || !$node instanceof IProperties) { throw new PolicyUnavailable(); }
			$owner = $node->getOwner();
			if (!is_string($owner)) { throw new PolicyUnavailable(); }
			// Native Calendar::getOwner honors owner-principal on shares; getPrincipalURI is the sharee's home.
			$ownerId = str_starts_with($owner, self::PRINCIPALS) ? substr($owner, strlen(self::PRINCIPALS)) : $owner;
			IdentityKey::user($ownerId);
			$properties = $node->getProperties([self::TIMEZONE]);
			$timezone = new DateTimeZone('UTC');
			if (array_key_exists(self::TIMEZONE, $properties) && $properties[self::TIMEZONE] !== null) {
				if (!is_string($properties[self::TIMEZONE]) || $properties[self::TIMEZONE] === '') { throw new PolicyUnavailable(); }
				$zoneCalendar = Reader::read($properties[self::TIMEZONE]);
				if (!$zoneCalendar instanceof VCalendar || count($zoneCalendar->select('VTIMEZONE')) !== 1) { throw new PolicyUnavailable(); }
				$tzid = (string)$zoneCalendar->VTIMEZONE->TZID;
				$timezone = TimeZoneUtil::getTimeZone($tzid, $zoneCalendar, true);
			}
			return new PersonalEventSnapshot($ownerId, $calendar, $timezone);
		} catch (Throwable) { throw new PolicyUnavailable('Native event selection unavailable'); }
	}
}
