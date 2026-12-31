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
	/** @return void Each release has exactly the files of its own archive pinned, and never one of the other. */
	public function testThePinsAreTheFilesOfEachRelease(): void {
		$evidence = self::evidence();
		self::assertSame(array_keys($evidence), ImportSources::releases());
		foreach ($evidence as $version => $release) {
			$archive = json_decode((string)file_get_contents(self::fixture('tables-' . $version)), true, 512, JSON_THROW_ON_ERROR);
			self::assertSame($archive['archiveSha256'], $release['archiveSha256'], $version);
			$pins = [];
			foreach (ImportSources::of($version) as $name => $digest) $pins['lib/' . str_replace('\\', '/', substr($name, strlen('OCA\\Tables\\'))) . '.php'] = $digest;
			self::assertSame($release['files'], $pins, $version);
			if ($version === '2.5.0') foreach (array_intersect_key($archive['files'], $pins) as $path => $digest) self::assertSame($digest, $pins[$path], $path);
		}
		self::assertNotSame(ImportSources::of('2.4.0'), ImportSources::of('2.5.0'));
		self::assertSame([], ImportSources::of('2.5.1'));
		self::assertFalse(ImportSources::pinned('2.5.1'), 'a release nobody read has nothing to match');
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
