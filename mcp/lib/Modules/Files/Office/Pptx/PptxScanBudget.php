<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;

/** Charges all XML preflighted for one edit search, before allowing matching or DOM parsing. */
final class PptxScanBudget {
	/** @var array<string,int> verified uncompressed ZIP member sizes */
	private array $partSizes;
	private int $bytesLeft = PptxEditLimits::MAX_SCAN_BYTES;
	private int $costLeft = PptxEditLimits::MAX_SCAN_COST;

	/**
	 * @param OfficePackage $package open presentation
	 * @param bool $filtered whether one slide was already selected
	 */
	public function __construct(
		private readonly OfficePackage $package,
		private readonly bool $filtered,
	) {
		$this->partSizes = array_column($package->entries(), 'size', 'name');
	}

	/**
	 * @param string $part resolved ZIP member
	 * @param string|null $refusal contextual per-part refusal
	 * @param bool $isNotes whether excluding notes would skip this part
	 * @return string preflighted XML
	 * @throws ToolFailure if the per-part or total search budget is exceeded
	 */
	public function read(string $part, ?string $refusal = null, bool $isNotes = false): string {
		$size = $this->partSizes[$part];
		if ($size > PptxEditLimits::MAX_BYTES) {
			throw new ToolFailure($refusal ?? OfficePptxMessages::editTooLarge());
		}
		$this->bytesLeft -= $size;
		if ($this->bytesLeft < 0) {
			throw new ToolFailure(OfficePptxMessages::scanTotalTooLarge($this->filtered, $isNotes));
		}

		$xml = $this->package->part($part);
		try {
			$this->costLeft -= PptxEditLimits::check($xml, $refusal);
		} catch (OfficeRefusal $error) {
			if ($refusal !== null && $error->reason === OfficeRefusal::TOO_LARGE) {
				throw new ToolFailure($refusal);
			}
			throw $error;
		}
		if ($this->costLeft < 0) {
			throw new ToolFailure(OfficePptxMessages::scanTotalTooLarge($this->filtered, $isNotes));
		}
		return $xml;
	}
}
