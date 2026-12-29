<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

/** Shows the page and every file of the list before the actor confirms the copies. */
final class AttachFilesPreview {
	/** @param AttachFilesPlan $plans read-only plans of a list of attachments */
	public function __construct(private AttachFilesPlan $plans) {
	}

	/** @param string $uid authenticated actor @param array<string,mixed> $arguments validated arguments @return array<string,mixed> signed plan */
	public function plan(string $uid, array $arguments): array {
		return $this->plans->build($uid, $arguments)['plan'];
	}
}
