<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Presents Forms Full policies whose new deletion permission stayed off on upgrade.
 * @var array{id:string, items:list<array<string,mixed>>, total:int} $notice Stored notice
 * @var \OCP\IL10N $l App translator
 * @return array{title:string,intro:string,lines:list<string>}
 */
$labels = [
	'delete' => $l->t('permanently delete empty forms'),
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
	'title' => $l->t('Review Full access in Forms'),
	'intro' => $l->t('Full access in Forms now includes permanently deleting empty forms. The upgrade kept this permission off in the policies listed below. You can grant it in the permission settings.'),
	'lines' => $lines,
];
