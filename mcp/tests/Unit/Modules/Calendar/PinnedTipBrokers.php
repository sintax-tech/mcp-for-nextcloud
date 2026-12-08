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
 * Loads the verbatim OCA\DAV\CalDAV\TipBroker of server 34.0.4 and 35.0.1 side by side. Each source is read once,
 * its SHA-256 is checked on those very bytes, and only then that same string is evaluated with its namespace line
 * renamed, so both pins can run in one process. The class depends on Sabre VObject alone, which the development
 * vendor installs at the version both pins ship.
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
		$class = self::className($major);
		if (!class_exists($class, false)) {
			$sources = json_decode((string)file_get_contents(self::ROOT . '/sources.json'), true, 512, JSON_THROW_ON_ERROR);
			$source = file_get_contents(self::ROOT . '/' . $major . '/' . self::FILE);
			if ($source === false) {
				throw new RuntimeException('Cannot read the TipBroker source: NC' . $major);
			}
			self::declare($major, $source, (string)($sources['server'][$major]['files'][self::FILE]['sha256'] ?? ''));
		}
		$broker = new $class();
		if (!$broker instanceof Broker) {
			throw new RuntimeException('Pinned TipBroker is not a Sabre broker: NC' . $major);
		}
		return $broker;
	}

	/**
	 * Declares the broker class of one pin from source bytes already in memory.
	 *
	 * @param string $major label used in the renamed namespace
	 * @param string $source verbatim PHP source of TipBroker
	 * @param string $sha256 expected SHA-256 of exactly these bytes
	 * @return void the class is declared only when the bytes match the pin
	 * @throws RuntimeException before any evaluation when the hash or the namespace line does not match
	 */
	public static function declare(string $major, string $source, string $sha256): void {
		if (!hash_equals($sha256, hash('sha256', $source))) {
			throw new RuntimeException('TipBroker source differs from its pin: NC' . $major);
		}
		if (substr_count($source, self::NATIVE_NAMESPACE) !== 1) {
			throw new RuntimeException('Unexpected TipBroker namespace line: NC' . $major);
		}
		if (!str_starts_with($source, '<?php')) { throw new RuntimeException('Unexpected TipBroker PHP opening tag: NC' . $major); }
		// eval already starts in PHP mode. Closing/reopening it makes strict_types a later statement on PHP 8.2–8.4.
		$renamed = str_replace(self::NATIVE_NAMESPACE, 'namespace OCA\\Mcp\\Tests\\Pinned\\Nc' . $major . '\\CalDAV;', $source);
		eval(substr($renamed, strlen('<?php')));
	}

	/**
	 * @param string $major label used in the renamed namespace
	 * @return string fully qualified name of the renamed broker class
	 */
	public static function className(string $major): string {
		return 'OCA\\Mcp\\Tests\\Pinned\\Nc' . $major . '\\CalDAV\\TipBroker';
	}
}
