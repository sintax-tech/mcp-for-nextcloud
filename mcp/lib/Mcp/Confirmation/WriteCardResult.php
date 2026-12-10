<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\ToolPresentation;

/** Adds an MCP App card without using arguments or making another read after a write. */
final class WriteCardResult {
	/** Bytes, including JSON escapes, with room for the JSON-RPC and surrounding host envelope. */
	private const MAX_BYTES = 136000;
	private const WORKFLOW = [
		'requiresConfirmation', 'requiresSharedConfirmation', 'tool', 'title', 'action', 'message',
		'etag', 'id', 'fileId', 'path', PlanState::ARGUMENT, 'plan_state_argument', 'occurrence', 'occurrences', 'requires_occurrence',
		'calendar', 'sharedCalendars', 'suggestedCalendar', 'warnings',
	];
	private const RECEIPT_TARGETS = ['path', 'from', 'to', 'destination', 'sheet', 'title', 'name', 'summary', 'draftId'];
	private const RECEIPT_DETAIL = [
		'message', 'status', 'outcome', 'verified', 'success', 'sent', 'copiedToSent', 'deleted',
		'recoveryConfirmed', 'trash', 'size', 'count', 'start', 'end', 'location', 'allDay', 'organization',
		'emails', 'phones', 'duedate', 'due', 'boardId', 'stackId', 'assignedUsers', 'description', 'docx_message',
	];

	/**
	 * @param array<string, mixed> $result ordinary MCP result
	 * @param string $tool confirmed write tool name
	 * @param bool $compact whether the client negotiated the card format
	 * @return array<string, mixed> result with a card only when there is readable receipt data
	 */
	public static function receipt(array $result, string $tool, bool $compact): array {
		if (($result['isError'] ?? false) === true) {
			return $result;
		}
		$text = $result['content'][0]['text'] ?? null;
		if (!is_string($text) || trim($text) === '') {
			return $result;
		}
		$data = json_decode($text, true);
		if (is_array($data) && (($data['requiresConfirmation'] ?? false) === true
			|| ($data['requiresSharedConfirmation'] ?? false) === true || ($data['status'] ?? '') === 'not_attempted')) {
			return $result;
		}
		if (($result['structuredContent']['requiresConfirmation'] ?? false) === true
			|| ($result['structuredContent']['requiresSharedConfirmation'] ?? false) === true) {
			return $result;
		}
		$rows = is_array($data) ? self::receiptRows($data) : PlanCardRows::body($text, $tool);
		$card = PlanCard::make('receipt', PlanText::inline(ToolPresentation::title($tool)), $rows);
		return $card['rows'] === [] ? $result : self::attach($result, $card, $compact);
	}

	/**
	 * @param array<string, mixed> $data data already present in the mandatory textual receipt
	 * @return \Generator<array<string, string>> permitted receipt rows in reading order
	 */
	private static function receiptRows(array $data): \Generator {
		foreach (['target' => self::RECEIPT_TARGETS, 'safeguard' => ['backupNote', 'backup', 'backupVerified'], 'field' => self::RECEIPT_DETAIL] as $kind => $fields) {
			foreach ($fields as $key) {
				$value = $data[$key] ?? null;
				if (in_array($key, ['emails', 'phones', 'assignedUsers', 'to'], true) && is_array($value)) {
					$value = implode(', ', array_filter($value, 'is_string'));
				}
				if (is_bool($value)) {
					$value = $value ? Translator::t('yes') : Translator::t('no');
				}
				if (is_scalar($value) && $value !== '') {
					yield ['kind' => $kind, 'label' => self::receiptLabel($key), 'text' => PlanText::inline((string)$value, 1200)];
				}
			}
		}
		$message = $data['scheduling']['message'] ?? null;
		if (is_string($message)) {
			yield ['kind' => 'affected', 'text' => PlanText::inline($message, 1200)];
		}
	}

	/** @param string $key receipt field name @return string localized label where the plan has one */
	private static function receiptLabel(string $key): string {
		return match ($key) {
			'path' => Translator::t('Path'),
			'from' => Translator::t('From'),
			'to' => Translator::t('To'),
			'name' => Translator::t('Name'),
			'title' => Translator::t('Title'),
			'backup' => Translator::t('Backup'),
			'description' => Translator::t('Description'),
			'location' => Translator::t('Location'),
			'start' => Translator::t('Start'),
			'end' => Translator::t('End'),
			default => ucfirst(strtolower(str_replace('_', ' ', preg_replace('/([a-z])([A-Z])/', '$1 $2', $key) ?? $key))),
		};
	}

	/**
	 * Keep the complete mandatory text and the gates needed to repeat the call. Fall back to
	 * the original protocol result whenever fitting the card would sacrifice either one.
	 *
	 * @param array<string, mixed> $result ordinary result
	 * @param array<string, mixed> $card projection of displayed values
	 * @param bool $compact whether the host declared Apps support on this request
	 * @return array<string, mixed> bounded card envelope or original result
	 */
	public static function attach(array $result, array $card, bool $compact): array {
		$data = $result['structuredContent'] ?? [];
		$decorated = $result;
		$decorated['structuredContent'] = [PlanCard::KEY => $card] + $data;
		if (strlen(self::encode($decorated)) <= self::MAX_BYTES) {
			return $decorated;
		}
		if (!$compact) {
			return $result;
		}

		$workflow = array_intersect_key($data, array_fill_keys(self::WORKFLOW, true));
		$details = array_diff_key($data, $workflow, [PlanCard::KEY => true]);
		$base = $result;
		$base['structuredContent'] = [PlanCard::KEY => $card, 'omittedDetails' => count($details)] + $workflow;
		if (strlen(self::encode($base)) > self::MAX_BYTES) {
			return $result;
		}

		$left = self::MAX_BYTES - strlen(self::encode($base));
		foreach ($details as $key => $value) {
			$size = strlen(self::encode([$key => $value])) - 1;
			if ($size <= $left && !array_key_exists($key, $base['structuredContent'])) {
				$base['structuredContent'][$key] = $value;
				$base['structuredContent']['omittedDetails']--;
				$left -= $size;
			}
		}
		return $base;
	}

	/** @param mixed $value result or one part of it @return string JSON encoded as on the MCP wire */
	public static function encode(mixed $value): string {
		return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	}
}
