<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Mcp\Batch\BatchReceiptRows;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\{RendersReceiptFields, ToolModule, ToolPresentation};

/** Projects the existing plan or receipt without exposing tool arguments. */
final class WriteCardResult {
	/** Bytes, including JSON escapes, with room for the JSON-RPC and surrounding host envelope. */
	private const MAX_BYTES = 136000;

	/** Human-recognizable targets that may already be named in a receipt. */
	private const RECEIPT_TARGETS = ['path', 'from', 'to', 'destination', 'sheet', 'title', 'name', 'summary'];

	/** Readable receipt facts. Protocol status, internal IDs and raw enum values stay in the full receipt. */
	private const RECEIPT_DETAIL = [
		'message', 'verified', 'success', 'sent', 'copiedToSent', 'deleted', 'recoveryConfirmed', 'size', 'count',
		'location', 'organization', 'emails', 'phones', 'duedate', 'assignedUsers', 'description', 'docx_message', 'confirmationWaivedBy',
	];

	/**
	 * @param array<string, mixed> $result ordinary MCP result
	 * @param string $tool confirmed write tool name
	 * @param bool $compact whether the client explicitly negotiated the card format
	 * @param ToolModule $module module that executed the write
	 * @param (callable(array<string, mixed>): ?string)|null $link resolves a readable native target from the receipt only
	 * @return array<string, mixed> result with a card only when a JSON receipt has readable facts
	 */
	public static function receipt(array $result, string $tool, bool $compact, ToolModule $module, ?callable $link = null): array {
		$text = $result['content'][0]['text'] ?? null;
		if (($result['isError'] ?? false) === true || !is_string($text)) {
			return $result;
		}
		$decoded = json_decode($text);
		if (!$decoded instanceof \stdClass) {
			return $result;
		}
		$data = (array)$decoded;
		$structured = (array)($result['structuredContent'] ?? []);
		if (($data['requiresConfirmation'] ?? false) === true || ($data['requiresSharedConfirmation'] ?? false) === true
			|| ($data['status'] ?? '') === 'not_attempted' || ($structured['requiresConfirmation'] ?? false) === true
			|| ($structured['requiresSharedConfirmation'] ?? false) === true) {
			return $result;
		}
		try {
			$card = PlanCard::make('receipt', PlanText::inline(ToolPresentation::title($tool)), self::receiptRows($data, $module));
		} catch (\Throwable) {
			// Presentation must still deliver the ordinary receipt after a completed write.
			return $result;
		}
		if ($card['rows'] === []) {
			return $result;
		}
		if (BatchReceiptRows::incomplete($data)) {
			$card['incomplete'] = true;
		}
		try {
			$url = $link === null ? null : $link($data);
			if ($url !== null) {
				$card['openUrl'] = $url;
			}
		} catch (\Throwable) {
			// Route or read refusal leaves the original receipt available.
		}
		$original = $result + ['structuredContent' => $data];
		$decorated = self::attach($original, $card, $compact);
		return $decorated === $original ? $result : $decorated;
	}

	/**
	 * @param array<string, mixed> $data data already present in the mandatory textual receipt
	 * @param ToolModule $module module that can interpret domain-specific values
	 * @return \Generator<array<string, string>> permitted receipt rows in reading order
	 */
	private static function receiptRows(array $data, ToolModule $module): \Generator {
		foreach (['target' => self::RECEIPT_TARGETS, 'safeguard' => ['backupNote', 'backup', 'backupVerified'], 'field' => self::RECEIPT_DETAIL] as $kind => $fields) {
			foreach ($fields as $key) {
				$value = $data[$key] ?? null;
				// An incomplete batch says its outcome first, among the warnings, not in the last details.
				if ($value === null || ($key === 'message' && BatchReceiptRows::incomplete($data))) {
					continue;
				}
				if (in_array($key, ['emails', 'phones', 'assignedUsers', 'to'], true) && is_array($value)) {
					$value = implode(', ', array_filter($value, 'is_string'));
				}
				if (is_bool($value)) {
					$value = $value ? Translator::t('yes') : Translator::t('no');
				}
				if (is_scalar($value) && $value !== '') {
					yield ['kind' => $kind, 'label' => self::receiptLabel($key), 'text' => PlanText::inline((string)$value, PlanCard::MAX_CELL_BYTES)];
				}
			}
		}
		yield from BatchReceiptRows::of($data);
		if ($module instanceof RendersReceiptFields) {
			foreach ($module->renderReceiptFields($data) as $row) {
				yield ['kind' => 'field'] + $row;
			}
		}
		$message = $data['scheduling']->message ?? null;
		if (is_string($message)) {
			yield ['kind' => 'affected', 'text' => PlanText::inline($message, PlanCard::MAX_CELL_BYTES)];
		}
	}

	/** @param string $key allowlisted receipt field name @return string localized label */
	private static function receiptLabel(string $key): string {
		return match ($key) {
			'path' => Translator::t('Path'),
			'from' => Translator::t('From'),
			'to' => Translator::t('To'),
			'destination' => Translator::t('Destination'),
			'sheet' => Translator::t('Sheet'),
			'name' => Translator::t('Name'),
			'title', 'summary' => Translator::t('Title'),
			'backup' => Translator::t('Backup'),
			'backupNote' => Translator::t('Backup details'),
			'backupVerified' => Translator::t('Backup verified'),
			'description' => Translator::t('Description'),
			'location' => Translator::t('Location'),
			'organization' => Translator::t('Organization'),
			'message', 'docx_message' => Translator::t('Details'),
			'verified' => Translator::t('Verified'),
			'success' => Translator::t('Successful'),
			'sent' => Translator::t('Sent'),
			'copiedToSent' => Translator::t('Saved in Sent'),
			'deleted' => Translator::t('Deleted'),
			'recoveryConfirmed' => Translator::t('Recovery confirmed'),
			'size' => Translator::t('Size (bytes)'),
			'count' => Translator::t('Count'),
			'emails' => Translator::t('Emails'),
			'phones' => Translator::t('Phones'),
			'duedate' => Translator::t('Due date'),
			'assignedUsers' => Translator::t('Assignees'),
			'confirmationWaivedBy' => Translator::t('Confirmation waived by policy'),
		};
	}

	/**
	 * Shorten only the card. Retain the original result if even a single card row cannot fit.
	 *
	 * @param array<string, mixed> $result ordinary result with all the original structured fields
	 * @param array{mode:string, title:string, rows:list<array<string, string>>, truncated:bool, omittedRows:int, openUrl?:string, incomplete?:bool} $card projection
	 * @param bool $compact whether the host declared Apps support on this request
	 * @return array<string, mixed> bounded card envelope or original result
	 */
	public static function attach(array $result, array $card, bool $compact): array {
		$structured = $result['structuredContent'] ?? null;
		if (!is_array($structured) && !$structured instanceof \stdClass) {
			return $result;
		}
		$data = (array)$structured;
		if (array_key_exists(PlanCard::KEY, $data) || $card['rows'] === []) {
			return $result;
		}
		$decorated = $result;
		$decorated['structuredContent'] = [PlanCard::KEY => $card] + $data;
		if (strlen(self::encode($decorated)) <= self::MAX_BYTES) {
			return $decorated;
		}
		if (!$compact || strlen(self::encode($result)) >= self::MAX_BYTES) {
			return $result;
		}

		// A longer prefix always grows the envelope: each serialized row outweighs a shorter omission count.
		$best = $result;
		$first = 1;
		$total = count($card['rows']);
		$last = $total - 1;
		while ($first <= $last) {
			$kept = intdiv($first + $last, 2);
			$decorated['structuredContent'][PlanCard::KEY] = array_replace($card, [
				'rows' => array_slice($card['rows'], 0, $kept),
				'truncated' => true,
				'omittedRows' => $card['omittedRows'] + $total - $kept,
			]);
			if (strlen(self::encode($decorated)) <= self::MAX_BYTES) {
				$best = $decorated;
				$first = $kept + 1;
			} else {
				$last = $kept - 1;
			}
		}
		return $best;
	}

	/** @param mixed $value result or one part of it @return string JSON encoded as on the MCP wire */
	public static function encode(mixed $value): string {
		return ToolResult::encode($value, pretty: false);
	}
}
