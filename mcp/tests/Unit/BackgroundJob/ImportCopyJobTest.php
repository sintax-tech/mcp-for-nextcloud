<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\BackgroundJob;

use OCA\Mcp\BackgroundJob\ImportCopyJob;
use OCA\Mcp\Modules\Tables\Integration\ImportCopy;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\MemoryAppData;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\AppData\IAppDataFactory;
use PHPUnit\Framework\TestCase;

/** The job of the server that removes what a killed import into Tables left behind. */
final class ImportCopyJobTest extends TestCase {
	/** @return void the app registers it for every hour, and only copies older than that go */
	public function testTheHourlyJobRemovesOldCopies(): void {
		$jobs = array_map('strval', iterator_to_array(simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml')->{'background-jobs'}->job, false));
		$this->assertContains(ImportCopyJob::class, $jobs);
		$data = $this->data();
		$job = $this->job($data, '2.5.0');
		$this->assertSame(3_600, $job->getInterval());
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		$this->assertSame(['mcp_1_new.csv', 'import_1.csv'], array_keys($data->files));
	}

	/** @return void a server without Tables is not asked for its app data, which would make a folder for it */
	public function testWithoutTablesNothingIsAsked(): void {
		$data = $this->data();
		$job = $this->job($data, '0');
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		$this->assertCount(3, $data->files);
	}

	/** @return MemoryAppData an old and a new copy, and an old file of Tables itself */
	private function data(): MemoryAppData {
		$data = new MemoryAppData();
		$data->exists = true;
		$data->files = ['mcp_1_old.csv' => ['content' => '', 'time' => time() - 3_700], 'mcp_1_new.csv' => ['content' => '', 'time' => time() - 3_000],
			'import_1.csv' => ['content' => '', 'time' => time() - 90_000]];
		return $data;
	}

	/** @param MemoryAppData $data app data of Tables @param string $version its version, "0" when it is not there @return ImportCopyJob the job */
	private function job(MemoryAppData $data, string $version): ImportCopyJob {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturnMap([['tables', true, $version], ['tables', $version]]);
		$factory = $this->createStub(IAppDataFactory::class);
		$factory->method('get')->willReturnMap([['tables', $data]]);
		return new ImportCopyJob($this->createStub(ITimeFactory::class), $apps, new ImportCopy($factory));
	}
}
