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
use PHPUnit\Framework\TestCase;
/** Complete endpoint flow of the PPTX edit, including stale plans, hidden targets and strict confirmation. */
final class PptxEffectsContractTest extends TestCase {
	use OfficeZipTimezone;

	/** @return void */
	public function testPptxEditFlow(): void {
		$tree = new FakeTree($this);
		$path = '/alice/files/document.pptx';
		$tree->addFile($path, OoxmlFixture::pptx([[OoxmlFixture::shape('', 'Olá'), null]]), 'application/vnd.openxmlformats-officedocument.presentationml.presentation');
		$gate = new EffectsGate($this);
		$wiring = new FilesFlowWiring($this, $gate, $tree);
		$gate->serve(fn (): array => [$wiring->module()]);
		$flow = (new CriticalFlow('pptx-replace', 'files_office_pptx_replace', 'files', 'office_edit',
			['path' => '/document.pptx', 'find' => 'Olá', 'replace' => 'Olá!'],
			fn (): array => array_map(static fn (array $n): array => ['id' => $n['id'], 'hash' => hash('sha256', (string)($n['content'] ?? ''))], $tree->nodes)))
			->changing(function () use ($tree, $path): void { $tree->nodes[$path]['etag'] = 'changed'; })
			->hiding(function () use ($wiring, $tree, $path): void { $wiring->hidden = [$tree->nodes[$path]['id']]; }, function () use ($wiring): void { $wiring->hidden = []; });
		(new FlowRunner($this, $gate, 'files'))->run($flow);
	}
}
