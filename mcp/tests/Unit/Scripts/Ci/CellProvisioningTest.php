<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A cell without an app it was asked for fails, instead of passing with every test of the app skipped. The engine and the downloads are stand-ins. */
final class CellProvisioningTest extends TestCase {
	private const CI = __DIR__ . '/../../../Integration/ci/';
	/** Everything a cell may have, by what the harness calls it, and the command that fails when it cannot be installed. */
	private const PARTS = [
		'groupfolders' => 'app:enable groupfolders', 'files_external' => 'app:enable files_external', 'talk' => 'app:enable spreed', 'notes' => 'app:enable notes',
		'calendar' => 'app:enable calendar', 'contacts' => 'app:enable contacts', 'guests' => 'guests.tar.gz', 'activity' => 'app:enable activity', 'deck' => 'app:enable deck',
		'mail' => 'app:enable mail', 'tables' => 'app:enable tables', 'forms' => 'app:enable forms', 'polls' => 'app:enable polls', 'collectives' => 'app:enable collectives', 'news' => 'app:enable news',
	];
	private const WITH_ALL = ['MCP_IT_WITH_DECK' => '1', 'MCP_IT_WITH_MAIL' => '1', 'MCP_IT_WITH_TABLES' => '1', 'MCP_IT_WITH_FORMS' => '1', 'MCP_IT_WITH_POLLS' => '1', 'MCP_IT_WITH_COLLECTIVES' => '1', 'MCP_IT_WITH_NEWS' => '1'];
	/** Writes down the version it is asked to download, unless the address has what must fail. */
	private const CURL = <<<'SH'
		for url in "$@"; do case "$url" in https:*) break ;; esac; done
		case "$url" in *"${MCP_TEST_FAILS:-no such thing}"*) exit 22 ;; esac
		file=${url##*/}
		version=${url%/*}
		version=${version##*/}
		echo "${version#v}" > "$RUNNER_TEMP/version-${file%%[-.]*}"
		while [ $# -gt 0 ]; do [ "$1" != -o ] || : > "$2"; shift; done
		SH;
	/** Writes down its calls and answers as the server would, unless the call has what must fail, with no answer or, for MCP_TEST_BREAKS, after it. */
	private const DOCKER = <<<'SH'
		{ printf '<%s>' "$@"; echo; } >> "$RUNNER_TEMP/docker.log"
		case "$*" in
			*"${MCP_TEST_FAILS:-no such thing}"*) exit 1 ;;
			'exec -i '*) cat > /dev/null ;;
			*' uidvalidity '*) echo 'uidvalidity=1' ;;
			*' status --output=json') echo '{"installed":true}' ;;
			*' config:app:get mcp '*) echo 1.0.0 ;;
			*' config:app:get '*) cat "$RUNNER_TEMP/version-$(echo "$*" | sed 's/.* config:app:get \([a-z]*\) .*/\1/')" ;;
			*'groupfolders:create '*|*'files_external:create '*) echo 1 ;;
			*'mail:account:create-imap '*) echo 'Account 1 for someone' ;;
		esac
		case "$*" in *"${MCP_TEST_BREAKS:-no such thing}"*) exit 9 ;; esac
		SH;

	private string $folder;

	/** @return void stand-ins for the engine, the downloads and their checksums */
	protected function setUp(): void {
		$this->folder = sys_get_temp_dir() . '/mcp cell ' . bin2hex(random_bytes(6));
		mkdir($this->folder . '/bin', 0700, true);
		mkdir($this->folder . '/mcp-it/artifacts', 0700, true);
		foreach (['docker' => self::DOCKER, 'curl' => self::CURL, 'sha256sum' => 'cat >/dev/null', 'shasum' => 'cat >/dev/null', 'colima' => 'exit 1'] as $name => $body) {
			file_put_contents("$this->folder/bin/$name", "#!/bin/sh\n$body\n");
			chmod("$this->folder/bin/$name", 0700);
		}
	}

	/** @return void removes the folder of the test */
	protected function tearDown(): void {
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($files as $file) {
			$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($this->folder);
	}

	/** @return iterable<string, array{string, string, string, string}> app, variable, server major and release asked for */
	public static function unknownReleases(): iterable {
		foreach ([
			['TABLES', 'MCP_IT_TABLES_RELEASE', '35', '2.3.2'], ['TABLES', 'MCP_IT_TABLES_RELEASE', '35', 'v2.5.0'], ['TABLES', 'MCP_IT_TABLES_RELEASE', '34', '2.5.0'],
			['COLLECTIVES', 'MCP_IT_COLLECTIVES_RELEASE', '35', '4.6.0'], ['NEWS', 'MCP_IT_NEWS_RELEASE', '35', '28.7.0'], ['NEWS', 'MCP_IT_NEWS_RELEASE', '34', '1.0.0'],
			['FORMS', 'MCP_IT_FORMS_ANALYSIS_PIN', '35', '5.5.2'], ['FORMS', 'MCP_IT_FORMS_ANALYSIS_PIN', '34', '5.4.6'],
		] as $case) {
			yield "$case[1]=$case[3] on NC$case[2]" => $case;
		}
	}

	/** @param string $app as in MCP_IT_WITH_* @param string $variable that asks for the release @param string $major server major @param string $release release asked for @return void it ends before anything is started, with the reason */
	#[DataProvider('unknownReleases')]
	public function testAnUnknownReleaseEndsTheRunAtOnce(string $app, string $variable, string $major, string $release): void {
		foreach ([['run-local.sh', $major, 'mariadb', 'fresh'], ['harness.sh', 'packages'], ['harness.sh', 'provision'], ['harness.sh', 'test']] as $command) {
			foreach ($command[1] === 'provision' ? ['0', '1'] : ['1'] as $with) {
				[$status, $out] = $this->execute($command, ['MCP_IT_NC' => $major, "MCP_IT_WITH_$app" => $with, $variable => $release]);
				self::assertNotSame(0, $status, $out);
				self::assertStringContainsString($variable, $out);
				self::assertFileDoesNotExist($this->folder . '/docker.log');
				self::assertFileDoesNotExist($this->folder . '/mcp-it/provision-failures');
			}
		}
	}

	/** @return iterable<string, array{array<string, string>}> releases the workflow and the README name, by cell */
	public static function pinnedReleases(): iterable {
		yield 'defaults of NC35' => [[]];
		yield 'asked for on NC35' => [['MCP_IT_TABLES_RELEASE' => '2.5.0', 'MCP_IT_COLLECTIVES_RELEASE' => '4.9.0', 'MCP_IT_NEWS_RELEASE' => '29.0.0', 'MCP_IT_FORMS_ANALYSIS_PIN' => '5.4.6']];
		yield 'NC34' => [['MCP_IT_NC' => '34', 'MCP_IT_COLLECTIVES_RELEASE' => '4.8.0', 'MCP_IT_NEWS_RELEASE' => '29.0.0']];
		yield 'NC35, SQLite' => [['MCP_IT_DB' => 'sqlite', 'MCP_IT_COLLECTIVES_RELEASE' => '4.7.1']];
	}

	/** @param array<string, string> $releases of the cell @return void a cell with everything installed goes on, and its tests know what it has */
	#[DataProvider('pinnedReleases')]
	public function testACellWithEverythingInstalledGoesOn(array $releases): void {
		[$status, $out] = $this->execute(['harness.sh', 'provision'], $releases + self::WITH_ALL);
		self::assertSame(0, $status, $out);
		foreach (array_keys(self::PARTS) as $part) {
			self::assertStringContainsString("$part: provisioned", $out);
		}
		file_put_contents($this->folder . '/mcp-it/expected-version', '1.0.0');
		[$status, $out] = $this->execute(['harness.sh', 'test'], $releases + self::WITH_ALL);
		self::assertSame(0, $status, $out);
		$calls = file($this->folder . '/docker.log') ?: [];
		foreach (['MAIL', 'TABLES', 'FORMS', 'POLLS', 'COLLECTIVES', 'NEWS'] as $app) {
			self::assertStringContainsString("<-e><MCP_IT_WITH_$app=1>", (string)end($calls), 'or its tests would skip themselves');
		}
	}

	/** @return iterable<string, array{string, string}> part and what fails */
	public static function failures(): iterable {
		foreach (self::PARTS as $part => $command) {
			yield $part => [$part, $command];
		}
		foreach (['mail', 'tables', 'forms', 'polls', 'collectives', 'news'] as $app) {
			yield "download of $app" => [$app, "/$app/releases/"];
		}
	}

	/** @param string $part what is missing @param string $fails command or address that fails @return void one missing part ends the cell, after the others were tried */
	#[DataProvider('failures')]
	public function testOnePartThatIsMissingEndsTheCell(string $part, string $fails): void {
		[$status, $out] = $this->execute(['harness.sh', 'provision'], ['MCP_TEST_FAILS' => $fails, 'MCP_IT_WITH_' . strtoupper($part) => '1']);
		self::assertNotSame(0, $status, $out);
		self::assertStringContainsString("Not provisioned, so the selected tests that use them would be skipped: $part (see", $out);
		foreach (['groupfolders', 'files_external', 'talk', 'notes', 'calendar', 'contacts', 'guests', 'activity'] as $other) {
			self::assertStringContainsString($other . ($other === $part ? ': FAILED' : ': provisioned'), $out);
		}
	}

	/** @return iterable<string, array{string, string}> part and the command that answers and then ends with an error */
	public static function brokenAnswers(): iterable {
		yield 'groupfolders' => ['groupfolders', 'groupfolders:create'];
		yield 'files_external' => ['files_external', 'files_external:create'];
		yield 'mail' => ['mail', ' uidvalidity '];
		foreach (['deck', 'mail', 'tables', 'forms', 'polls', 'collectives', 'news'] as $app) {
			yield "version of $app" => [$app, "config:app:get $app "];
		}
	}

	/** @param string $part part @param string $breaks command that answers and then ends with an error @return void the answer does not hide the error */
	#[DataProvider('brokenAnswers')]
	public function testAnAnswerDoesNotHideTheError(string $part, string $breaks): void {
		[$status, $out] = $this->execute(['harness.sh', 'provision'], ['MCP_TEST_BREAKS' => $breaks, 'MCP_IT_WITH_' . strtoupper($part) => '1']);
		self::assertNotSame(0, $status, $out);
		self::assertStringContainsString("$part: FAILED (exit 9)", $out);
	}

	/** @return iterable<string, array{string, string}> server major and an app the release probe does not use */
	public static function probes(): iterable {
		foreach (['34', '35'] as $major) {
			foreach (['news', 'deck', 'contacts'] as $app) {
				yield "NC$major without $app" => [$major, $app];
			}
		}
	}

	/** @param string $major server major @param string $app that fails @return void the release probe of the workflow gets to its tests, with a warning that names the app */
	#[DataProvider('probes')]
	public function testAnAppTheSelectedTestsDoNotUseIsAWarning(string $major, string $app): void {
		$workflow = (string)file_get_contents(dirname(__DIR__, 5) . '/.github/workflows/integration.yml');
		self::assertSame(1, preg_match("/^      MCP_IT_PHPUNIT_ARGS: .*'calendar-fold' && '([^']+)'/m", $workflow, $filter), 'for every step of the job');
		$probe = ['MCP_TEST_FAILS' => "app:enable $app", 'MCP_IT_NC' => $major, 'MCP_IT_MODE' => 'upgrade', 'MCP_IT_CI_REPORTS' => '1', 'MCP_IT_SHARD' => '0', 'MCP_IT_SHARDS' => '2',
			'MCP_IT_COLLECTIVES_RELEASE' => $major === '34' ? '4.8.0' : '4.9.0', 'MCP_IT_NEWS_RELEASE' => $major === '34' ? '29.0.0' : '', 'MCP_IT_PHPUNIT_ARGS' => $filter[1]] + self::WITH_ALL;
		file_put_contents($this->folder . '/mcp-it/expected-version', '1.0.0');
		[$status, $out] = $this->execute(['harness.sh', 'provision'], $probe);
		self::assertSame(0, $status, $out);
		self::assertStringContainsString("$app: FAILED", $out);
		self::assertStringContainsString('calendar: provisioned', $out);
		self::assertStringContainsString("WARNING: not provisioned, but the selected tests do not use: $app (see", $out);
		foreach (['report', 'test'] as $step) {
			[$status, $out] = $this->execute(['harness.sh', $step], $probe);
			self::assertSame(0, $status, $out);
		}
		$calls = file($this->folder . '/docker.log') ?: [];
		self::assertStringContainsString('<--filter><ReleaseUpgradeTest>', (string)end($calls));
		self::assertStringContainsString("<MCP_IT_PROVISION_FAILURES=><-e><MCP_IT_PROVISION_WARNINGS=$app>", (string)end($calls));
		self::assertStringContainsString("not used by the selected tests: $app\n", (string)file_get_contents($this->folder . '/mcp-it/artifacts/runtime.md'));
	}

	/** @return void the same app ends the cell when its tests are the selected ones, by a filter or by the shard */
	public function testAnAppTheSelectedTestsUseEndsTheCell(): void {
		foreach ([['MCP_IT_PHPUNIT_ARGS' => '--filter NewsModuleTest'], ['MCP_IT_CI_REPORTS' => '1', 'MCP_IT_SHARD' => '2', 'MCP_IT_SHARDS' => '3']] as $selection) {
			[$status, $out] = $this->execute(['harness.sh', 'provision'], $selection + ['MCP_TEST_FAILS' => 'app:enable news', 'MCP_IT_WITH_NEWS' => '1']);
			self::assertNotSame(0, $status, $out);
			self::assertStringContainsString('would be skipped: news (see', $out);
		}
	}

	/** @return void the shard with ProvisioningTest::testNothingFailedToProvision, which reads the failures, is not failed by an app of another shard */
	public function testAnAppOfAnotherShardDoesNotReachTheProvisioningTest(): void {
		$cell = ['MCP_IT_CI_REPORTS' => '1', 'MCP_IT_SHARD' => '1', 'MCP_IT_SHARDS' => '3'] + self::WITH_ALL;
		file_put_contents($this->folder . '/mcp-it/expected-version', '1.0.0');
		foreach (['app:enable news' => ['', 'news'], 'app:enable' => ['groupfolders files_external talk notes calendar activity deck mail', 'contacts tables forms polls collectives news']] as $fails => [$failures, $warnings]) {
			[$status, $out] = $this->execute(['harness.sh', 'provision'], ['MCP_TEST_FAILS' => $fails] + $cell);
			self::assertSame($failures === '', $status === 0, $out);
			self::assertStringContainsString("do not use: $warnings (see", $out);
			[$status, $out] = $this->execute(['harness.sh', 'test'], $cell);
			self::assertSame(0, $status, $out);
			$calls = file($this->folder . '/docker.log') ?: [];
			self::assertStringContainsString("<MCP_IT_PROVISION_FAILURES=$failures><-e><MCP_IT_PROVISION_WARNINGS=$warnings>", (string)end($calls));
			self::assertSame(1, preg_match('/<--filter><([^>]+)>/', (string)end($calls), $filter));
			self::assertSame(1, preg_match($filter[1], 'OCA\\Mcp\\Tests\\Integration\\Exclusion\\ProvisioningTest::testNothingFailedToProvision'));
		}
	}

	/** @return void a checkout may have spaces in its path, as on a Mac */
	public function testACheckoutWithSpacesInItsPathWorks(): void {
		$checkout = $this->folder . '/my own checkout';
		symlink(dirname(__DIR__, 5), $checkout);
		file_put_contents($this->folder . '/mcp-it/expected-version', '1.0.0');
		foreach (['start-nextcloud', 'provision', 'test', 'collect'] as $step) {
			[$status, $out] = $this->execute(['harness.sh', $step], self::WITH_ALL, $checkout . '/mcp/tests/Integration/ci/');
			self::assertSame(0, $status, "$step: $out");
		}
		$calls = (string)file_get_contents($this->folder . '/docker.log');
		self::assertStringContainsString("<-v><$checkout/mcp/tests/Integration/ci/crash-evidence/apache-coredump.conf:/etc/apache2/conf-enabled/mcp-it-coredump.conf:ro><-e><PHP_OPCACHE", $calls);
		self::assertStringContainsString("<-v><$checkout:/mcp-it-src:ro>", $calls);
	}

	/** @param list<string> $command script and arguments @param array<string, string> $environment of the cell @param string $scripts folder of the scripts @return array{int, string} exit status and output */
	private function execute(array $command, array $environment, string $scripts = self::CI): array {
		$command[0] = $scripts . $command[0];
		$output = $this->folder . '/output';
		$process = proc_open(['/bin/sh', ...$command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']], $pipes, null,
			$environment + ['PATH' => $this->folder . '/bin:' . getenv('PATH'), 'HOME' => $this->folder, 'RUNNER_TEMP' => $this->folder, 'GITHUB_ACTIONS' => 'true', 'MCP_IT_NC' => '35',
				'MCP_IT_NC_IMAGE' => 'none', 'MCP_IT_DB' => 'mariadb', 'MCP_IT_MODE' => 'fresh', 'MCP_IT_WITH_DECK' => '0']);
		self::assertIsResource($process);
		$status = proc_close($process);
		return [$status, (string)file_get_contents($output)];
	}
}
