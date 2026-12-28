<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Child process of XlsxCallMemoryTest: one whole call of files_office_xlsx_set_cells over the workbook stored in the
// file argv[1], from the handler to the JSON the controller sends. argv[2] is "plan" or "execute", argv[3] the cells
// (JSON, or @ and the file that holds it). The workbook is read from its file as Files reads it, the written bytes go to a file as Files stores them,
// and the result is wrapped and encoded as ToolRegistry and McpController do. Prints the peak resident set size of the
// whole process in bytes, the size of the JSON sent, then "ok" or the refusal.
require __DIR__ . '/../../../../../bootstrap.php';

use OCA\Mcp\Tests\Unit\Modules\Files\Office\ProcessMemory;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSetCellsHandler;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxSource;
use OCA\Mcp\Modules\Files\Office\Xlsx\XlsxWorkbookEdit;
use OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\FileReplacement;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserSession;

$stored = $argv[1];
$doubles = new class('doubles') extends \PHPUnit\Framework\TestCase {
	/** @template T of object @param class-string<T> $type @return T&\PHPUnit\Framework\MockObject\Stub */
	public function stub(string $type): object {
		return $this->createStub($type);
	}
};
$etag = 'e1';
$file = $doubles->stub(File::class);
$file->method('getStorage')->willReturn($doubles->stub(\OCP\Files\Storage\IStorage::class));
$file->method('getName')->willReturn('f.xlsx');
$file->method('getMimetype')->willReturn(OfficeDocumentText::XLSX);
$file->method('isReadable')->willReturn(true);
$file->method('getEtag')->willReturnCallback(static function () use (&$etag): string {
	return $etag;
});
$file->method('getSize')->willReturnCallback(static fn (): int => (int)filesize($stored));
$file->method('getContent')->willReturnCallback(static fn (): string => (string)file_get_contents($stored));
$folder = $doubles->stub(Folder::class);
$folder->method('getPath')->willReturn('/alice/files');
$folder->method('get')->willReturn($file);
$roots = $doubles->stub(IRootFolder::class);
$roots->method('getUserFolder')->willReturn($folder);
$user = $doubles->stub(IUser::class);
$user->method('getUID')->willReturn('alice');
$session = $doubles->stub(IUserSession::class);
$session->method('getUser')->willReturn($user);
$temp = $doubles->stub(ITempManager::class);
$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'xlsxcall'));
$memory = $doubles->stub(MemoryLimit::class);
$memory->method('value')->willReturn('128M');
$config = $doubles->stub(IConfig::class);
$config->method('getAppValue')->willReturnArgument(2);
$policy = $doubles->stub(GrantPolicy::class);
$policy->method('granted')->willReturn(true);
$inspected = ['path' => '/f.xlsx', 'access' => ['scope' => 'personal'], 'shared' => [], 'requiresSharedConfirmation' => false,
	'replaces' => ['path' => '/f.xlsx', 'fileId' => 7, 'size' => (int)filesize($stored), 'etag' => 'e1'],
	'backup' => '/MCP backups/f.xlsx', 'recoverable' => true, 'backupNote' => 'A copy of the current file is saved first.'];
$replacement = $doubles->stub(FileReplacement::class);
$replacement->method('inspect')->willReturn($inspected);
$replacement->method('replace')->willReturnCallback(static function (string $uid, string $path, string $content) use ($stored, &$etag): array {
	// Stored as Files stores it: the new bytes go to the file, and the next read reads them from there.
	file_put_contents($stored, $content);
	$etag = 'e2';
	return ['path' => $path, 'outcome' => 'replaced', 'verified' => true, 'etag' => 'e2', 'backup' => '/MCP backups/f.xlsx'];
});
$text = new ToolTextContent(new TextExtractor($temp, new FileReadLimit($config, $memory)));
$handler = new XlsxSetCellsHandler(new OfficeEditAccess($policy), $replacement,
	new XlsxSource(new ActorRoot($roots, $session), $doubles->stub(FilesAccessGuard::class), $text), new XlsxWorkbookEdit(new OfficePackages($temp)));
$arguments = ['path' => '/f.xlsx', 'sheet' => 'Plan', 'cells' => json_decode(str_starts_with($argv[3], '@') ? (string)file_get_contents(substr($argv[3], 1)) : $argv[3], true)];
unset($argv);
try {
	if ($_SERVER['argv'][2] === 'plan') {
		$plan = WriteGate::envelope(['name' => 'files_office_xlsx_set_cells'], $handler->plan($arguments, 'alice'));
		$result = ToolResult::structured((string)FilesPlanRenderer::render('files_office_xlsx_set_cells', $plan), $plan);
	} else {
		$result = $handler->execute($arguments, 'alice');
	}
	unset($plan, $arguments);
	$answer = 'ok';
} catch (\Throwable $error) {
	$result = ToolResult::error($error->getMessage());
	$answer = $error->getMessage();
}
// As McpController encodes the JSON-RPC answer.
$body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
unset($result);
$peak = ProcessMemory::peak();
echo $peak, ' ', strlen($body), ' ', $answer, "\n";
