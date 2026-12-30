<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts\Ci;

use OCA\Mcp\Scripts\Ci\PhpunitIntegration;
use OCA\Mcp\Scripts\Ci\PhpunitMatrix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleXMLElement;

require_once __DIR__ . '/../../../../scripts/ci/PhpunitMatrix.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitCoverage.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitIntegration.php';
require_once __DIR__ . '/../../../../scripts/ci/PhpunitProfiles.php';

/** Exercises the CI entry points against files laid out as downloaded artifacts. */
final class PhpunitMatrixTest extends TestCase {
	private const INTEGRATION = 'OCA\\Mcp\\Tests\\Integration\\';
	private const DECK = self::INTEGRATION . 'Deck\\MatrixExampleTest::testDeck';
	private const CALENDAR = self::INTEGRATION . 'Calendar\\MatrixExampleTest::testCalendar';
	private const FOLD = self::INTEGRATION . 'Compat\\ReleaseUpgradeTest::testCalendarGrantFoldFromFifteen';
	private const FIRST_CELL = 'integration-reports-nc34-mariadb-fresh';
	private const FIRST_PROBE = 'integration-reports-nc34-mariadb-upgrade-v1.5.0';

	/** @var string Temporary root for one aggregate verification. */
	private string $root;

	/** @return void Allocate a clean download tree for each test. */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/mcp-ci-matrix-' . bin2hex(random_bytes(6));
		mkdir($this->root);
	}

	/** @return void Remove the synthetic download tree. */
	protected function tearDown(): void {
		$entries = new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS);
		foreach (new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
			$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($this->root);
	}

	/** @return void Verify the complete unit inventory independently for all four PHP versions. */
	public function testUnitMatrixAccountsForEveryVersionAndGroup(): void {
		$this->unitArtifacts();
		$this->expectOutputRegex('/PHP 8\.2.*14 cases.*PHP 8\.3.*14 cases.*PHP 8\.4.*14 cases.*PHP 8\.5.*14 cases/s');
		PhpunitMatrix::verifyUnit($this->root);
	}

	/** @return void A report on one PHP version cannot satisfy a different version. */
	public function testUnitMatrixRejectsAMissingWorkerReport(): void {
		$this->unitArtifacts();
		unlink($this->root . '/phpunit-reports-8.4-supported/supported-rest.xml');
		$this->expectOutputRegex('/PHP 8\.4/');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('/phpunit-reports-8.4-supported/supported-rest.xml');
		PhpunitMatrix::verifyUnit($this->root);
	}

	/** @return void Verify every cell and both probes, even though each probe inventory includes other directories. */
	public function testIntegrationMatrixAccountsForEveryCellAndScopesTheProbes(): void {
		$this->integrationArtifacts();
		$this->expectOutputRegex('/nc35-pgsql-upgrade.*- 4:.*nc34-mariadb-upgrade-v1\.5\.0.*4 cases, no gaps or duplicates \(1 expected skips\).*nc35-mariadb-upgrade-v1\.5\.0.*4 cases, no gaps or duplicates \(1 expected skips\)/s');
		PhpunitMatrix::verifyIntegration($this->root);
	}

	/** @return void Only the regular cells pinned to Mail 5 skip the Mail 6 Sent-copy test. */
	public function testSentCopySkipIsLimitedToTheRegularIntegrationCells(): void {
		$test = 'OCA\\Mcp\\Tests\\Integration\\Mail\\McpMailReplyTest::testReplyWhenSentCopyIsDisabled';
		foreach (PhpunitIntegration::cells() as $cell => $shards) {
			self::assertSame($shards > 0, in_array($test, PhpunitIntegration::expectedSkips($cell), true), $cell);
		}
	}

	/** @return iterable<string,array{string,string}> Damaged reports and the expected gate errors. */
	public static function integrationDefects(): iterable {
		yield 'missing shard' => ['shard', '/integration-reports-nc34-mariadb-fresh-shard-2/inventory.xml'];
		yield 'missing JUnit' => ['junit', '/integration-reports-nc34-mariadb-fresh-shard-2/junit.xml'];
		yield 'extra artifact' => ['artifact', 'Test artifact mismatch; missing=; unexpected='];
		yield 'different inventories' => ['inventory', 'Worker inventory differs:'];
		yield 'omitted result' => ['omitted', 'inventory mismatch; missing='];
		yield 'test in two shards' => ['duplicate', 'Test executed twice: ' . self::DECK];
		yield 'unexpected skip' => ['skip', 'Unexpected skipped test: ' . self::DECK];
		yield 'expected skip becomes a pass' => ['executed', 'Expected skipped cases changed: ' . self::FOLD];
		yield 'probe ran beyond its scope' => ['probe', 'probe: inventory mismatch; missing=[]; unexpected='];
	}

	/**
	 * Rejects missing reports, inconsistent inventories and changes in reported coverage.
	 * @param string $defect Fixture mutation.
	 * @param string $message Expected gate error.
	 * @return void
	 */
	#[DataProvider('integrationDefects')]
	public function testIntegrationMatrixRejectsDamagedCoverage(string $defect, string $message): void {
		$this->integrationArtifacts();
		$first = $this->root . '/' . self::FIRST_CELL . '-shard-1';
		$second = $this->root . '/' . self::FIRST_CELL . '-shard-2';
		switch ($defect) {
			case 'shard':
				unlink($second . '/inventory.xml');
				unlink($second . '/junit.xml');
				rmdir($second);
				break;
			case 'junit':
				unlink($second . '/junit.xml');
				break;
			case 'artifact':
				mkdir($this->root . '/integration-reports-extra');
				break;
			case 'inventory':
				$inventory = new SimpleXMLElement($second . '/inventory.xml', dataIsURL: true);
				$this->addInventoryCase($inventory, self::INTEGRATION . 'NewFolder\\MatrixExampleTest::testExtra');
				$inventory->asXML($second . '/inventory.xml');
				break;
			case 'omitted':
				$report = new SimpleXMLElement($second . '/junit.xml', dataIsURL: true);
				$case = $report->xpath('testcase[@name="testCalendar"]')[0];
				unset($case[0]);
				$report->asXML($second . '/junit.xml');
				break;
			case 'duplicate':
				$this->appendResult($second, self::DECK);
				break;
			case 'skip':
				$report = new SimpleXMLElement($first . '/junit.xml', dataIsURL: true);
				$report->xpath('testcase[@name="testDeck"]')[0]->addChild('skipped');
				$report->asXML($first . '/junit.xml');
				break;
			case 'executed':
				$report = new SimpleXMLElement($second . '/junit.xml', dataIsURL: true);
				unset($report->xpath('testcase[@name="testCalendarGrantFoldFromFifteen"]')[0]->skipped);
				$report->asXML($second . '/junit.xml');
				break;
			case 'probe':
				$this->appendResult($this->root . '/' . self::FIRST_PROBE, self::DECK);
				break;
		}

		$this->expectOutputRegex('/nc34-mariadb-fresh/');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($message);
		PhpunitMatrix::verifyIntegration($this->root);
	}

	/** @return void Build the fixed unit report layout with one named and one numeric dataset. */
	private function unitArtifacts(): void {
		$unit = 'OCA\\Mcp\\Tests\\Unit\\';
		$contract = $unit . 'Contract\\EffectContracts\\';
		$groups = [
			'dev-r4' => ['dev-r4' => [$unit . 'Scripts\\Dev\\MoveEquivalenceR4RepositoryTest::testMove']],
			'dev-rest' => ['dev-rest' => [$unit . 'Scripts\\Dev\\MatrixExampleTest::testMove']],
			'supported' => [
				'oracle' => [
					$contract . 'CalendarEffectsContractTest::testCreationOfAnEvent',
					$contract . 'CalendarCancellationEffectsContractTest::testCancellingOneOccurrence',
					$contract . 'CalendarWritesEffectsContractTest::testMovingAnEvent',
					$contract . 'CalendarWritesEffectsContractTest::testDeletingAnEvent',
					$contract . 'CalendarWritesEffectsContractTest::testTransferringAnEvent',
					$contract . 'TasksEffectsContractTest::testCreationOfATask',
					$contract . 'TasksWritesEffectsContractTest::testCompletionOfATask',
				],
				'recordings' => [
					$contract . 'AdminSettingsEffectsContractTest::testCheckoutLimit',
					$contract . 'FilesUploadRestoreEffectsContractTest::testUploadAndTheCreateRoute',
				],
				'supported-modules' => [$unit . 'Modules\\MatrixExampleTest::testModule'],
				'supported-rest' => [$unit . 'NewFolder\\MatrixExampleTest::testDataset#0', $unit . 'NewFolder\\MatrixExampleTest::testDataset#A name'],
			],
		];
		$cases = [];
		foreach ($groups as $reports) {
			foreach ($reports as $ids) {
				array_push($cases, ...$ids);
			}
		}
		$inventory = $this->inventory($cases);
		foreach (['8.2', '8.3', '8.4', '8.5'] as $version) {
			foreach ($groups as $group => $reports) {
				$directory = $this->root . "/phpunit-reports-$version-$group";
				mkdir($directory);
				$inventory->asXML($directory . '/inventory.xml');
				foreach ($reports as $profile => $ids) {
					$this->writeReport($directory . "/$profile.xml", $ids);
				}
			}
		}
	}

	/** @return void Build the Integration tree, including full inventories behind both focused probes. */
	private function integrationArtifacts(): void {
		$cells = PhpunitIntegration::cells();
		$skips = [];
		$cases = [self::DECK, self::CALENDAR, self::INTEGRATION . 'Files\\MatrixExampleTest::testFiles'];
		foreach (array_keys($cells) as $cell) {
			$skips[$cell] = PhpunitIntegration::expectedSkips($cell);
			array_push($cases, ...$skips[$cell]);
		}
		$cases = array_unique($cases);
		$inventory = $this->inventory($cases);
		foreach ($cells as $cell => $count) {
			foreach (PhpunitIntegration::filters($count) as $shard => $filter) {
				$directory = $this->root . '/integration-reports-' . $cell . ($count === 0 ? '' : "-shard-$shard");
				mkdir($directory);
				$inventory->asXML($directory . '/inventory.xml');
				$selected = array_filter($cases, static fn (string $id): bool => preg_match($filter, $id) === 1);
				$this->writeReport($directory . '/junit.xml', $selected, $skips[$cell]);
			}
		}
	}

	/**
	 * Builds an inventory in the PHPUnit list-tests XML format.
	 * @param array<int,string> $identities Test identities.
	 * @return SimpleXMLElement Synthetic official inventory.
	 */
	private function inventory(array $identities): SimpleXMLElement {
		$inventory = new SimpleXMLElement('<testCaseClassList/>');
		foreach ($identities as $id) {
			$this->addInventoryCase($inventory, $id);
		}
		return $inventory;
	}

	/**
	 * Appends one identity in the PHPUnit inventory format.
	 * @param SimpleXMLElement $inventory Official inventory root.
	 * @param string $id Test identity including any dataset.
	 * @return void
	 */
	private function addInventoryCase(SimpleXMLElement $inventory, string $id): void {
		[$class, $method] = $this->splitIdentity($id);
		$entry = $inventory->addChild('testCaseClass');
		$entry->addAttribute('name', $class);
		$methodEntry = $entry->addChild('testCaseMethod');
		$methodEntry->addAttribute('name', $method);
		$methodEntry->addAttribute('id', $id);
	}

	/**
	 * Writes JUnit results for one worker, optionally reporting declared skips.
	 * @param string $file Result path.
	 * @param array<int,string> $ids Reported test identities.
	 * @param list<string> $skips Expected skipped identities.
	 * @return void
	 */
	private function writeReport(string $file, array $ids, array $skips = []): void {
		$report = new SimpleXMLElement('<testsuite/>');
		foreach ($ids as $id) {
			$this->addResult($report, $id, in_array($id, $skips, true));
		}
		$report->asXML($file);
	}

	/**
	 * Appends a passing result to an existing report to simulate a second worker running it.
	 * @param string $directory Artifact directory.
	 * @param string $id Test identity.
	 * @return void
	 */
	private function appendResult(string $directory, string $id): void {
		$file = $directory . '/junit.xml';
		$report = new SimpleXMLElement($file, dataIsURL: true);
		$this->addResult($report, $id, false);
		$report->asXML($file);
	}

	/**
	 * Adds an individual execution to a JUnit report.
	 * @param SimpleXMLElement $report JUnit report root.
	 * @param string $id Test identity.
	 * @param bool $skipped Whether the execution reported a skip.
	 * @return void
	 */
	private function addResult(SimpleXMLElement $report, string $id, bool $skipped): void {
		[$class, $method] = $this->splitIdentity($id);
		$case = $report->addChild('testcase');
		$case->addAttribute('class', $class);
		$case->addAttribute('name', $method);
		if ($skipped) {
			$case->addChild('skipped');
		}
	}

	/**
	 * Splits the fixture identity and formats the PHPUnit dataset display name.
	 * @param string $id Test identity in class::method#dataset notation.
	 * @return array{string,string} Class and display method name.
	 */
	private function splitIdentity(string $id): array {
		[$class, $method] = explode('::', $id, 2);
		if (str_contains($method, '#')) {
			[$method, $dataset] = explode('#', $method, 2);
			$method .= ' with data set ' . (ctype_digit($dataset) ? '#' . $dataset : '"' . $dataset . '"');
		}
		return [$class, $method];
	}
}
