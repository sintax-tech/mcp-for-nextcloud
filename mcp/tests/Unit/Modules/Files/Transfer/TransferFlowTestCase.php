<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Editing\PlannedReplacement;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Transfer\{FileReceiver, ReceivedContentPlan};
use OCA\Mcp\Modules\Files\Writing\PlannedOriginal;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;
use OCA\Mcp\Tests\Unit\Modules\Files\Importing\AttachmentFlowTestCase;
use OCP\Files\IMimeTypeDetector;

/** Shared wiring of the base64 tools over the real protected creation and replacement of Files. */
abstract class TransferFlowTestCase extends AttachmentFlowTestCase {
	protected FileReceiver $receiver;
	protected ReceivedContentPlan $content;
	protected InlineTransferLimit $limit;

	/** Builds the receiver, the content description and the limit. */
	protected function setUp(): void {
		parent::setUp();
		$types = $this->createMock(IMimeTypeDetector::class);
		$types->method('detectString')->willReturn('application/pdf');
		$config = $this->config->mock($this);
		$this->receiver = new FileReceiver($this->destination, new PlannedReplacement($this->replacement, $this->roots, $this->visibility,
			new FileReadLimit($config), new PlannedOriginal(new PlanState($config))));
		$this->content = new ReceivedContentPlan($types);
		$this->limit = new InlineTransferLimit($this->config->mock($this));
	}

	/**
	 * @param string|null $message the expected refusal, null for any
	 * @param callable $call the call that must refuse
	 * @return void the refusal never contains the content
	 */
	protected function assertRefused(?string $message, callable $call): void {
		try {
			$call();
		} catch (ToolFailure $e) {
			if ($message !== null) {
				self::assertSame($message, $e->getMessage());
			}
			self::assertStringNotContainsString(base64_encode(self::BYTES), $e->getMessage());
			return;
		}
		self::fail('The call succeeded');
	}

	/**
	 * @param mixed $value a plan or its text
	 * @return void neither the encoded nor the decoded content appears in it
	 */
	protected function assertNoContent(mixed $value): void {
		$text = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString(base64_encode(self::BYTES), $text);
		self::assertStringNotContainsString('%PDF', $text);
	}
}
