<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tasks\Composing;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Modules\Tasks\Presentation\TaskAlarmSchema;
use OCA\Mcp\Platform\Dav\AlarmTrigger;
use Sabre\VObject\Component\VTodo;
/** Explicit replacement of task reminders with validated DISPLAY alarms. */
final class TaskAlarms {
	/** @param VTodo $task Final dated task. @param array<string,mixed> $arguments Patch. @return void */
	public static function apply(VTodo $task, array $arguments): void {
		if (!array_key_exists('alarms', $arguments)) { return; }
		$items = ArgumentValidator::validate(['type'=>'object','properties'=>['alarms'=>TaskAlarmSchema::property()]], ['alarms'=>$arguments['alarms']])['alarms'];
		unset($task->VALARM);
		foreach ($items as $item) {
			$absolute = array_key_exists('at', $item);
			if (($absolute && (array_key_exists('minutesBefore',$item) || array_key_exists('related',$item))) || (!$absolute && !array_key_exists('minutesBefore',$item))) {
				throw new InvalidArgumentException(Translator::t('Use either at with a timezone or minutesBefore with an optional related task date.'));
			}
			if ($absolute) {
				if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.[0-9]+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $item['at'])) {
					throw new InvalidArgumentException(Translator::t('The absolute reminder must be an RFC3339 date and time with a timezone.'));
				}
				// iCalendar DATE-TIME stores whole seconds; accept RFC3339 fractions and discard only that fraction.
				$instant = preg_replace('/\.[0-9]+(?=Z|[+-])/', '', $item['at']);
				$date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $instant);
				$errors = DateTimeImmutable::getLastErrors();
				if ($date === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
					throw new InvalidArgumentException(Translator::t('The absolute reminder must be an RFC3339 date and time with a timezone.'));
				}
				$trigger = $date->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
				$params = ['VALUE'=>'DATE-TIME'];
			} else {
				$anchor = $item['related'] ?? 'DUE';
				if (!isset($task->{$anchor})) { self::missingAnchor(); }
				$trigger = $item['minutesBefore'] === 0 ? 'PT0M' : '-PT'.$item['minutesBefore'].'M';
				$params = ['RELATED'=>$anchor === 'DUE' ? 'END' : 'START'];
			}
			$text = $item['description'] ?? '';
			$alarm = $task->add('VALARM', ['ACTION'=>'DISPLAY','DESCRIPTION'=>$text === '' ? (string)$task->SUMMARY : $text]);
			$alarm->add('TRIGGER',$trigger,$params);
		}
	}
	/** @return never A relative alarm cannot use a missing task date. */
	public static function missingAnchor(): never {
		throw new InvalidArgumentException(Translator::t('The task dates are required by a relative reminder. Keep a date for the reminder.'));
	}
	/** @param VTodo|null $task Native task. @return list<array<string,mixed>> Safe alarm projection. */
	public static function inspect(?VTodo $task): array {
		$out=[];
		foreach (array_values($task?->select('VALARM') ?? []) as $i=>$alarm) {
			$out[]=['index'=>$i,'action'=>(string)$alarm->ACTION,'related'=>AlarmTrigger::parameter($alarm,'RELATED','START'),'trigger'=>(string)$alarm->TRIGGER,'offsetSeconds'=>AlarmTrigger::offset($alarm),'description'=>(string)$alarm->DESCRIPTION,'repeat'=>(string)$alarm->REPEAT];
		}
		return $out;
	}
}
