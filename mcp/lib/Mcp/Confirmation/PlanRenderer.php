<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\RendersPlans;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolModule;

/** Common confirmation envelope, with an optional module body and a bounded generic fallback. */
final class PlanRenderer {
	/** Metadata rendered separately from the generic body. */
	private const ENVELOPE_KEYS = ['tool', 'title', 'requiresConfirmation', 'message', 'action', 'etag', PlanState::ARGUMENT, 'warnings', 'lock', 'sharedCalendars', 'suggestedCalendar'];
	/** Text writes show their size rather than disclosing complete contents through a diff or snippet. */
	private const CONTENT_KEYS = ['content', 'old', 'new', 'diff'];
	/** Reusable references in generic plan bodies. */
	private const IDENTIFIERS = ['path', 'folderPath', 'backup', 'uid', 'etag', 'token', PlanState::ARGUMENT];
	/** Longest generic value shown to the person. */
	private const TEXT_MAX = 300;
	/** Longest instruction for the model; it is server text, so it is cut only against abuse. */
	private const INSTRUCTION_MAX = 2000;

	/**
	 * Module renderer failures must never prevent a person from seeing the generic confirmation plan.
	 *
	 * @param ToolModule $module module serving the tool
	 * @param string $tool tool name
	 * @param array<string, mixed> $plan complete structured plan, left unchanged
	 * @return string Markdown ready to show to the user
	 */
	public static function render(ToolModule $module, string $tool, array $plan): string {
		return self::presentation($module, $tool, $plan, false)[0];
	}

	/**
	 * @param ToolModule $module module serving the tool
	 * @param string $tool tool name
	 * @param array<string, mixed> $plan complete confirmation plan
	 * @param bool $chatApps whether a card can accompany the result
	 * @param bool $compact whether a negotiated host accepts a compact result
	 * @return array<string, mixed> text and structured plan in the normal MCP envelope
	 */
	public static function result(ToolModule $module, string $tool, array $plan, bool $chatApps, bool $compact): array {
		[$text, $card] = self::presentation($module, $tool, $plan, $chatApps);
		$result = ToolResult::structured($text, $plan);
		return $card === null ? $result : WriteCardResult::attach($result, $card, $compact);
	}

	/**
	 * @param ToolModule $module module serving the tool
	 * @param string $tool tool name
	 * @param array<string, mixed> $plan complete confirmation plan
	 * @param bool $chatApps whether to project the visible parts into a card
	 * @return array{string, array<string, mixed>|null} unchanged Markdown and its optional UI projection
	 */
	private static function presentation(ToolModule $module, string $tool, array $plan, bool $chatApps): array {
		$parts = [];
		$title = '';
		if (isset($plan['title']) && is_scalar($plan['title'])) {
			$title = PlanText::strong(self::scalar($plan['title']), self::TEXT_MAX);
			if ($title !== '') {
				$parts[] = $title;
			}
		}
		$body = self::body($module, $tool, $plan);
		if ($body !== '') {
			$parts[] = $body;
		}
		$warnings = [];
		foreach ((array)($plan['warnings'] ?? []) as $warning) {
			if (is_array($warning) && isset($warning['message']) && is_scalar($warning['message'])) {
				$warnings[] = '- ' . self::text($warning['message']);
			}
		}
		if ($warnings !== []) {
			$parts[] = '### ' . Translator::t('Warnings') . "\n\n" . implode("\n", $warnings);
		}
		$calendars = [];
		foreach ((array)($plan['sharedCalendars'] ?? []) as $calendar) {
			// The person recognizes a calendar by its name (and its owner, when it is not theirs); the path is for the model.
			if (is_array($calendar) && isset($calendar['name']) && is_scalar($calendar['name'])) {
				$owner = isset($calendar['owner']) && is_scalar($calendar['owner']) ? trim((string)$calendar['owner']) : '';
				$calendars[] = '- ' . ($owner === ''
					? self::text($calendar['name'])
					: Translator::t('%s, of %s', [self::text($calendar['name']), self::text($owner)]));
			}
		}
		if ($calendars !== []) {
			$parts[] = '### ' . Translator::t('Calendars shared with participants') . "\n\n" . implode("\n", $calendars);
		}
		$suggestion = '';
		if (is_array($plan['suggestedCalendar'] ?? null) && isset($plan['suggestedCalendar']['name'])) {
			$suggestion = PlanText::em(self::scalar($plan['suggestedCalendar']['name']), self::TEXT_MAX);
			if ($suggestion !== '') {
				$suggestion = Translator::t('Suggestion: use %s', [$suggestion]);
				$parts[] = $suggestion;
			}
		}
		$footer = Translator::t('Nothing was changed. Confirm to execute.');
		if (isset($plan['message']) && is_scalar($plan['message']) && $plan['message'] !== '') {
			$instruction = trim((string)$plan['message']);
			// The common model advice starts with the same no-change sentence the person just read.
			// Strip only that exact sentence, leaving all remaining confirmation advice intact.
			$firstSentence = explode('.', $footer, 2)[0] . '.';
			if ($instruction === $firstSentence || str_starts_with($instruction, $firstSentence . ' ')
				|| str_starts_with($instruction, $firstSentence . "\n")) {
				$instruction = trim(substr($instruction, strlen($firstSentence)));
			}
			if ($instruction !== '') {
				// These two localized instructions contain only server text and the exact Files path.
				$line = in_array($tool, ['talk_initialize_file_conversation', 'talk_join_file_conversation'], true)
					? '*' . PlanText::identifier($instruction) . '*'
					: PlanText::em($instruction, self::INSTRUCTION_MAX);
				$footer .= "\n\n" . $line;
			}
		}
		$repeat = self::repeatData($plan);
		if ($repeat !== '') {
			$footer .= "\n\n" . $repeat;
		}
		$parts[] = $footer;
		$card = null;
		if ($chatApps) {
			$cardBody = PlanText::forCard(static fn (): string => self::body($module, $tool, $plan));
			$card = PlanCard::make('plan', $title, PlanCard::planRows($cardBody, $tool, $warnings, $calendars, $suggestion));
		}
		return [implode("\n\n", $parts), $card];
	}

	/** @param array<string, mixed> $plan complete confirmation plan */
	private static function body(ToolModule $module, string $tool, array $plan): string {
		if ($module instanceof RendersPlans) {
			try {
				$body = $module->renderPlan($tool, $plan);
				if ($body !== null) {
					return $body;
				}
			} catch (\Throwable) {
				// Rendering is presentation only: a broken custom body falls back without losing the plan.
			}
		}
		return self::fields($plan, $tool);
	}

	/**
	 * What a client that shows only this text still needs to repeat the call: the etag or the plan_state of the plan
	 * and the calendars it can use. The person sees names; the exact values appear here, in the line meant for the model.
	 *
	 * @param array<string, mixed> $plan complete structured plan
	 * @return string one italic line with the values in inline code, or an empty string when there is nothing to add
	 */
	private static function repeatData(array $plan): string {
		$sentences = [];
		$etag = isset($plan['etag']) && is_scalar($plan['etag']) ? PlanText::identifier((string)$plan['etag'], code: true) : '';
		if ($etag !== '') {
			$sentences[] = Translator::t('To confirm, repeat the call with etag %s.', [$etag]);
		}
		$state = isset($plan[PlanState::ARGUMENT]) && is_scalar($plan[PlanState::ARGUMENT]) ? PlanText::identifier((string)$plan[PlanState::ARGUMENT], code: true) : '';
		if ($state !== '') {
			$sentences[] = Translator::t('To confirm, repeat the call with plan_state %s.', [$state]);
		}
		$candidates = [];
		foreach ((array)($plan['sharedCalendars'] ?? []) as $calendar) {
			$candidates[] = $calendar;
		}
		if ($candidates === [] && is_array($plan['suggestedCalendar'] ?? null)) {
			$candidates[] = $plan['suggestedCalendar'];
		}
		$options = [];
		foreach ($candidates as $calendar) {
			if (!is_array($calendar) || !isset($calendar['path']) || !is_scalar($calendar['path'])) {
				continue;
			}
			$path = PlanText::identifier((string)$calendar['path'], code: true);
			if ($path === '') {
				continue;
			}
			$name = isset($calendar['name']) && is_scalar($calendar['name']) ? PlanText::inline((string)$calendar['name'], 80) : '';
			$options[] = $name === '' ? $path : $path . ' (' . $name . ')';
		}
		if ($options !== []) {
			$sentences[] = Translator::t('To use another calendar, repeat the call with calendar %s.', [implode(', ', $options)]);
		}
		return $sentences === [] ? '' : '*' . implode(' ', $sentences) . '*';
	}

	/**
	 * Arrays become sublists at no more than two nested levels; deeper values are summarized.
	 *
	 * @param array<array-key, mixed> $fields fields to render
	 * @param string $tool tool name, for content and move special cases
	 * @param int $depth current sublist depth
	 * @return string generic Markdown body
	 */
	private static function fields(array $fields, string $tool, int $depth = 0): string {
		$lines = [];
		foreach ($fields as $key => $value) {
			if ($value === null || $value === [] || ($depth === 0 && in_array($key, self::ENVELOPE_KEYS, true))) {
				continue;
			}
			if (in_array($tool, ['files_edit', 'files_replace'], true) && in_array($key, self::CONTENT_KEYS, true)) {
				continue;
			}
			$prefix = str_repeat('  ', $depth) . '- ';
			if ($tool === 'files_move_batch' && $key === 'moves' && is_array($value)) {
				$lines[] = $prefix . self::label('moves') . ':';
				foreach ($value as $move) {
					if (is_array($move) && isset($move['from'], $move['to'])) {
						$lines[] = str_repeat('  ', min($depth + 1, 2)) . '- ' . PlanText::item(Translator::t('from %s → to %s',
							[PlanText::identifier(self::scalar($move['from'])), PlanText::identifier(self::scalar($move['to']))]));
					}
				}
				continue;
			}
			$label = is_int($key) ? (string)($key + 1) : self::label($key);
			if (!is_array($value)) {
				$identifier = in_array($key, self::IDENTIFIERS, true)
					|| (str_starts_with($tool, 'files_') && in_array($key, ['from', 'to', 'destination'], true));
				$lines[] = $prefix . $label . ': ' . ($identifier ? PlanText::identifier(self::scalar($value)) : self::text($value));
			} elseif (array_is_list($value) && count(array_filter($value, static fn (mixed $item): bool => !is_scalar($item) && $item !== null)) === 0) {
				$items = array_filter($value, static fn (mixed $item): bool => $item !== null);
				if ($items !== []) {
					$lines[] = $prefix . $label . ': ' . self::text(implode(', ', array_map(self::scalar(...), $items)));
				}
			} else {
				$nested = $depth < 2 ? self::fields($value, $tool, $depth + 1) : '...';
				if ($nested !== '') {
					$lines[] = $prefix . $label . ':' . ($depth < 2 ? "\n" : ' ') . $nested;
				}
			}
		}
		return implode("\n", $lines);
	}

	/** @param mixed $value plan value @return string translated scalar, with unsupported values omitted */
	private static function scalar(mixed $value): string {
		if (is_bool($value)) {
			return $value ? Translator::t('yes') : Translator::t('no');
		}
		return is_scalar($value) ? (string)$value : '';
	}

	/** @param mixed $value plan text @return string inert Markdown text of at most 300 characters */
	private static function text(mixed $value): string {
		return PlanText::inline(self::scalar($value), self::TEXT_MAX);
	}

	/** @param string $key plan key @return string translated known label or humanized unknown key */
	private static function label(string $key): string {
		return match ($key) {
			'arguments' => Translator::t('Arguments'),
			'destination' => Translator::t('Destination'),
			'path' => Translator::t('Path'),
			'size' => Translator::t('Size (bytes)'),
			'before' => Translator::t('Before'),
			'after' => Translator::t('After'),
			'moves' => Translator::t('Moves'),
			'from' => Translator::t('From'),
			'to' => Translator::t('To'),
			'recoverable' => Translator::t('Recoverable'),
			'shared' => Translator::t('Shared'),
			'owner' => Translator::t('Owner'),
			'backup' => Translator::t('Backup'),
			'consequence' => Translator::t('Consequence'),
			'count' => Translator::t('Count'),
			'name' => Translator::t('Name'),
			'description' => Translator::t('Description'),
			'enabled' => Translator::t('Enabled'),
			'tags' => Translator::t('Tags'),
			default => self::text(ucfirst(strtolower(preg_replace('/([a-z])([A-Z])/', '$1 $2', str_replace(['_', '-'], ' ', $key)) ?? $key))),
		};
	}
}
