<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\ImportCopy;
use OCA\Mcp\Modules\Tables\Presentation\ImportMessages;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\MemoryAppData;
use OCP\Files\AppData\IAppDataFactory;
use PHPUnit\Framework\TestCase;

/** The copy Tables imports holds the approved bytes, and is gone afterwards however the import ended. */
final class ImportCopyTest extends TestCase {
	private MemoryAppData $data;
	private ImportCopy $copies;

	/** @return void */
	protected function setUp(): void {
		$this->data = new MemoryAppData();
		$factory = $this->createStub(IAppDataFactory::class);
		$factory->method('get')->willReturnMap([['tables', $this->data]]);
		$this->copies = new ImportCopy($factory);
	}

	/** @return void the work sees the bytes under a name of its own, in a folder that is made when missing */
	public function testTheWorkSeesTheBytes(): void {
		$names = [];
		for ($run = 0; $run < 2; $run++) {
			$this->assertSame('done', $this->copies->with(7, 'xlsx', 'approved', function (string $name) use (&$names): string {
				$this->assertSame('approved', $this->data->getFile($name)->getContent());
				$names[] = $name;
				return 'done';
			}));
			$this->assertSame([], $this->data->files);
		}
		$this->assertCount(2, array_unique($names));
		$this->assertMatchesRegularExpression('/^mcp_7_[0-9a-f]{32}\.xlsx$/', $names[0]);
	}

	/** @return void a failure of the work is its own, and the copy is gone */
	public function testAFailureOfTheWorkRemovesTheCopy(): void {
		$failure = new \RuntimeException('import broke off');
		try {
			$this->copies->with(7, 'csv', 'approved', static fn () => throw $failure);
			$this->fail('the failure was lost');
		} catch (\RuntimeException $caught) {
			$this->assertSame($failure, $caught);
		}
		$this->assertSame([], $this->data->files);
	}

	/** @return void without a copy of the very bytes the work does not start */
	public function testNoWorkWithoutTheBytes(): void {
		foreach (['full' => true, 'keeps' => 'cut'] as $state => $value) {
			$this->data->full = false;
			$this->data->$state = $value;
			try {
				$this->copies->with(7, 'csv', 'approved', fn () => $this->fail('the work started'));
			} catch (ToolFailure $refusal) {
				$this->assertSame(ImportMessages::notStarted(), $refusal->getMessage());
			}
			$this->assertSame([], $this->data->files);
		}
	}

	/** @return void what a request that died left behind goes after an hour; files of Tables and of a running import stay */
	public function testOnlyOldCopiesOfThisAppAreSwept(): void {
		$old = time() - 3_700;
		$this->data->exists = true;
		$this->data->files = ['mcp_1_old.csv' => ['content' => '', 'time' => $old], 'mcp_1_new.csv' => ['content' => '', 'time' => time() - 60],
			'import_1.csv' => ['content' => '', 'time' => $old]];
		$this->copies->with(7, 'csv', 'approved', static fn (): bool => true);
		$this->assertSame(['mcp_1_new.csv', 'import_1.csv'], array_keys($this->data->files));

		$this->data->files['mcp_2_old.csv'] = ['content' => '', 'time' => $old];
		$this->copies->sweep();
		$this->assertSame(['mcp_1_new.csv', 'import_1.csv'], array_keys($this->data->files), 'and without an import');
	}

	/** @return void without the folder there is nothing to sweep, and none is made */
	public function testASweepMakesNoFolder(): void {
		$this->copies->sweep();
		$this->assertFalse($this->data->exists);
	}

	/** @return void a copy that stays hides neither the result nor the next import, and goes when the request ends */
	public function testACopyThatCannotBeRemovedGoesAtTheEndOfTheRequest(): void {
		$this->data->exists = true;
		$this->data->files = ['mcp_1_old.csv' => ['content' => '', 'time' => time() - 3_700]];
		$this->data->stuck = true;
		for ($run = 0; $run < 2; $run++) {
			$this->assertSame('done', $this->copies->with(7, 'csv', 'approved', static fn (): string => 'done'));
		}
		$this->assertCount(3, $this->data->files);
		$this->copies->finish();
		$this->assertCount(3, $this->data->files, 'the end of the request does not fail either');

		$this->data->stuck = false;
		$this->copies->finish();
		$this->assertSame(['mcp_1_old.csv'], array_keys($this->data->files));
		$this->copies->finish();
		$this->copies->sweep();
		$this->assertSame([], $this->data->files);
	}

	/** @return void a request that ends in the middle of the work still has its copy to remove */
	public function testTheCopyOfARunningImportIsKnown(): void {
		$this->copies->with(7, 'csv', 'approved', function (): void {
			$this->assertCount(1, $this->data->files);
			$this->copies->finish();
			$this->assertSame([], $this->data->files);
		});
	}
}
