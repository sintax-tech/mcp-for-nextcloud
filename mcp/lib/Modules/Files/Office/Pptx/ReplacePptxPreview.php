<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

/** Plans a PPTX text replacement without modifying any file or creating any backup. */
final class ReplacePptxPreview {
	/** @param PptxReplacePlan $plans read-only plan builder */
	public function __construct(private PptxReplacePlan $plans) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $uid authenticated actor
	 * @return array<string, mixed> signed plan or occurrence disambiguation plan
	 */
	public function plan(array $arguments, string $uid): array {
		return $this->plans->build($uid, $arguments)['plan'];
	}
}
