<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Applications;

/** Effect-free proposals for application writes. */
final class ApplicationPreview {
	/** @param ApplicationPlan $plans Verified proposal builder. */
	public function __construct(private ApplicationPlan $plans) {}

	/** @param array $args Validated arguments. @param string $uid Caller. @param string $tool Writing tool. @return array Public confirmation plan. */
	public function preview(array $args, string $uid, string $tool): array {
		return $this->plans->prepare($args, $uid, $tool)['plan'];
	}
}
