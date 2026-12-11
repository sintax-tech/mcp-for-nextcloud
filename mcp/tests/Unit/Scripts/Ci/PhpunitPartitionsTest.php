<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts\Ci;

use OCA\Mcp\Scripts\Ci\PhpunitCoverage;
use OCA\Mcp\Scripts\Ci\PhpunitIntegration;
use OCA\Mcp\Scripts\Ci\PhpunitPartitions;
use OCA\Mcp\Scripts\Ci\PhpunitProfiles;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../scripts/ci/PhpunitProfiles.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitCoverage.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitIntegration.php';

/** The existing partition planner and verifier must account for every active identity without hiding omissions. */
final class PhpunitPartitionsTest extends TestCase {
	/** @var string Disposable reports, never a production source tree. */
	private string $work;

	/** @return void Create a small representative official inventory and matching JUnit reports. */
	protected function setUp(): void {
		$this->work = sys_get_temp_dir() . '/mcp-ci-partitions-' . bin2hex(random_bytes(6));
		mkdir($this->work);
		$prefix = 'OCA\\Mcp\\Tests\\Unit\\Contract\\EffectContracts\\';
		$identities = [];
		foreach (['CalendarEffectsContractTest::testCreationOfAnEvent', 'CalendarCancellationEffectsContractTest::testCancellingOneOccurrence',
			'CalendarWritesEffectsContractTest::testMovingAnEvent',
			'CalendarWritesEffectsContractTest::testDeletingAnEvent', 'CalendarWritesEffectsContractTest::testTransferringAnEvent',
			'TasksEffectsContractTest::testCreationOfATask', 'TasksWritesEffectsContractTest::testCompletionOfATask',
			'AdminSettingsEffectsContractTest::testCheckoutLimit', 'FilesUploadRestoreEffectsContractTest::testUploadAndTheCreateRoute'] as $name) {
			$identities[] = $prefix . $name;
		}
		$identities[] = 'OCA\\Mcp\\Tests\\Unit\\Scripts\\Dev\\MapCoverageTest::testCoverage';
		$identities[] = 'OCA\\Mcp\\Tests\\Unit\\ExampleTest::testSurface with data set "NC34"';
		$identities[] = 'OCA\\Mcp\\Tests\\Unit\\ExampleTest::testSurface with data set "NC35"';
		$inventory = '<testCaseClassList>';
		$reports = array_fill_keys(array_keys(PhpunitProfiles::filters()), '');
		foreach ($identities as $identity) {
			[$class, $method] = explode('::', $identity);
			$id = preg_replace('/ with data set "(.*)"$/', '#$1', $identity);
			$escape = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES);
			$inventory .= '<testCaseClass name="' . $escape($class) . '"><testCaseMethod name="' . $escape($method) . '" id="' . $escape($id) . '"/></testCaseClass>';
			foreach (PhpunitProfiles::filters() as $profile => $filter) {
				if (preg_match($filter, $identity) === 1) {
					$reports[$profile] .= '<testcase class="' . $escape($class) . '" name="' . $escape($method) . '"/>';
				}
			}
		}
		file_put_contents($this->work . '/inventory.xml', $inventory . '</testCaseClassList>');
		foreach ($reports as $profile => $cases) {
			file_put_contents($this->work . '/' . $profile . '.xml', '<testsuites><testsuite>' . $cases . '</testsuite></testsuites>');
		}
	}

	/** @return void Remove only this test's disposable reports. */
	protected function tearDown(): void {
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->work, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($this->work);
	}

	/** @return void All four profiles retain ownership; the verifier accepts their exact executed union. */
	public function testPrepareAndVerifyKeepEveryIdentityExactlyOnce(): void {
		$this->expectOutputRegex('/Complete official inventory verified: 12 cases, no gaps or duplicates/');
		PhpunitCoverage::prepare($this->work, PhpunitProfiles::filters());
		$parts = json_decode(file_get_contents($this->work . '/inventory.json'), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['oracle' => 7, 'recordings' => 2, 'dev' => 1, 'supported' => 2], array_map('count', $parts));
		PhpunitCoverage::verify($this->work);
	}

	/** @return void An omitted active dataset cannot disappear through a supported-profile change. */
	public function testVerifyRejectsAMissingDataset(): void {
		$this->expectOutputRegex('/supported: 2 inventoried cases/');
		PhpunitCoverage::prepare($this->work, PhpunitProfiles::filters());
		file_put_contents($this->work . '/supported.xml', '<testsuites/>');
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('inventory mismatch');
		PhpunitCoverage::verify($this->work);
	}

	/** @return void A duplicated execution also fails even if a global count would have looked plausible. */
	public function testVerifyRejectsADuplicateDataset(): void {
		$this->expectOutputRegex('/supported: 2 inventoried cases/');
		PhpunitCoverage::prepare($this->work, PhpunitProfiles::filters());
		$file = $this->work . '/supported.xml';
		$xml = file_get_contents($file);
		preg_match('/<testcase[^>]*\/>/', $xml, $match);
		file_put_contents($file, str_replace('</testsuite>', $match[0] . '</testsuite>', $xml));
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Test executed twice');
		PhpunitCoverage::verify($this->work);
	}

	/** @return void Overlapping filters cannot silently assign an active identity to two profiles. */
	public function testPrepareRejectsOverlappingSelectors(): void {
		$filters = PhpunitProfiles::filters();
		$filters['supported'] = '~.*~';
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Omitted or duplicated inventory identity');
		PhpunitCoverage::prepare($this->work, $filters);
	}

	/** @return void A selector that leaves an inventory identity without an owner fails before execution. */
	public function testPrepareRejectsAnUnassignedIdentity(): void {
		$filters = PhpunitProfiles::filters();
		$filters['supported'] = '~^ExcludedExample~';
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Omitted or duplicated inventory identity: OCA\\Mcp\\Tests\\Unit\\ExampleTest');
		PhpunitCoverage::prepare($this->work, $filters);
	}

	/** @return void A new test folder has an owner even before the integration group map is updated. */
	public function testNewIntegrationDirectoryDefaultsToTheLastShard(): void {
		$inventory = $this->integrationInventory();
		$partitions = PhpunitCoverage::partition($inventory, PhpunitIntegration::filters(2));
		self::assertSame([
			1 => ['OCA\\Mcp\\Tests\\Integration\\Deck\\ExampleTest::testLifecycle'],
			2 => ['OCA\\Mcp\\Tests\\Integration\\NewDirectory\\ExampleTest::testLifecycle'],
		], $partitions);
	}

	/** @return void Assigning an actual directory to two explicit shards fails the shared inventory gate. */
	public function testIntegrationMapRejectsAnOverlappingDirectory(): void {
		$filters = PhpunitPartitions::directories('OCA\\Mcp\\Tests\\Integration\\', [1 => ['Deck'], 2 => ['Deck']], '3');
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Omitted or duplicated inventory identity: OCA\\Mcp\\Tests\\Integration\\Deck\\ExampleTest');
		PhpunitCoverage::partition($this->integrationInventory(), $filters);
	}

	/** @return void The aggregate verifier refuses a missing shard report. */
	public function testVerifyRejectsAMissingReport(): void {
		$this->expectOutputRegex('/supported: 2 inventoried cases/');
		PhpunitCoverage::prepare($this->work, PhpunitProfiles::filters());
		unlink($this->work . '/supported.xml');
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Missing or empty report');
		PhpunitCoverage::verify($this->work);
	}

	/** @return void A declared skip is counted while an unexpected skip fails. */
	public function testVerifyRequiresTheExpectedSkip(): void {
		$test = 'OCA\\Mcp\\Tests\\Integration\\Compat\\ExampleTest';
		$id = $test . '::testUpgradeOnly';
		$file = $this->work . '/probe.xml';
		file_put_contents($file, '<testsuite><testcase class="' . $test . '" name="testUpgradeOnly"><skipped/></testcase></testsuite>');
		$this->expectOutputRegex('/1 expected skips/');
		PhpunitCoverage::verifyReports(['probe' => [$id]], ['probe' => $file], [$id]);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unexpected skipped test: ' . $id);
		PhpunitCoverage::verifyReports(['probe' => [$id]], ['probe' => $file]);
	}

	/** @return void Every profile preserves its startup limits and only PHP 8.2 and 8.3 override the JIT preset. */
	public function testRunForwardsProfileStartupSettingsToPhpunit(): void {
		$app = $this->work . '/app';
		mkdir($app . '/vendor/bin', recursive: true);
		mkdir($app . '/tests/Unit/Contract/Oracle', recursive: true);
		mkdir($this->work . '/without-intl');
		$child = <<<'PHP'
			<?php
			$report = $argv[array_search('--log-junit', $argv, true) + 1];
			file_put_contents($report . '.invocation', json_encode([
				$argv, ini_get('post_max_size'), ini_get('upload_max_filesize'), ini_get('opcache.enable_cli'), ini_get('opcache.jit'),
			]));
			PHP;
		file_put_contents($app . '/vendor/bin/phpunit', $child);
		file_put_contents($app . '/tests/Unit/Contract/Oracle/OracleUnitRunner.php', $child);

		// Retain extensions such as OPcache when the fixture oracle switches scan directories.
		foreach (array_filter(array_map('trim', explode(',', php_ini_scanned_files() ?: ''))) as $i => $path) {
			copy($path, sprintf('%s/without-intl/%03d.ini', $this->work, $i));
		}
		// Model the tracing preset without allocating a JIT buffer in the fixtures.
		$preset = "opcache.jit=1235\nopcache.jit_buffer_size=0\n";
		file_put_contents($this->work . '/zz-jit.ini', $preset);
		file_put_contents($this->work . '/without-intl/zz-jit.ini', $preset);
		$scan = getenv('PHP_INI_SCAN_DIR');
		$scanWithPreset = ($scan === false ? PHP_CONFIG_FILE_SCAN_DIR : $scan) . PATH_SEPARATOR . $this->work;
		$filters = PhpunitProfiles::filters() + PhpunitProfiles::filters(sharded: true);
		putenv('PHP_INI_SCAN_DIR=' . $scanWithPreset);
		try {
			foreach ($filters as $profile => $filter) {
				self::assertSame(0, PhpunitProfiles::run($app, $this->work, $profile));
				$report = $this->work . '/' . $profile . '.xml';
				[$args, $post, $upload, $opcache, $jit] = json_decode(file_get_contents($report . '.invocation'), true, flags: JSON_THROW_ON_ERROR);
				if ($profile !== 'oracle') {
					$limit = $profile === 'recordings' ? '8M' : '50M';
					self::assertSame([$limit, $limit], [$post, $upload], $profile);
				}
				self::assertSame('1', $opcache, $profile);
				self::assertSame(PHP_VERSION_ID < 80400 ? 'disable' : '1235', $jit, $profile);
				self::assertContains($filter, $args);
				self::assertContains($report, $args);
				if (str_starts_with($profile, 'supported')) {
					self::assertContains('--log-events-text', $args);
					self::assertContains($this->work . '/' . $profile . '.events.txt', $args);
				} else {
					self::assertNotContains('--log-events-text', $args);
				}
			}
		} finally {
			putenv($scan === false ? 'PHP_INI_SCAN_DIR' : 'PHP_INI_SCAN_DIR=' . $scan);
		}
	}

	/** @return void A failed child leaves the workflow red and does not hide the other reports. */
	public function testRunGroupWaitsForEveryProfileAndPropagatesFailure(): void {
		$app = $this->work . '/app';
		mkdir($app . '/vendor/bin', recursive: true);
		mkdir($app . '/tests/Unit/Contract/Oracle', recursive: true);
		mkdir($this->work . '/without-intl');
		$child = '<?php $report = $argv[array_search("--log-junit", $argv, true) + 1];'
			. 'file_put_contents($report, basename($report)); exit(basename($report) === "recordings.xml" ? 7 : 0);';
		file_put_contents($app . '/vendor/bin/phpunit', $child);
		file_put_contents($app . '/tests/Unit/Contract/Oracle/OracleUnitRunner.php', $child);

		$this->expectOutputRegex('/recordings \(exit 7\).*supported-rest \(exit 0\)/s');
		self::assertSame(7, PhpunitProfiles::runGroup($app, $this->work, 'supported'));
		foreach (PhpunitProfiles::groups()['supported'] as $profile) {
			self::assertSame($profile . '.xml', file_get_contents($this->work . '/' . $profile . '.xml'));
		}
	}

	/** @return void Unsupported run profiles fail before spawning PHPUnit or altering any report. */
	public function testRunRejectsAnUnknownProfile(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unknown PHPUnit profile');
		PhpunitProfiles::run(dirname(__DIR__, 4), $this->work, 'unrecognised');
	}

	/** @return string Temporary inventory with one mapped and one unmapped top-level directory. */
	private function integrationInventory(): string {
		$file = $this->work . '/integration.xml';
		$xml = '<testCaseClassList>';
		foreach (['Deck', 'NewDirectory'] as $directory) {
			$class = 'OCA\\Mcp\\Tests\\Integration\\' . $directory . '\\ExampleTest';
			$xml .= '<testCaseClass name="' . $class . '"><testCaseMethod name="testLifecycle" id="' . $class . '::testLifecycle"/></testCaseClass>';
		}
		file_put_contents($file, $xml . '</testCaseClassList>');
		return $file;
	}
}
