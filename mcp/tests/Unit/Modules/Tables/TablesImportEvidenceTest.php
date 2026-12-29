<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\ImportApiShape;
use OCA\Mcp\Modules\Tables\Integration\ImportSources;
use PHPUnit\Framework\TestCase;

/** Compares what the import uses with the official Tables 2.4.0 and 2.5.0 sources (generate-tables-import.php). */
final class TablesImportEvidenceTest extends TestCase {
	/** @return void Each pin is the file of one of the releases, and each release has all its files pinned. */
	public function testThePinsAreTheFilesOfTheReleases(): void {
		$seen = [];
		foreach (self::evidence() as $version => $release) {
			$archive = json_decode((string)file_get_contents(self::fixture('tables-' . $version)), true, 512, JSON_THROW_ON_ERROR);
			self::assertSame($archive['archiveSha256'], $release['archiveSha256'], $version);
			foreach (ImportSources::DIGESTS as $name => $digests) {
				$path = 'lib/' . str_replace('\\', '/', substr($name, strlen('OCA\\Tables\\'))) . '.php';
				self::assertContains($release['files'][$path], $digests, $version . ' ' . $path);
				if ($version === '2.5.0' && isset($archive['files'][$path])) self::assertSame($archive['files'][$path], $release['files'][$path], $path);
				$seen[$name][$release['files'][$path]] = true;
			}
		}
		foreach (ImportSources::DIGESTS as $name => $digests) self::assertSame($digests, array_keys($seen[$name]), $name);
	}

	/** @return void Each member has the parameters, in order, that both releases declare. */
	public function testTheMembersAreTheOnesOfTheReleases(): void {
		foreach (self::evidence() as $version => $release) {
			foreach (ImportApiShape::MEMBERS as [$class, $member, $parameters]) {
				$surface = $release['surfaces'][$class];
				if (str_starts_with($member, '@')) {
					self::assertContains(substr($member, 1), $surface['fields'], $version . ' ' . $class . $member);
					continue;
				}
				$names = array_map(static fn (array $parameter): string => $parameter['name'] . ($parameter['optional'] ? '?' : ''), $parameters);
				self::assertSame($names, $surface['methods'][$member], $version . ' ' . $class . '::' . $member);
				self::assertSame(array_map(self::union(...), array_column($parameters, 'type')), array_map(self::union(...), $surface['types'][$member]), $version . ' ' . $class . '::' . $member);
			}
		}
	}

	/**
	 * @param string $type declared type
	 * @return string the same with a union in one order, since the source and PHP write it differently
	 */
	private static function union(string $type): string {
		$parts = explode('|', $type);
		sort($parts);
		return implode('|', $parts);
	}

	/** @return array<string, array<string, mixed>> by version */
	private static function evidence(): array {
		return json_decode((string)file_get_contents(self::fixture('tables-import')), true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param string $name fixture
	 * @return string its path
	 */
	private static function fixture(string $name): string {
		return __DIR__ . '/../../../fixtures/nextcloud-api/tables/' . $name . '.json';
	}
}
