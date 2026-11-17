<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use RuntimeException;
use Sabre\VObject\ITip\Broker;

/**
 * Loads the verbatim OCA\DAV\CalDAV\TipBroker of server 34.0.4 and 35.0.1 side by side. Each hash-checked source is
 * evaluated once with only its namespace line renamed, so both pins can run in one process; the class depends on
 * Sabre VObject alone, which the development vendor installs at the version both pins ship.
 */
final class PinnedTipBrokers {
	/** Folder that holds the verbatim sources and their pins. */
	private const ROOT = __DIR__ . '/../../../fixtures/calendar-recurrence-native';
	/** Path of the broker inside a server pin. */
	private const FILE = 'apps/dav/lib/CalDAV/TipBroker.php';
	/** Namespace line of the verbatim source. */
	private const NATIVE_NAMESPACE = 'namespace OCA\\DAV\\CalDAV;';

	/** Prevents instantiation; the loader only has static helpers. */
	private function __construct() {
	}

	/**
	 * @param string $major server major version, 34 or 35
	 * @return Broker a new broker built from that pin's verbatim TipBroker
	 * @throws RuntimeException when the source differs from its pin or its namespace line moved
	 */
	public static function create(string $major): Broker {
		$class = 'OCA\\Mcp\\Tests\\Pinned\\Nc' . $major . '\\CalDAV\\TipBroker';
		if (!class_exists($class, false)) {
			$sources = json_decode((string)file_get_contents(self::ROOT . '/sources.json'), true, 512, JSON_THROW_ON_ERROR);
			$path = self::ROOT . '/' . $major . '/' . self::FILE;
			if (hash_file('sha256', $path) !== ($sources['server'][$major]['files'][self::FILE]['sha256'] ?? null)) {
				throw new RuntimeException('TipBroker source differs from its pin: NC' . $major);
			}
			$source = (string)file_get_contents($path);
			if (substr_count($source, self::NATIVE_NAMESPACE) !== 1) {
				throw new RuntimeException('Unexpected TipBroker namespace line: NC' . $major);
			}
			eval('?>' . str_replace(self::NATIVE_NAMESPACE, 'namespace OCA\\Mcp\\Tests\\Pinned\\Nc' . $major . '\\CalDAV;', $source));
		}
		$broker = new $class();
		if (!$broker instanceof Broker) {
			throw new RuntimeException('Pinned TipBroker is not a Sabre broker: NC' . $major);
		}
		return $broker;
	}
}
