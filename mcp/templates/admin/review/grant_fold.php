<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Mcp\Tools\ToolPresentation;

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
		'calendar.read.subscriptions' => $l->t('calendar.read now also includes subscribed calendars, read-only and treated as untrusted data.'),
		'calendar.create.series' => $l->t('calendar.create now also creates recurring series.'),
		'calendar.edit.series' => $l->t('calendar.edit now also changes whole recurring series and single occurrences, and splits a series together with calendar.create.'),
		'calendar.delete.occurrences' => $l->t('calendar.delete now also cancels single occurrences of a recurring series.'),
		default => $l->t('%1$s now also covers %2$s.', [$grant, $others]),
	};
	$covered = implode(', ', array_map(static fn (mixed $source): string => $item['module'] . '.' . (string)$source, is_array($item['covered'] ?? null) ? $item['covered'] : []));
	$line = match ([$scope, $item['change'] ?? null]) {
		['default', 'widened'] => $l->t('Default: %1$s', [$widened]),
		['group', 'widened'] => $l->t('Group “%1$s”: %2$s', [$subject, $widened]),
		['user', 'widened'] => $l->t('User “%1$s”: %2$s', [$subject, $widened]),
		['default', 'lost'] => match ([$grant, $item['missing']]) {
			['mail.read', ['messages']] => $l->t('Default: reading accounts, folders, and messages in %1$s now requires a grant, as reading messages did before the update.', [ToolPresentation::moduleTitle('mail')]),
			default => $l->t('Default: %1$s is no longer allowed by default, because %2$s was not.', [$grant, $others]),
		},
		['group', 'lost'] => $l->t('Group “%1$s”: %2$s is no longer granted, because the group did not grant %3$s.', [$subject, $grant, $others]),
		['user', 'lost'] => match (true) {
			$grant === 'calendar.read' && $item['missing'] === ['subscriptions']
				=> $l->t('User “%1$s”: calendar.read is no longer allowed because the user explicitly denied access to subscribed calendars. You can grant calendar.read again in the matrix.', [$subject]),
			in_array($grant, ['calendar.create', 'calendar.edit', 'calendar.delete'], true) && in_array('recurrence', $item['missing'], true)
				=> $l->t('User “%1$s”: %2$s is no longer allowed because the user explicitly denied recurring events. You can grant %2$s again in the matrix.', [$subject, $grant]),
			default => $l->t('User “%1$s”: %2$s is no longer allowed, because %3$s was not allowed.', [$subject, $grant, $others]),
		},
		['default', 'absorbed'] => $l->t('Default: what %1$s allowed now needs %2$s, which is not allowed by default.', [$covered, $grant]),
		['group', 'absorbed'] => $l->t('Group “%1$s”: what %2$s allowed now needs %3$s, which the group does not grant.', [$subject, $covered, $grant]),
		['user', 'absorbed'] => $l->t('User “%1$s”: what %2$s allowed now needs %3$s, which is not allowed.', [$subject, $covered, $grant]),
		['user', 'kept'] => $l->t('User “%1$s”: %2$s is now set individually, to keep exactly the access the user had.', [$subject, $grant]),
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
