<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

/** Shows the source, page and attachment name before the actor confirms a copy. */
final class AttachFilePreview {
	/** @param AttachFilePlan $plans read-only attachment plans */
	public function __construct(private AttachFilePlan $plans) {
	}

	/** @param string $uid authenticated actor @param array<string,mixed> $arguments validated arguments @return array<string,mixed> signed plan */
	public function plan(string $uid, array $arguments): array {
		return $this->plans->build($uid, $arguments)['plan'];
	}
}
