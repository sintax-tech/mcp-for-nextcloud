<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\Files\Sharing\FakeShares;
use PHPUnit\Framework\TestCase;
/** Complete endpoint flow of the DOCX edit, including stale plans, hidden targets and strict confirmation. */
final class DocxEffectsContractTest extends TestCase {
	/** @return void */
	public function testDocxEditFlow(): void {
		$tree = new FakeTree($this);
		$path = '/alice/files/document.docx';
		$tree->addFile($path, OoxmlFixture::zip(OoxmlFixture::docxParts()), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
		$gate = new EffectsGate($this);
		$wiring = new FilesContractWiring($this, $gate, $tree, new FakeShares($this));
		$gate->serve(fn (): array => [$wiring->module()]);
		$flow = (new CriticalFlow('docx-replace', 'files_office_docx_replace', 'files', 'office_edit',
			['path' => '/document.docx', 'find' => 'Olá', 'replace' => 'Olá!'],
			fn (): array => array_map(static fn (array $n): array => ['id' => $n['id'], 'hash' => hash('sha256', (string)($n['content'] ?? ''))], $tree->nodes)))
			->changing(function () use ($tree, $path): void { $tree->nodes[$path]['etag'] = 'changed'; })
			->hiding(function () use ($wiring, $tree, $path): void { $wiring->hidden = [$tree->nodes[$path]['id']]; }, function () use ($wiring): void { $wiring->hidden = []; });
		(new FlowRunner($this, $gate, 'files'))->run($flow);
	}
}
