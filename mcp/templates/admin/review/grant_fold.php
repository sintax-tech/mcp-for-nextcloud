<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
/**
 * Words of the grant fold notice (Access\Grants\Migration\GrantFold): for each policy (default, group, user) that an
 * update widened or narrowed, what it allows now and why. Operations are named as the matrix stores them
 * (module.operation), so the administrator can find the policy. Returned to templates/admin/review-notices.php.
 * @var array{id:string, items:list<array<string, mixed>>, total:int} $notice the stored notice
 * @var \OCP\IL10N $l app translator
 * @return array{title:string, intro:string, lines:list<string>}
 */
$lines = [];
foreach ($notice['items'] as $item) {
	$scope = is_array($item) ? ($item['scope'] ?? null) : null;
	$subject = $item['subject'] ?? null;
	$grant = is_string($item['module'] ?? null) && is_string($item['operation'] ?? null) ? $item['module'] . '.' . $item['operation'] : null;
	if ($grant === null || !is_array($item['missing'] ?? null) || ($scope !== 'default' && !is_string($subject))) {
		continue;
	}
	$others = implode(', ', array_map(static fn (mixed $source): string => $item['module'] . '.' . (string)$source, $item['missing']));
	$widened = match ($item['note'] ?? null) {
		default => $l->t('%1$s now also covers %2$s.', [$grant, $others]),
	};
	$line = match ([$scope, $item['change'] ?? null]) {
		['default', 'widened'] => $l->t('Default: %1$s', [$widened]),
		['group', 'widened'] => $l->t('Group “%1$s”: %2$s', [$subject, $widened]),
		['user', 'widened'] => $l->t('User “%1$s”: %2$s', [$subject, $widened]),
		['default', 'lost'] => $l->t('Default: %1$s is no longer allowed by default, because %2$s was not.', [$grant, $others]),
		['group', 'lost'] => $l->t('Group “%1$s”: %2$s is no longer granted, because the group did not grant %3$s.', [$subject, $grant, $others]),
		['user', 'lost'] => $l->t('User “%1$s”: the individual Allow of %2$s was removed, because %3$s was not allowed individually. The user now inherits it.', [$subject, $grant, $others]),
		['user', 'denied'] => $l->t('User “%1$s”: %2$s is now denied individually, because %3$s was denied.', [$subject, $grant, $others]),
		default => null,
	};
	if ($line !== null) {
		$lines[] = $line;
	}
}
return [
	'title' => $l->t('Review permissions changed by the update'),
	'intro' => $l->t('This update merged permissions into fewer operations. The policies below now allow more, or keep less, than before. Every write still asks for a confirmed plan.'),
	'lines' => $lines,
];
