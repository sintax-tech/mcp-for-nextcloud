<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use PHPUnit\Framework\TestCase;

final class ServerPublicApiPreservationTest extends TestCase {
	/** @return void */
	public function testAddsSchedulingSurfacesPreservingEveryExistingSurfaceAndRejectsBadSha(): void {
		$directory = sys_get_temp_dir() . '/server-surfaces-' . bin2hex(random_bytes(8));
		mkdir($directory);
		$files = [];
		$classes = ['OCP\\ITagManager', 'OCP\\ITags', 'OCP\\Security\\ICrypto', 'OCA\\DAV\\CalDAV\\TipBroker', 'OCA\\DAV\\CalDAV\\Schedule\\IMipService', 'OCA\\DAV\\CalDAV\\DefaultCalendarValidator', 'OCA\\DAV\\DAV\\CustomPropertiesBackend', 'OCA\\DAV\\Db\\PropertyMapper', 'OCA\\DAV\\ServerFactory', 'OCP\\Calendar\\IAvailabilityResult', 'OCP\\Calendar\\ICalendar', 'OCP\\Config\\ValueType',
			'OCP\\App\\Events\\AppEnableEvent', 'OCP\\App\\Events\\AppDisableEvent', 'OCP\\App\\Events\\AppUpdateEvent',
			'OCP\\Http\\Client\\IClient', 'OCP\\Http\\Client\\IResponse'];
		try {
			foreach ($classes as $class) {
				$relative = str_starts_with($class, 'OCP\\') ? 'lib/public/' . substr($class, 4) : 'apps/dav/lib/' . substr($class, 8);
				$relative = str_replace('\\', '/', $relative) . '.php';
				@mkdir(dirname($directory . '/' . $relative), 0777, true);
				$position = strrpos($class, '\\');
				file_put_contents($directory . '/' . $relative, '<?php namespace ' . substr($class, 0, $position) . '; interface ' . substr($class, $position + 1) . ' { public function sample(string $value): void; }');
				$files[$relative] = ['sha256' => hash_file('sha256', $directory . '/' . $relative)];
			}
			$parser = new SourceParser($directory);
			$existing = ['Existing\\Sentinel' => ['bytes' => 'preserve exactly']];
			foreach (array_slice($classes, 0, 3) as $class) $existing[$class] = $parser->surface($class);
			FixtureFile::write($directory . '/34.php', "<?php\n", ['sources' => ['server' => '34.0.0'], 'recipientSources' => [], 'classes' => $existing]);
			file_put_contents($directory . '/server-public-sources.json', json_encode(['34' => ['server' => '34.0.0', 'files' => $files]], JSON_THROW_ON_ERROR));
			ServerPublicApiFixtures::generate('34', $directory, $directory);
			$generated = require $directory . '/34.php';
			foreach ($existing as $class => $surface) self::assertSame(serialize($surface), serialize($generated['classes'][$class]));
			foreach (array_slice($classes, 3) as $class) self::assertSame($parser->surface($class), $generated['classes'][$class] ?? null);
			$before = file_get_contents($directory . '/34.php');
			file_put_contents($directory . '/' . array_key_first($files), 'checksum mismatch');
			try {
				ServerPublicApiFixtures::generate('34', $directory, $directory);
				self::fail('Checksum mismatch must be rejected');
			} catch (\RuntimeException $error) {
				self::assertStringContainsString('checksum mismatch', $error->getMessage());
				self::assertSame($before, file_get_contents($directory . '/34.php'));
			}
		} finally {
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
			foreach ($iterator as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
			rmdir($directory);
		}
	}
}
