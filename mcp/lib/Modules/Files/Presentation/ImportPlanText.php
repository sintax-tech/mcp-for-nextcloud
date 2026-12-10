<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * Renders the plans of the attachment tools as Markdown lines. Every value the client declared (name, type) and every
 * path is inert text; the plan never holds the URL, so it cannot show it.
 */
final class ImportPlanText {
	/** Static renderer only. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $plan the plan of files_import_attachment
	 * @return list<string>|null the lines, or null when the plan lacks its path
	 */
	public static function import(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null) {
			return null;
		}
		$lines = [Translator::t('Save the chat attachment as the new file %s.', [PlanFormatting::bold($path)]), ''];
		$folder = PlanFormatting::text($plan, 'folder');
		if ($folder !== null) {
			$lines[] = '- ' . Translator::t('Inside: %s', [PlanFormatting::bold($folder)]);
		}
		$lines = array_merge($lines, self::attachment($plan));
		$lines[] = '- ' . CreationMessages::planNewFileConsequence();
		return array_merge($lines, PlanConsequences::sharing($plan), ['', ImportMessages::planImport()]);
	}

	/**
	 * @param array<string, mixed> $plan the plan of files_replace_with_attachment
	 * @return list<string>|null the lines, or null when the plan lacks its path
	 */
	public static function replace(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null) {
			return null;
		}
		$lines = [Translator::t('Replace the content of %s with the chat attachment.', [PlanFormatting::bold($path)]), ''];
		$replaces = is_array($plan['replaces'] ?? null) ? $plan['replaces'] : [];
		if (isset($replaces['size'])) {
			$lines[] = '- ' . Translator::t('Current size: %s', [PlanFormatting::bytes((int)$replaces['size'])]);
		}
		$lines = array_merge($lines, self::attachment($plan), PlanConsequences::backup($plan));
		$note = PlanFormatting::text($plan, 'backupNote');
		if ($note !== null) {
			$lines[] = '- ' . PlanText::inline($note, 800);
		}
		return array_merge($lines, PlanConsequences::sharing($plan), ['', ImportMessages::planReplace()]);
	}

	/**
	 * @param array<string, mixed> $plan a plan with an `attachment` entry and the limit
	 * @return list<string> the declared name and type, the origin and the limit
	 */
	private static function attachment(array $plan): array {
		$attachment = is_array($plan['attachment'] ?? null) ? $plan['attachment'] : [];
		$lines = [];
		if (is_string($attachment['fileName'] ?? null)) {
			$lines[] = '- ' . Translator::t('Attachment: %s', [PlanFormatting::bold($attachment['fileName'])]);
		}
		$type = is_string($attachment['mimeType'] ?? null) ? $attachment['mimeType'] : ImportMessages::unknownType();
		$lines[] = '- ' . Translator::t('Declared type: %s', [PlanFormatting::bold($type)]);
		if (is_string($attachment['host'] ?? null)) {
			$lines[] = '- ' . Translator::t('Downloaded from: %s', [PlanFormatting::bold($attachment['host'])]);
		}
		if (isset($plan['maxBytes'])) {
			$lines[] = '- ' . Translator::t('The attachment can weigh up to %s; its size is known only when it arrives.', [PlanFormatting::bytes((int)$plan['maxBytes'])]);
		}
		return $lines;
	}
}
