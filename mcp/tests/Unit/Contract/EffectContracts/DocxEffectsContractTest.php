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
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\Files\Sharing\FakeShares;
use PHPUnit\Framework\TestCase;
/** Complete endpoint flow of the DOCX edit, including stale plans, hidden targets and strict confirmation. */
final class DocxEffectsContractTest extends TestCase {
	use OfficeZipTimezone;
	use ReadsWriteOutcome;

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

	/** @return void A stored file that is not the approved one is unverified, never a finished edit. */
	public function testAStoredFileThatIsNotTheApprovedOneIsUnverified(): void {
		$tree = new FakeTree($this);
		$path = '/alice/files/document.docx';
		$tree->addFile($path, OoxmlFixture::zip(OoxmlFixture::docxParts()), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
		$gate = new EffectsGate($this);
		$wiring = new FilesContractWiring($this, $gate, $tree, new FakeShares($this));
		$gate->serve(fn (): array => [$wiring->module()]);
		$args = ['path' => '/document.docx', 'find' => 'Olá', 'replace' => 'Olá!'];
		$plan = $gate->call('files_office_docx_replace', $args)['body']->result->structuredContent;
		$tree->afterWrite = static function (string $written) use ($tree, $path): void {
			if ($written === $path) {
				$tree->nodes[$path]['content'] = 'cut';
			}
		};
		$answer = self::incompleteAnswer(static fn (): array => json_decode((string)json_encode($gate->call('files_office_docx_replace',
			$args + ['confirm' => true, 'plan_state' => $plan->plan_state])['body']->result), true));
		self::assertFalse(json_decode($answer['content'][0]['text'], true)['docx_verified']);
	}

	/** @return void Either missing grant blocks preview and confirmation before any read, regardless of the path. */
	public function testBothGrantsAreRequiredBeforeReadingContent(): void {
		$tree = new FakeTree($this);
		$tree->addFile('/alice/files/document.docx', OoxmlFixture::zip(OoxmlFixture::docxParts()));
		$gate = new EffectsGate($this);
		$wiring = new FilesContractWiring($this, $gate, $tree, new FakeShares($this));
		$gate->serve(fn (): array => [$wiring->module()]);
		$tool = 'files_office_docx_replace';
		$args = ['find' => 'Olá', 'replace' => 'Hello'];
		$preview = $gate->call($tool, $args + ['path' => '/document.docx'])['body']->result;
		$confirmed = $args + ['confirm' => true, 'plan_state' => $preview->structuredContent->plan_state];
		$tree->contentReads = [];
		$tree->opened = [];
		$before = $tree->nodes;

		foreach ([[false, true], [true, false], [false, false]] as [$office, $edit]) {
			$gate->grant('files', 'office_edit', $office);
			$gate->grant('files', 'edit', $edit);
			foreach ([$args, $confirmed] as $request) {
				$existing = $gate->call($tool, $request + ['path' => '/document.docx'])['body'];
				$missing = $gate->call($tool, $request + ['path' => '/missing.docx'])['body'];
				self::assertTrue(isset($existing->error) || ($existing->result->isError ?? false));
				self::assertEquals($existing, $missing);
			}
		}
		self::assertSame([], $tree->contentReads);
		self::assertSame([], $tree->opened);
		self::assertSame($before, $tree->nodes);
	}

	/** @return void The endpoint refuses Strict without a plan and reports preserved macros in a DOCM plan. */
	public function testWordFormatPolicyBeforeConfirmation(): void {
		$tree = new FakeTree($this);
		$strict = OoxmlFixture::docxParts();
		$strict['word/document.xml'] = str_replace('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main', $strict['word/document.xml']);
		$docm = OoxmlFixture::docxParts(extra: ['word/vbaProject.bin' => 'opaque macro bytes']);
		$docm['[Content_Types].xml'] = OoxmlFixture::types(['word/document.xml' => 'application/vnd.ms-word.document.macroEnabled.main+xml']);
		$tree->addFile('/alice/files/strict.docx', OoxmlFixture::zip($strict));
		$tree->addFile('/alice/files/macros.docm', OoxmlFixture::zip($docm), 'application/vnd.ms-word.document.macroEnabled.12');
		$gate = new EffectsGate($this);
		$wiring = new FilesContractWiring($this, $gate, $tree, new FakeShares($this));
		$gate->serve(fn (): array => [$wiring->module()]);
		$before = $tree->nodes;
		$args = ['find' => 'Olá', 'replace' => 'Hello'];

		$refused = $gate->call('files_office_docx_replace', $args + ['path' => '/strict.docx'])['body']->result;
		self::assertTrue($refused->isError);
		self::assertStringContainsString('ISO Strict DOCX', $refused->content[0]->text);
		self::assertFalse(isset($refused->structuredContent->plan_state));
		$preview = $gate->call('files_office_docx_replace', $args + ['path' => '/macros.docm'])['body']->result;
		self::assertTrue($preview->structuredContent->macros_preserved);
		self::assertStringContainsString('Existing macros are preserved.', $preview->content[0]->text);
		self::assertSame($before, $tree->nodes);
	}
	/** @return void A shared file needs its separate confirmation before any backup, write or read-back receipt. */
	public function testSharedFileRequiresSharedConfirmation(): void {
		$tree = new FakeTree($this);
		$path = '/alice/files/shared.docx';
		$tree->addFile($path, OoxmlFixture::zip(OoxmlFixture::docxParts()), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['scope' => 'shared']);
		$gate = new EffectsGate($this);
		$wiring = new FilesContractWiring($this, $gate, $tree, new FakeShares($this));
		$gate->serve(fn (): array => [$wiring->module()]);
		$args = ['path' => '/shared.docx', 'find' => 'Olá', 'replace' => 'Hello'];
		$plan = $gate->call('files_office_docx_replace', $args)['body']->result->structuredContent;
		self::assertTrue($plan->requiresSharedConfirmation);
		$confirmed = $args + ['confirm' => true, 'plan_state' => $plan->plan_state];
		$before = $tree->nodes;
		foreach ([[], ['confirm_shared' => false]] as $extra) {
			$answer = $gate->call('files_office_docx_replace', $confirmed + $extra)['body']->result;
			self::assertFalse($answer->isError ?? false);
			$data = json_decode($answer->content[0]->text, true, 512, JSON_THROW_ON_ERROR);
			self::assertTrue($data['requiresConfirmation']);
			self::assertSame($before, $tree->nodes, 'No backup or write before shared confirmation');
			self::assertArrayNotHasKey('docx_verified', $data, 'A confirmation request is not a write receipt');
		}
		$answer = $gate->call('files_office_docx_replace', $confirmed + ['confirm_shared' => true])['body']->result;
		self::assertFalse($answer->isError ?? false);
		$data = json_decode($answer->content[0]->text, true, 512, JSON_THROW_ON_ERROR);
		self::assertTrue($data['docx_verified']);
		self::assertTrue($data['backupVerified']);
		self::assertNotSame($before, $tree->nodes);
	}

}
