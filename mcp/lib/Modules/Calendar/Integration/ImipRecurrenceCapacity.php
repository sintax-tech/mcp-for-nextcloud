<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use OCA\DAV\CalDAV\TipBroker;
use OCA\DAV\CalDAV\Schedule\IMipService;
use Psr\Container\ContainerInterface;
use Sabre\VObject\Component\VCalendar;

/** Reads the significant native messages where IMipPlugin reads their last occurrence, without delivery. */
final class ImipRecurrenceCapacity {
	/** @param ContainerInterface $container Resolves the running pin's broker and pure last-occurrence reader lazily. */
	public function __construct(private ContainerInterface $container) {}

	/**
	 * @param VCalendar $after Proposed object, cloned because the native broker can sanitize scheduling parameters.
	 * @param VCalendar|null $before Stored object, or null on create.
	 * @param list<string> $addresses Native calendar-user-address-set of the scheduling principals.
	 * @return void Every significant mailto message fits the native reader used by IMipPlugin34/35:122.
	 * @throws \Throwable Native overflow or unavailable reads; the calling admission port maps them safely.
	 */
	public function assertReadable(VCalendar $after, ?VCalendar $before, array $addresses): void {
		$broker = $this->container->get(TipBroker::class);
		$messages = $broker->parseEvent(clone $after, $addresses, $before === null ? null : clone $before);
		foreach ($messages as $message) {
			if (!$message->significantChange || parse_url($message->sender, PHP_URL_SCHEME) !== 'mailto'
				|| parse_url($message->recipient, PHP_URL_SCHEME) !== 'mailto') { continue; }
			// This native read precedes both the past-event check and the mail-send try/catch.
			$this->container->get(IMipService::class)->getLastOccurrence($message->message);
		}
	}
}
