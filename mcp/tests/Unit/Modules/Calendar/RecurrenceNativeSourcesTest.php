<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\TestCase;

/**
 * Pins the recurrence contract (#43) to the official sources it follows: the Calendar 6.6.2 save and delete
 * procedure, the calendar-js 8.1.6 split it calls and the CalDAV Schedule plugin of server 34.0.4 and 35.0.1.
 * Every file is verbatim and hash-checked; the assertions read the shape the MCP relies on, without network
 * access and without running any JavaScript.
 */
final class RecurrenceNativeSourcesTest extends TestCase {
	/** Folder that holds the verbatim sources and their pins. */
	private const ROOT = __DIR__ . '/../../../fixtures/calendar-recurrence-native';

	/**
	 * @return void every pinned file is present, verbatim and listed once
	 */
	public function testEveryPinnedSourceMatchesItsHash(): void {
		$files = [];
		foreach ($this->pins() as $relative => $pin) {
			self::assertFileExists(self::ROOT . '/' . $relative);
			self::assertSame($pin['sha256'], hash_file('sha256', self::ROOT . '/' . $relative), $relative);
			self::assertStringStartsWith('https://raw.githubusercontent.com/nextcloud/', $pin['source'], $relative);
			$files[] = $relative;
		}
		$present = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			$present[] = substr($file->getPathname(), strlen(self::ROOT) + 1);
		}
		sort($files);
		sort($present);
		self::assertSame(array_merge($files, ['sources.json']), $present);
	}

	/**
	 * @return void both server pins ship the Sabre release the development vendor installs, so local
	 *              characterization runs the same recurrence and iTIP code as NC34 and NC35
	 */
	public function testBothServerPinsShipTheDevelopmentSabre(): void {
		$lock = json_decode((string)file_get_contents(__DIR__ . '/../../../../composer.lock'), true, 512, JSON_THROW_ON_ERROR);
		$installed = [];
		foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
			if (str_starts_with($package['name'], 'sabre/')) {
				$installed[$package['name']] = ltrim($package['version'], 'v');
			}
		}
		ksort($installed);
		foreach (['34', '35'] as $major) {
			$shipped = $this->sources()['server'][$major]['thirdparty']['sabre'];
			ksort($shipped);
			self::assertSame($installed, $shipped, 'NC' . $major);
		}
	}

	/**
	 * @return void the Schedule plugin is the same code on both pins: it schedules on afterWriteContent and
	 *              afterCreateFile through the server's own TipBroker, and x-nc-scheduling: false skips iTIP for a
	 *              change and for an unbind
	 */
	public function testSchedulePluginHasTheSameShapeOnBothPins(): void {
		$plugin = 'apps/dav/lib/CalDAV/Schedule/Plugin.php';
		$code = [];
		foreach (['34', '35'] as $major) {
			$code[$major] = (string)file_get_contents(self::ROOT . '/' . $major . '/' . $plugin);
			self::assertMatchesRegularExpression('/protected function createITipBroker\(\): TipBroker \{\s+return new TipBroker\(\);/', $code[$major]);
			self::assertStringContainsString("\$server->on('afterWriteContent', [\$this, 'dispatchSchedulingResponses']);", $code[$major]);
			self::assertStringContainsString("\$server->on('afterCreateFile', [\$this, 'dispatchSchedulingResponses']);", $code[$major]);
			self::assertSame(2, substr_count($code[$major], "getHeader('x-nc-scheduling') === 'false'"), 'NC' . $major);
			self::assertStringContainsString('public function calendarObjectChange(', $code[$major]);
			self::assertStringContainsString('public function beforeUnbind($path): void', $code[$major]);
		}
		$withoutBlankLines = static fn (string $source): string => (string)preg_replace('/\n[ \t]*(?=\n)/', '', $source);
		self::assertSame($withoutBlankLines($code['34']), $withoutBlankLines($code['35']));
	}

	/**
	 * @return void inside saveCalendarObjectInstance, outside the comments and literals JsCode recognizes (a shape
	 *              reader for these SHA-pinned sources, with the limits its PHPDoc declares),
	 *              Calendar 6.6.2 splits with createRecurrenceException(scope === 'future'), writes the truncated series
	 *              before the fork and refuses future/occurrence scopes on the primary occurrence;
	 *              deleteCalendarObjectInstance removes an occurrence through removeThisOccurrence
	 */
	public function testCalendarSaveProcedureIsTheOneTheContractCites(): void {
		$store = self::code(self::ROOT . '/calendar-6.6.2/src/store/calendarObjectInstance.js');
		$save = $store->block('/async saveCalendarObjectInstance\(\{[^)]*\}\) \{/');
		$split = $save->find("[original, fork] = eventComponent.createRecurrenceException(scope === 'future')");
		self::assertIsInt($split);
		$truncate = $save->find('await calendarObjectsStore.updateCalendarObject({ calendarObject })', $split);
		$create = $save->find('await calendarObjectsStore.createCalendarObjectFromFork({', $split);
		self::assertIsInt($truncate);
		self::assertIsInt($create);
		// The official client truncates first; the MCP contract reverses the order on purpose (new series first).
		self::assertLessThan($create, $truncate);
		self::assertSteps($save, [
			"logger.error('Only \"series\" can be updated while editing the primary occurrence of a series')",
			"logger.error('Only \"this occurrence\" can be updated while editing an existing recurrence exception')",
			"const excludedPropertyNames = ['UID', 'RECURRENCE-ID', 'DTSTART', 'DTEND', 'RRULE', 'RDATE', 'EXDATE']",
			'if (dateTimeWasChanged) {',
		]);
		self::assertSteps($store->block('/async deleteCalendarObjectInstance\(\{ scope \}\) \{/'), ["eventComponent.removeThisOccurrence(scope === 'future')"]);
	}

	/**
	 * @return void calendar-js 8.1.6, the version the Calendar 6.6.2 lock resolves, writes outside the comments and
	 *              literals JsCode recognizes, each step inside its own method and branch (shape reader for these
	 *              SHA-pinned sources; see JsCode for what it does not handle),
	 *              the split the client calls: the future branch of createRecurrenceException gives a new UID, SIBLING
	 *              relations both ways, no RECURRENCE-ID/RDATE/EXDATE, SEQUENCE 0 and RSVP; the future branch of
	 *              removeThisOccurrence sets UNTIL one second before the cut and drops later RDATE, EXDATE and
	 *              overrides; the single-occurrence branch adds an EXDATE; forkItem lowers COUNT; setting until clears count
	 */
	public function testCalendarJsSplitIsTheBehaviouralSource(): void {
		$sources = $this->sources()['calendarJs'];
		self::assertSame('8.1.6', $sources['version']);
		self::assertStringEndsWith('calendar-js-8.1.6.tgz', $sources['lock']['resolved']);
		$component = self::code(self::ROOT . '/calendar-js-8.1.6/src/components/root/abstractRecurringComponent.js');
		self::assertSteps($component->block('/createRecurrenceException\(thisAndAllFuture = false\) \{/')->block('/if \(thisAndAllFuture\) \{/'), [
			'this.removeThisOccurrence(true)',
			"this.updatePropertyWithValue('UID', randomUUID())",
			"this.addRelation('SIBLING', previousPrimaryItem.uid)",
			"previousPrimaryItem.addRelation('SIBLING', this.uid)",
			"this.deleteAllProperties('RECURRENCE-ID')",
			"this.deleteAllProperties('RDATE')",
			"this.deleteAllProperties('EXDATE')",
			"this.updatePropertyWithValue('SEQUENCE', 0)",
			'attendee.rsvp = true',
		]);
		$remove = $component->block('/removeThisOccurrence\(thisAndAllFuture = false\) \{/');
		self::assertSteps($remove->block('/if \(thisAndAllFuture\) \{/'), [
			'until.addDuration(DurationValue.fromSeconds(-1))',
			'recurValue.until = until.clone()',
			'this.recurrenceManager.removeRecurrenceDate(false, recurDate)',
			'this.recurrenceManager.removeRecurrenceDate(true, exceptionDate)',
			'this.root.deleteComponent(exception)',
		]);
		self::assertSteps($remove->block('/\} else \{/'), ['this.recurrenceManager.addRecurrenceDate(true, this.getReferenceRecurrenceId().clone())']);
		self::assertSteps($component->block('/forkItem\(recurrenceId, startDiff = null\) \{/'), ['rrule.count -= index']);
		self::assertSteps(self::code(self::ROOT . '/calendar-js-8.1.6/src/values/recurValue.js')->block('/set until\(until\) \{/'), ['this._innerValue.count = null']);
	}

	/**
	 * @return void the code of the Calendar 6.6.2 recurrence model names the frequencies and rule parts #43 asks for;
	 *              this pins textual vocabulary only (frequencies are string literals there), the behaviour is proven
	 *              by the Sabre corpus
	 */
	public function testCalendarRecurrenceModelCoversTheRequestedPatterns(): void {
		$model = (string)file_get_contents(self::ROOT . '/calendar-6.6.2/src/models/recurrenceRule.js');
		foreach (['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY', 'interval', 'count', 'until', 'byDay', 'byMonthDay', 'bySetPosition'] as $part) {
			self::assertStringContainsString($part, $model);
		}
		self::assertTrue(self::code(self::ROOT . '/calendar-6.6.2/src/models/event.js')->has('recurrenceRule'));
	}

	/**
	 * @return void the reader skips the forms it recognizes: commented-out code (with or without whitespace before //),
	 *              steps inside a string, a template without nested interpolation or a regular expression after `=`,
	 *              braces inside a string, and steps of another branch
	 */
	public function testLexerAcceptsOnlyCodeOfTheBranch(): void {
		$code = JsCode::fromSource("f() {\n\tif (a) {\n\t\tvoid 0;// x.rsvp = true\n\t\tvoid 'x.rsvp = true'\n\t\tvoid `x.rsvp = true`\n"
			. "\t\tconst r = /x.rsvp = true{2}/.test(s)\n\t\tconst b = '}'\n\t\t/* y() */ z()\n\t} else {\n\t\tw()\n\t}\n}\n");
		$branch = $code->block('/if \(a\) \{/');
		self::assertFalse($branch->has('x.rsvp = true'));
		self::assertFalse($branch->has('y()'));
		self::assertTrue($branch->has('z()'));
		self::assertFalse($branch->has('w()'));
		self::assertTrue(JsCode::fromSource("g() {\n\tx.rsvp = true\n}\n")->block('/g\(\) \{/')->has('x.rsvp = true'));
	}

	/**
	 * @param JsCode $code code of one method or branch
	 * @param list<string> $steps statements that must start outside the recognized comments and literals
	 * @return void each step occurs starting in code
	 */
	private static function assertSteps(JsCode $code, array $steps): void {
		foreach ($steps as $step) {
			self::assertTrue($code->has($step), $step);
		}
	}

	/**
	 * @param string $path JavaScript source file
	 * @return JsCode its code, comments dropped and literals marked
	 */
	private static function code(string $path): JsCode {
		return JsCode::fromSource((string)file_get_contents($path));
	}

	/**
	 * @return array<string, array{source: string, sha256: string}> every pinned file by its path under ROOT
	 */
	private function pins(): array {
		$sources = $this->sources();
		$pins = [];
		foreach ($sources['calendar']['files'] as $path => $pin) {
			$pins['calendar-6.6.2/' . $path] = $pin;
		}
		foreach ($sources['calendarJs']['files'] as $path => $pin) {
			$pins['calendar-js-8.1.6/' . $path] = $pin;
		}
		foreach ($sources['server'] as $major => $server) {
			foreach ($server['files'] as $path => $pin) {
				$pins[$major . '/' . $path] = $pin;
			}
		}
		return $pins;
	}

	/**
	 * @return array<string, mixed> the decoded sources.json
	 */
	private function sources(): array {
		return json_decode((string)file_get_contents(self::ROOT . '/sources.json'), true, 512, JSON_THROW_ON_ERROR);
	}
}
