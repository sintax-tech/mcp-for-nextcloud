<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Forms\Results;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Integration\{NativeResultsExport, ResultsSchema, SubmissionReads};
use OCA\Mcp\Modules\Forms\Presentation\ResultsMessages;
use OCA\Mcp\Modules\Forms\ResultFileAccess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

require_once __DIR__ . '/NativeResults.php';

/** Separately exercises the export admission ceilings and native attachment privacy. */
final class NativeResultsExportTest extends TestCase {
	/** @return void The 251st response blocks export without materializing its answers. */
	public function testSubmissionCeiling(): void {
		$reads = $this->createMock(SubmissionReads::class);
		$reads->expects(self::once())->method('allPage')->with(5, 251, 0)->willReturn($this->headers(251));
		$reads->expects(self::never())->method('answers');
		$this->expectExceptionMessage(ResultsMessages::exportBudget());
		$this->export($reads)->snapshot(5, 'alice');
	}

	/** @return void Exactly 16,000 estimated cells pass; one additional response refuses. */
	public function testCellCeiling(): void {
		$reads = $this->createMock(SubmissionReads::class);
		$reads->method('allPage')->willReturnOnConsecutiveCalls($this->headers(248), $this->headers(249));
		$reads->method('questions')->willReturn(array_map(
			static fn (int $id) => NativeResults::entity('Question', ['id' => $id, 'formId' => 5, 'order' => $id,
				'type' => 'short', 'name' => '', 'text' => 'Question ' . $id]),
			range(1, 60)));
		$export = $this->export($reads);
		self::assertSame(248, $export->snapshot(5, 'alice')['count']);
		$this->expectExceptionMessage(ResultsMessages::exportBudget());
		$export->snapshot(5, 'alice');
	}

	/** @return void Native answer bytes over the input budget refuse before export. */
	public function testByteCeiling(): void {
		$reads = $this->response(str_repeat('x', 2097153), null);
		$this->expectExceptionMessage(ResultsMessages::exportBudget());
		$this->export($reads)->snapshot(5, 'alice');
	}

	/** @return void An empty native result is never admitted as a generated file. */
	public function testEmptyGeneratedFileRefuses(): void {
		$this->expectExceptionMessage(ResultsMessages::exportEmpty());
		$this->render('');
	}

	/** @return void Two MiB of native bytes pass, while one extra byte is refused. */
	public function testGeneratedByteCeiling(): void {
		self::assertSame(2097152, strlen($this->render(str_repeat('x', 2097152))));
		$this->expectExceptionMessage(ResultsMessages::exportBudget());
		$this->render(str_repeat('x', 2097153));
	}

	/**
	 * @param string $bytes Native writer output.
	 * @return string Bytes admitted by the export boundary.
	 */
	private function render(string $bytes): string {
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturn(new class($bytes) {
			public function __construct(private string $bytes) {}
			public function getSubmissionsData(object $form, string $format): string {
				return $this->bytes;
			}
		});
		$reads = $this->createStub(SubmissionReads::class);
		$export = new NativeResultsExport($container, $reads, new ResultsSchema($reads), $this->createStub(ResultFileAccess::class));
		return $export->render(['form' => new \stdClass()], 'csv');
	}

	/** @return void The same refusal covers no Files grant, invisible and missing converted attachments. */
	public function testConvertedQuestionWithFileIdRequiresVisibleAttachment(): void {
		foreach ([false, true] as $granted) {
			$reads = $this->response('private attachment name', 88);
			$files = $this->createMock(ResultFileAccess::class);
			$files->method('begin')->willReturn($granted);
			$files->expects($granted ? self::once() : self::never())->method('resolve')->with('alice', 88)->willReturn(null);
			try {
				$this->export($reads, $files)->snapshot(5, 'alice');
				self::fail('The inaccessible attachment was admitted');
			} catch (ToolFailure $error) {
				self::assertSame(ResultsMessages::exportAttachmentUnavailable(), $error->getMessage());
				self::assertStringNotContainsString('private attachment name', $error->getMessage());
			}
		}
	}

	/**
	 * @param int $count Synthetic admitted header count.
	 * @return array Synthetic headers.
	 */
	private function headers(int $count): array {
		return array_map(static fn (int $id): array => ['id' => $id, 'formId' => 5, 'timestamp' => 1, 'userId' => 'alice'],
			range(1, $count));
	}

	/**
	 * @param string $text Native answer storage text.
	 * @param int|null $fileId Native attachment reference when present.
	 * @return SubmissionReads Native boundary double.
	 */
	private function response(string $text, ?int $fileId): SubmissionReads {
		$reads = $this->createStub(SubmissionReads::class);
		$reads->method('allPage')->willReturn($this->headers(1));
		$reads->method('questions')->willReturn([NativeResults::entity('Question', ['id' => 2, 'formId' => 5,
			'order' => 1, 'type' => 'short', 'name' => '', 'text' => 'Text'])]);
		$reads->method('answers')->willReturn([NativeResults::entity('Answer', ['id' => 3, 'submissionId' => 1,
			'questionId' => 2, 'fileId' => $fileId, 'text' => $text])]);
		return $reads;
	}

	/**
	 * @param SubmissionReads $reads Native read boundary.
	 * @param ResultFileAccess|null $files File privacy boundary.
	 * @return NativeResultsExport Export admission under test.
	 */
	private function export(SubmissionReads $reads, ?ResultFileAccess $files = null): NativeResultsExport {
		return new NativeResultsExport($this->createStub(ContainerInterface::class), $reads, new ResultsSchema($reads),
			$files ?? $this->createStub(ResultFileAccess::class));
	}
}
