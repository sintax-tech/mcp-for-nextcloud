<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tasks\Presentation;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
/** Human-readable before and after reminders, bounded and escaped. */
final class TaskAlarmPlan {
	/** @param array<string,mixed> $plan Task plan. @return string Extra reminder lines. */
	public static function text(array $plan): string {
		if (!isset($plan['alarmChange'])) { return ''; }
		return "\n" . Translator::t('- Task reminders (all existing alarms will be replaced): %s → %s', [self::listing($plan['alarmChange']['before']),self::listing($plan['alarmChange']['after'])])
			. "\n" . Translator::t('Reminders are stored on the task; notification delivery is not verified.');
	}
	/** @param list<array<string,mixed>> $rows Safe alarm summaries. @return string Escaped reminder descriptions. */
	private static function listing(array $rows): string {
		if ($rows === []) { return Translator::t('(none)'); }
		$out=[];
		foreach (array_slice($rows,0,5) as $row) {
			$anchor = match (true) {
				($row['triggerType'] ?? '') === 'DATE-TIME' => Translator::t('Absolute reminder'),
				($row['triggerType'] ?? '') === 'DURATION' && $row['offsetSeconds'] !== null && $row['related'] === 'END' => Translator::t('Due date'),
				($row['triggerType'] ?? '') === 'DURATION' && $row['offsetSeconds'] !== null && $row['related'] === 'START' => Translator::t('Start date'),
				default => Translator::t('Unrecognized reminder'),
			};
			$out[]=PlanText::inline($row['action'].' '.$anchor.' '.$row['trigger'].' — '.$row['description'],300);
		}
		if (count($rows)>5) { $out[]=Translator::t('+%s more reminders',[count($rows)-5]); }
		return implode('; ',$out);
	}
}
