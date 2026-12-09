<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Mcp\Tools\ToolPresentation;

/**
 * Words of the review notice for default reads opened by native app activation.
 * @var array{id:string, items:list<array<string, mixed>>, total:int} $notice shared notice
 * @var \OCP\IL10N $l app translator
 * @return array{title:string,intro:string,lines:list<string>}
 */
$lines = [];
foreach ($notice['items'] as $item) {
	if (is_string($item['module'] ?? null) && is_string($item['uid'] ?? null) && is_string($item['name'] ?? null)) {
		$lines[] = $l->t('%1$s (%2$s) has read access to %3$s by default.', [$item['name'], $item['uid'], ToolPresentation::moduleTitle($item['module'])]);
	}
}
return [
	'title' => $l->t('Default read access identified'),
	'intro' => $l->t('The people listed below have read access through the default MCP policy. This notice covers apps that became available and apps checked for the first time.'),
	'lines' => $lines,
];
