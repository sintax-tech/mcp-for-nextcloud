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
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCP\Files\IMimeTypeDetector;
use PHPUnit\Framework\TestCase;

/** Effect contract of the two writes that carry the file inside the call: a new file, and a replacement after its copy. */
final class FilesBase64EffectsContractTest extends TestCase {
	/** The file alice replaces, as she sees it. */
	private const PATH = '/Docs/report.pdf';
	/** Its absolute path in the fake tree. */
	private const NODE = '/alice/files/Docs/report.pdf';
	/** Its content before any call. */
	private const ORIGINAL = '%PDF-1.4 original';
	/** The two contents the replacement alternates between, so every confirmation is a real change. */
	private const VERSIONS = ['%PDF-1.4 version 1', '%PDF-1.4 version 2'];

	private FakeTree $tree;
	private EffectsGate $gate;
	private FilesFlowWiring $wiring;

	/** @return void the endpoint serving Files with the original copies on and a fixed content type */
	protected function setUp(): void {
		$this->tree = new FakeTree($this);
		$this->tree->addFile(self::NODE, self::ORIGINAL, 'application/pdf');
		$this->gate = new EffectsGate($this);
		$this->wiring = new FilesFlowWiring($this, $this->gate, $this->tree);
		$types = $this->createMock(IMimeTypeDetector::class);
		$types->method('detectString')->willReturn('application/pdf');
		$this->wiring->services[IMimeTypeDetector::class] = $types;
		$this->gate->data()->app['mcp']['backup_settings'] = json_encode(['version' => 1, 'folder' => 'MCP backups',
			'reserved' => ['MCP backups'], 'copies' => true]);
		$this->gate->serve(fn (): array => [$this->wiring->module()]);
	}

	/** @return void files_upload_base64 writes the decoded bytes to a free name only after the confirmation */
	public function testUploadWritesTheDecodedBytes(): void {
		$folder = $this->tree->nodes['/alice/files/Docs']['id'];
		$flow = (new CriticalFlow('upload-base64', 'files_upload_base64', 'files', 'create',
			fn (): array => ['path' => $this->freeName(), 'content_base64' => base64_encode(self::VERSIONS[0])],
			fn (): array => FilesEffectState::tree($this->tree)))
			->withoutPlanChanged('files_upload_base64 carries no plan_state: a file that takes the name between plan and '
				. 'confirmation is refused, never overwritten');
		$this->hiding($flow, $folder);
		(new FlowRunner($this, $this->gate, 'files'))->run($flow);
		$this->assertSame(self::VERSIONS[0], $this->tree->nodes['/alice/files/Docs/new-1.pdf']['content']);
		$this->assertSame(self::ORIGINAL, $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void files_replace_base64 copies the original before it writes the decoded bytes */
	public function testReplacementTakesTheOriginalCopyBeforeTheWrite(): void {
		$flow = (new CriticalFlow('replace-base64', 'files_replace_base64', 'files', 'edit',
			fn (): array => ['path' => self::PATH, 'etag' => $this->tree->nodes[self::NODE]['etag'], 'content_base64' => base64_encode(
				$this->tree->nodes[self::NODE]['content'] === self::VERSIONS[0] ? self::VERSIONS[1] : self::VERSIONS[0])],
			fn (): array => FilesEffectState::tree($this->tree)))
			->withoutPlanChanged('files_replace_base64 is bound to the ETag and the bytes of its plan: a file changed after it is refused '
				. 'as a conflict, never answered with a new plan');
		$this->hiding($flow, $this->tree->nodes[self::NODE]['id']);
		(new FlowRunner($this, $this->gate, 'files'))->run($flow);
		$copy = '/alice/files/MCP backups/Docs/report.pdf.20260921-141320.bak';
		$this->assertSame(self::ORIGINAL, $this->tree->nodes[$copy]['content'] ?? null, 'the copy holds the original bytes');
		$this->assertLessThan(array_search('write ' . self::NODE, $this->tree->ops, true),
			array_search('write ' . $copy, $this->tree->ops, true), 'the copy is written before the file');
	}

	/**
	 * @param CriticalFlow $flow the flow
	 * @param int $id the node its hidden step hides
	 * @return void
	 */
	private function hiding(CriticalFlow $flow, int $id): void {
		$flow->hiding(function () use ($id): void {
			$this->wiring->hidden = [$id];
		}, function (): void {
			$this->wiring->hidden = [];
		});
	}

	/** @return string the next free path, so each step still plans a new file */
	private function freeName(): string {
		for ($i = 1; isset($this->tree->nodes['/alice/files/Docs/new-' . $i . '.pdf']); $i++);
		return '/Docs/new-' . $i . '.pdf';
	}
}
