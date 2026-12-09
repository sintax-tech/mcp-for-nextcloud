<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Presents the policies that kept one or both new Files Full operations off in the upgrade.
 * @var array{id:string, items:list<array<string, mixed>>, total:int} $notice Stored notice
 * @var \OCP\IL10N $l App translator
 * @return array{title:string, intro:string, lines:list<string>}
 */
$labels = [
	'move_across' => $l->t('move across storages'),
	'import_url' => $l->t('Chat attachments'),
];
$lines = [];
foreach ($notice['items'] as $item) {
	if (!is_string($item['subject'] ?? null) || !is_array($item['operations'] ?? null)) {
		continue;
	}
	$operations = array_intersect_key($labels, array_fill_keys(array_filter($item['operations'], 'is_string'), true));
	if ($operations === []) {
		continue;
	}
	$args = [$item['subject'], implode(', ', $operations)];
	$line = match ($item['scope'] ?? null) {
		'group' => $l->t('Group “%1$s” still leaves %2$s off.', $args),
		'user' => $l->t('The upgrade kept %2$s denied for user “%1$s”.', $args),
		default => null,
	};
	if ($line !== null) {
		$lines[] = $line;
	}
}
return [
	'title' => $l->t('Review Full access in Files'),
	'intro' => $l->t('Full access in Files now includes chat attachments and moves across storages. The upgrade kept them off in the policies listed below. You can grant them in the permission settings.'),
	'lines' => $lines,
];
