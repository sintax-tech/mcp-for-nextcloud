<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Offline provenance and identity checks; no client, recurrence engine, native server or split writer is executed. */
final class SeriesSplitCorpusTest extends TestCase {
	private const ROOT = __DIR__ . '/../../../fixtures/calendar-series-split';

	/** @return void Four external fixture origins remain distinct from the source-derived Calendar form. */
	public function testOriginsAreExplicitAndDoNotClaimClientExecution(): void {
		$manifest = $this->manifest();
		self::assertSame(['thunderbird', 'apple', 'outlook-exchange', 'davx5'], array_keys($manifest['externalOrigins']));
		self::assertSame('calendar-6.6.2', $manifest['calendarSourceForm']['id']);
		self::assertSame('source-derived-form', $manifest['calendarSourceForm']['evidence']);
		self::assertFalse($manifest['guiClientExecuted']);
		self::assertFalse($manifest['javascriptExecuted']);
		self::assertCount(7, $manifest['referenceSources']);
		foreach ($manifest['referenceSources'] as $reference) {
			self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D', $reference['commit']);
			self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $reference['sha256']);
			self::assertStringContainsString('/' . $reference['commit'] . '/', $reference['sourceUrl']);
			self::assertNotEmpty($reference['attribution']);
			self::assertNotEmpty($reference['context']);
			self::assertArrayNotHasKey('path', $reference);
		}
		self::assertSame(['thunderbird', 'apple', 'outlook-exchange', 'davx5', 'calendar-6.6.2'], array_column($manifest['cases'], 'id'));
		foreach ($manifest['calendarSourceForm']['existingSourceFiles'] as $source) {
			self::assertSame($source['sha256'], hash_file('sha256', __DIR__ . '/../../../../' . $source['path']));
		}
		foreach ($manifest['externalOrigins'] as $origin) {
			self::assertSame('public-test-fixture', $origin['evidence']);
			self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D', $origin['commit']);
			self::assertStringContainsString('/' . $origin['commit'] . '/', $origin['sourceUrl']);
			self::assertNotEmpty($origin['attribution']);
			self::assertNotEmpty($origin['license']);
		}
	}

	/** @return void Every payload has a hash and SPDX sidecar, and no unlisted payload can silently enter the corpus. */
	public function testPayloadHashesAttributionsAndInventory(): void {
		$files = $this->manifest()['files'];
		foreach ($files as $path => $record) {
			self::assertFileExists(self::ROOT . '/' . $path);
			self::assertSame($record['sha256'], hash_file('sha256', self::ROOT . '/' . $path), $path);
			$notice = (string)file_get_contents(self::ROOT . '/' . $path . '.license');
			// REUSE-IgnoreStart
			$expected = array_map(static fn (string $author): string => 'SPDX-FileCopyrightText: ' . $author, $record['attribution']);
			$expected[] = 'SPDX-License-Identifier: ' . $record['license'];
			// REUSE-IgnoreEnd
			self::assertSame($expected, preg_split('/\r?\n/', rtrim($notice, "\r\n")), $path);
		}
		$present = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			$relative = substr($file->getPathname(), strlen(self::ROOT) + 1);
			if (str_ends_with($relative, '.license') || in_array($relative, ['manifest.json', 'README.md', '.gitattributes'], true)) { continue; }
			$present[] = $relative;
		}
		$expected = array_keys($files);
		sort($expected);
		sort($present);
		self::assertSame($expected, $present);
	}

	/** @return void Extracted originals and all derived bytes can be reconstructed using only their declared operations. */
	public function testOriginalExtractionAndDeclaredTransformationsAreReproducible(): void {
		$manifest = $this->manifest();
		foreach ($manifest['externalOrigins'] as $origin) {
			$source = (string)file_get_contents(self::ROOT . '/' . $origin['sourcePath']);
			self::assertSame($origin['sourceSha256'], hash('sha256', $source));
			$original = $this->extract($source, $origin['extraction']);
			self::assertSame($origin['originalSha256'], hash('sha256', $original));
			self::assertSame($original, file_get_contents(self::ROOT . '/' . $origin['originalPath']));
		}
		foreach ($manifest['cases'] as $case) {
			$base = (string)file_get_contents(self::ROOT . '/' . $case['basePath']);
			self::assertSame($case['baseSha256'], hash('sha256', $base));
			$body = str_replace("\r\n", "\n", $base);
			foreach ($case['transformations'] as $operation) {
				self::assertSame($operation['occurrences'], substr_count($body, $operation['before']), $case['id']);
				$body = str_replace($operation['before'], $operation['after'], $body);
			}
			$derived = str_replace("\n", "\r\n", $body);
			self::assertSame($case['derivedSha256'], hash('sha256', $derived));
			self::assertSame($derived, file_get_contents(self::ROOT . '/' . $case['path']));
		}
	}

	/** @return void All five forms have one UID family, a genuine override identity and their declared master rule. */
	public function testDerivedCalendarIdentitiesAreLiteralAndKeepTheirValueTypes(): void {
		foreach ($this->manifest()['cases'] as $case) {
			$body = (string)file_get_contents(self::ROOT . '/' . $case['path']);
			self::assertSame(0, preg_match('/(?<!\r)\n/', $body), $case['id'] . ' uses CRLF');
			$calendar = Reader::read($body);
			self::assertFalse(isset($calendar->METHOD), 'Calendar object resources do not carry METHOD');
			$masters = [];
			$identities = [];
			foreach ($calendar->select('VEVENT') as $event) {
				self::assertSame($case['uid'], (string)$event->UID);
				if (!isset($event->{'RECURRENCE-ID'})) { $masters[] = $event; continue; }
				$rid = $event->{'RECURRENCE-ID'};
				self::assertFalse(isset($rid['RANGE']));
				$identities[] = [(string)($rid['VALUE'] ?? 'DATE-TIME'), (string)($rid['TZID'] ?? ''), (string)$rid];
			}
			self::assertCount(1, $masters);
			self::assertSame($case['rrule'], (string)$masters[0]->RRULE);
			self::assertSame($case['overrideIdentities'], $identities, $case['id']);
			self::assertNotEmpty($identities);
		}
	}

	/** @param string $source Pinned source bytes. @param array<string, mixed> $spec Static selection only. @return string Original ICS bytes. */
	private function extract(string $source, array $spec): string {
		if ($spec['kind'] === 'verbatim') { return $source; }
		$lines = explode("\n", $source);
		$selection = implode("\n", array_slice($lines, $spec['firstLine'] - 1, $spec['lastLine'] - $spec['firstLine'] + 1));
		if ($spec['kind'] === 'literal-lines') { return $selection . "\n"; }
		self::assertSame('kotlin-string-literals', $spec['kind']);
		preg_match_all('/"(?:[^"\\\\]|\\\\.)*"/', $selection, $matches);
		return implode('', array_map(static fn (string $literal): string => json_decode($literal, true, 512, JSON_THROW_ON_ERROR), $matches[0]));
	}

	/** @return array<string, mixed> Authored metadata only, loaded without executing source or using the network. */
	private function manifest(): array {
		return json_decode((string)file_get_contents(self::ROOT . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
	}
}
