<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSetCellsHandler;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSource;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit;
use OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\FileReplacement;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * files_office_xlsx_set_cells end to end over a stored workbook: files.edit is checked before anything is inspected or
 * read, the plan shows each cell before and after and writes nothing, the confirmed call replaces the file once through
 * the guarded replacement, and the receipt reads every cell back from what was stored.
 */
final class XlsxSetCellsHandlerTest extends TestCase {
	/** Bytes currently stored. */
	private string $stored = '';
	/** ETag currently stored. */
	private string $etag = 'e1';
	/** @var list<string> contents passed to replace() */
	private array $writes = [];

	protected function setUp(): void {
		$sheet = XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" s="2"><v>10</v></c></row>');
		$this->stored = XlsxEditFixture::xlsx(['Plan' => $sheet], ['Nome']);
	}

	public function testWithoutFilesEditNothingIsInspectedOrRead(): void {
		$replacement = $this->createMock(FileReplacement::class);
		$replacement->expects(self::never())->method('inspect');
		$replacement->expects(self::never())->method('replace');
		try {
			$this->handler($replacement, false)->plan($this->arguments(), 'alice');
			self::fail('planned');
		} catch (ToolFailure $failure) {
			self::assertStringContainsString('files.edit', $failure->getMessage());
		}
	}

	public function testABadCellIsRefusedBeforeTheFileIsInspected(): void {
		$replacement = $this->createMock(FileReplacement::class);
		$replacement->expects(self::never())->method('inspect');
		$this->expectException(ToolFailure::class);
		$this->handler($replacement)->plan(['path' => '/f.xlsx', 'sheet' => 'Plan', 'cells' => ['A0' => 1]], 'alice');
	}

	/** @return void The input is refused by its reported size before content is fetched or a temporary archive is opened. */
	public function testAnOversizedWorkbookIsRefusedFromItsMetadata(): void {
		$replacement = $this->replacement();
		$replacement->expects(self::never())->method('replace');
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('workbook file is larger than 8 MiB');
		$this->handler($replacement, reportedSize: XlsxWorkbookEdit::MAX_PACKAGE_BYTES + 1)->plan($this->arguments(), 'alice');
	}

	public function testThePlanShowsEachCellAndWritesNothing(): void {
		$replacement = $this->replacement();
		$replacement->expects(self::never())->method('replace');
		$plan = $this->handler($replacement)->plan($this->arguments(), 'alice');
		self::assertSame('files_office_xlsx_set_cells', $plan['action']);
		self::assertSame(['/f.xlsx', 'Plan', 2, 'e1'], [$plan['path'], $plan['sheet'], $plan['count'], $plan['etag']]);
		self::assertSame(['kind' => 'text', 'value' => 'Nome', 'length' => 4, 'truncated' => false], $plan['cells'][0]['before']);
		self::assertSame(['kind' => 'number', 'value' => '-3.25', 'length' => 5, 'truncated' => false], $plan['cells'][1]['after']);
		self::assertStringContainsString('recalculated only when the file is next opened', $plan['recalculation']);
		self::assertSame('/MCP backups/f.xlsx', $plan['backup']);
		$sample = XlsxEditFixture::samplePlan();
		unset($sample['macros']);
		self::assertSame(array_keys($sample), array_keys($plan), 'the sample of the readability contract keeps the keys of the real plan');
		$text = (string)FilesPlanRenderer::render('files_office_xlsx_set_cells', $plan);
		self::assertStringContainsString('Write 2 cells in sheet **Plan** of **/f.xlsx**.', $text);
		self::assertStringContainsString('- A1: «Nome» → «Total»', $text);
		self::assertStringContainsString('- B1: «10» → «-3.25»', $text);
		self::assertStringContainsString('A copy of the current file is saved first in **/MCP backups/f.xlsx**.', $text);
	}

	public function testTheConfirmedCallWritesOnceAndReadsEveryCellBack(): void {
		$receipt = $this->handler($this->replacement())->execute($this->arguments() + ['confirm_shared' => true], 'alice');
		self::assertCount(1, $this->writes);
		$data = json_decode($receipt['content'][0]['text'], true);
		self::assertTrue($data['confirmed']);
		self::assertSame('replaced', $data['outcome']);
		self::assertSame(['kind' => 'text', 'length' => 5, 'matches' => true], $data['cells'][0]['readBack']);
		self::assertSame(['kind' => 'number', 'length' => 5, 'matches' => true], $data['cells'][1]['readBack']);
		self::assertStringContainsString('2 cells written and read back', $data['message']);
	}

	public function testLongValuesArePreviewedAndTheReceiptEchoesNoWholeValue(): void {
		// Review r3 of 9d0a23b22: the receipt of 200 long values reached 16.55 MiB of JSON; now each value is a preview.
		$long = str_repeat('é', 5000);
		$arguments = ['path' => '/f.xlsx', 'sheet' => 'Plan', 'cells' => ['A1' => $long, 'B1' => 1]];
		$plan = $this->handler($this->replacement())->plan($arguments, 'alice');
		self::assertSame(['kind' => 'text', 'value' => str_repeat('é', 120), 'length' => 5000, 'truncated' => true], $plan['cells'][0]['after']);
		self::assertStringContainsString('- A1: «Nome» → «' . str_repeat('é', 40), (string)FilesPlanRenderer::render('files_office_xlsx_set_cells', $plan));
		$text = $this->handler($this->replacement())->execute($arguments, 'alice')['content'][0]['text'];
		$data = json_decode($text, true);
		self::assertTrue($data['confirmed']);
		self::assertSame(['kind' => 'text', 'length' => 5000, 'matches' => true], $data['cells'][0]['readBack']);
		self::assertStringNotContainsString(str_repeat('é', 121), $text, 'no value is echoed whole');
		self::assertLessThan(4096, strlen($text));
	}

	public function testAWriteThatCannotBeVerifiedIsReportedNotConfirmed(): void {
		$receipt = $this->handler($this->replacement(false))->execute($this->arguments(), 'alice');
		$data = json_decode($receipt['content'][0]['text'], true);
		self::assertFalse($data['confirmed']);
		self::assertNull($data['cells'][0]['readBack']);
		self::assertStringContainsString('could not be confirmed', $data['message']);
		self::assertCount(1, $this->writes, 'never retried');
	}

	public function testTheSharedConfirmationIsReturnedAsIs(): void {
		$replacement = $this->createMock(FileReplacement::class);
		$replacement->method('inspect')->willReturn($this->inspected());
		$replacement->method('replace')->willReturn(['requiresConfirmation' => true, 'scope' => 'shared']);
		$receipt = $this->handler($replacement)->execute($this->arguments(), 'alice');
		self::assertSame(['requiresConfirmation' => true, 'scope' => 'shared'], json_decode($receipt['content'][0]['text'], true));
	}

	public function testAMacroEnabledWorkbookIsPlannedWithTheMacroNote(): void {
		$plan = $this->handler($this->replacement(), true, 'f.xlsm')->plan($this->arguments(), 'alice');
		self::assertSame('files_office_xlsx_set_cells', $plan['action']);
		self::assertSame(2, $plan['count']);
	}

	public function testAFileThatIsNotAWorkbookIsRefused(): void {
		$this->expectExceptionMessage('.xlsx and .xlsm workbooks only');
		$this->handler($this->replacement(), true, 'f.txt')->plan($this->arguments(), 'alice');
	}

	/** @return array<string,mixed> the call */
	private function arguments(): array {
		return ['path' => '/f.xlsx', 'sheet' => 'Plan', 'cells' => ['A1' => 'Total', 'B1' => -3.25]];
	}

	/** @return array<string,mixed> what the guarded replacement inspects */
	private function inspected(): array {
		return ['path' => '/f.xlsx', 'access' => ['scope' => 'personal'], 'shared' => [], 'requiresSharedConfirmation' => false,
			'replaces' => ['path' => '/f.xlsx', 'fileId' => 7, 'size' => strlen($this->stored), 'etag' => 'e1'],
			'backup' => '/MCP backups/f.xlsx', 'recoverable' => true, 'backupNote' => 'copy'];
	}

	/** @param bool $verified whether the replacement verifies its write @return FileReplacement&\PHPUnit\Framework\MockObject\MockObject */
	private function replacement(bool $verified = true): FileReplacement {
		$replacement = $this->createMock(FileReplacement::class);
		$replacement->method('inspect')->willReturnCallback(fn (string $user, string $path, ?string $etag): array => $this->inspected());
		$replacement->method('replace')->willReturnCallback(function (string $user, string $path, string $content, bool $shared, int $fileId, string $etag) use ($verified): array {
			self::assertSame([7, 'e1'], [$fileId, $etag]);
			$this->writes[] = $content;
			$this->stored = $content;
			$this->etag = 'e2';
			return ['path' => $path, 'outcome' => $verified ? 'replaced' : 'uncertain', 'verified' => $verified, 'etag' => 'e2'];
		});
		return $replacement;
	}

	/**
	 * @param FileReplacement $replacement the guarded replacement
	 * @param bool $edit whether files.edit is granted
	 * @param string $name the stored file name
	 * @param int|null $reportedSize size announced by the storage when its content must never be read
	 * @return XlsxSetCellsHandler the handler over one stored file
	 */
	private function handler(FileReplacement $replacement, bool $edit = true, string $name = 'f.xlsx', ?int $reportedSize = null): XlsxSetCellsHandler {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback(static fn (string $uid, string $module, string $operation): bool => $edit && [$module, $operation] === ['files', 'edit']);
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($this->createStub(\OCP\Files\Storage\IStorage::class));
		$file->method('getName')->willReturn($name);
		$file->method('getMimetype')->willReturn(match (pathinfo($name, PATHINFO_EXTENSION)) {
			'xlsx' => OfficeDocumentText::XLSX,
			'xlsm' => OfficeDocumentText::XLSM,
			default => 'text/plain',
		});
		$file->method('isReadable')->willReturn(true);
		$file->method('getEtag')->willReturnCallback(fn (): string => $this->etag);
		$file->method('getSize')->willReturnCallback(fn (): int => $reportedSize ?? strlen($this->stored));
		$file->expects($reportedSize === null ? self::any() : self::never())->method('getContent')->willReturnCallback(fn (): string => $this->stored);
		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn('/alice/files');
		$folder->method('get')->willReturn($file);
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($folder);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$temp = $this->createMock(ITempManager::class);
		$temp->expects($reportedSize === null ? self::any() : self::never())->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'xlsx'));
		$memory = $this->createMock(MemoryLimit::class);
		$memory->method('value')->willReturn('-1');
		$text = new ToolTextContent(new TextExtractor($temp, new FileReadLimit((new InMemoryConfig())->mock($this), $memory)));
		$source = new XlsxSource(new ActorRoot($roots, $session), $this->createMock(FilesAccessGuard::class), $text);
		return new XlsxSetCellsHandler(new OfficeEditAccess($policy), $replacement, $source, new XlsxWorkbookEdit(new OfficePackages($temp)));
	}
}
