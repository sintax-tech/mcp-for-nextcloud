<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\XlsxText;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx\XlsxEditFixture;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * Effect contract of files_office_xlsx_set_cells (OF-2): the plan with each cell before and after, strict confirmation,
 * the original copy then one write through the files_replace safeguards, the grant revoked, the guest and the hidden
 * file, frozen through the endpoint over a fake tree. Workbooks are shown by their text, read with the OF-0 reader.
 */
final class FilesOfficeXlsxEffectsContractTest extends TestCase {
	use OfficeZipTimezone;

	/** The workbook alice edits, as she sees it. */
	private const PATH = '/Planilhas/orcamento.xlsx';
	/** Its absolute path in the fake tree. */
	private const NODE = '/alice/files/Planilhas/orcamento.xlsx';

	private FakeTree $tree;
	private EffectsGate $gate;
	private FilesFlowWiring $wiring;

	/** @return void builds the tree with one workbook and the endpoint serving the Files module with backup copies on */
	protected function setUp(): void {
		$this->tree = new FakeTree($this);
		$sheet = XlsxEditFixture::sheet('<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" s="2"><v>10</v></c></row>');
		$this->tree->addFile(self::NODE, XlsxEditFixture::xlsx(['Plan' => $sheet], ['Total']), OfficeDocumentText::XLSX);
		$this->gate = new EffectsGate($this);
		$this->wiring = new FilesFlowWiring($this, $this->gate, $this->tree);
		$this->gate->data()->app['mcp']['backup_settings'] = json_encode(['version' => 1, 'folder' => 'MCP backups',
			'reserved' => ['MCP backups'], 'copies' => true]);
		$this->gate->serve(fn (): array => [$this->wiring->module()]);
	}

	/** @return void the whole critical flow, with files.office_edit as the tool grant and files.edit held throughout */
	public function testCellsAreWrittenOnceAfterTheOriginalCopy(): void {
		$flow = (new CriticalFlow('office-xlsx-set-cells', 'files_office_xlsx_set_cells', 'files', 'office_edit',
			fn (): array => ['path' => self::PATH, 'sheet' => 'Plan', 'cells' => ['B1' => $this->next(), 'C2' => 'novo'],
				'etag' => $this->tree->nodes[self::NODE]['etag']],
			fn (): array => $this->state()))
			->withoutPlanChanged('files_office_xlsx_set_cells carries no plan_state: the plan is bound to the ETag the caller '
				. 'sends, and a workbook changed after the plan is refused as a conflict, never answered with a new plan');
		$file = $this->tree->nodes[self::NODE]['id'];
		$flow->hiding(function () use ($file): void {
			$this->wiring->hidden = [$file];
		}, function (): void {
			$this->wiring->hidden = [];
		});
		(new FlowRunner($this, $this->gate, 'files'))->run($flow);
		$this->assertStringContainsString("Total\t", $this->text($this->tree->nodes[self::NODE]['content']));
	}

	/** @return void without files.edit the tool is listed (files.office_edit) but refuses before any copy or write */
	public function testWithoutFilesEditNothingIsCopiedOrWritten(): void {
		$this->gate->grant('files', 'edit', false);
		$response = $this->gate->call('files_office_xlsx_set_cells', ['path' => self::PATH, 'sheet' => 'Plan', 'cells' => ['B1' => 1], 'confirm' => true]);
		$this->assertTrue($response['body']->result->isError ?? false);
		$this->assertStringContainsString('files.edit', json_encode($response['body']));
		$this->assertSame([], $this->tree->ops);
	}

	/** @return void a workbook shared with alice needs confirm_shared: without it nothing is copied or written */
	public function testASharedWorkbookNeedsConfirmShared(): void {
		$shared = '/alice/files/Recebidos/vendas.xlsx';
		$this->tree->addFile($shared, $this->tree->nodes[self::NODE]['content'], OfficeDocumentText::XLSX, ['scope' => 'shared']);
		$call = ['path' => '/Recebidos/vendas.xlsx', 'sheet' => 'Plan', 'cells' => ['B1' => 99], 'confirm' => true];
		$asked = $this->gate->call('files_office_xlsx_set_cells', $call);
		$this->assertTrue($asked['body']->result->structuredContent->requiresConfirmation ?? json_decode($asked['body']->result->content[0]->text)->requiresConfirmation ?? false,
			'the shared workbook asks for confirm_shared: ' . json_encode($asked['body']));
		$this->assertSame([], $this->tree->ops, 'no copy and no write without confirm_shared');
		$written = $this->gate->call('files_office_xlsx_set_cells', $call + ['confirm_shared' => true]);
		$this->assertTrue(json_decode($written['body']->result->content[0]->text)->confirmed ?? false, json_encode($written['body']));
		$this->assertContains('write ' . $shared, $this->tree->ops);
	}

	/** @return int a value different from the one stored in B1, so every confirmation is a real change */
	private function next(): int {
		return 11 + count($this->tree->ops);
	}

	/** @return array<string,mixed> every node, a workbook by its text, and the operations so far */
	private function state(): array {
		$nodes = [];
		foreach ($this->tree->nodes as $path => $node) {
			$nodes[$path] = $node['type'] === 'dir' ? 'dir #' . $node['id'] : '#' . $node['id'] . ' ' . $this->text($node['content']);
		}
		ksort($nodes);
		return ['nodes' => $nodes, 'ops' => $this->tree->ops];
	}

	/** @param string $content file bytes @return string a workbook as files_read shows it, other content as is */
	private function text(string $content): string {
		if (!str_starts_with($content, 'PK')) {
			return $content;
		}
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'xlsx'));
		$package = (new OfficePackages($temp))->open($content);
		try {
			return XlsxText::extract($package)['text'];
		} finally {
			$package->close();
		}
	}
}
