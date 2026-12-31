<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Renders the plans of files_upload_base64 and files_replace_base64 as Markdown lines, never with the content. */
final class TransferPlanText {
	/** Static renderer only. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $plan the plan of files_upload_base64
	 * @return list<string>|null the lines, or null when the plan lacks its path
	 */
	public static function upload(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null) {
			return null;
		}
		$lines = [Translator::t('Create the new file %s with the content you send.', [PlanFormatting::path($path)]), ''];
		$folder = PlanFormatting::text($plan, 'folder');
		if ($folder !== null) {
			$lines[] = '- ' . Translator::t('Inside: %s', [PlanFormatting::path($folder)]);
		}
		if (isset($plan['size'])) {
			$lines[] = '- ' . Translator::t('Size: %s', [PlanFormatting::bytes((int)$plan['size'])]);
		}
		$lines = array_merge($lines, self::type($plan));
		$lines[] = '- ' . CreationMessages::planNewFileConsequence();
		return array_merge($lines, PlanConsequences::sharing($plan), ['', TransferMessages::planUpload()]);
	}

	/**
	 * @param array<string, mixed> $plan the plan of files_replace_base64
	 * @return list<string>|null the lines, or null when the plan lacks its path
	 */
	public static function replace(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		if ($path === null) {
			return null;
		}
		$lines = [Translator::t('Replace the content of %s with the content you send.', [PlanFormatting::path($path)]), ''];
		$replaces = is_array($plan['replaces'] ?? null) ? $plan['replaces'] : [];
		if (isset($replaces['size'])) {
			$lines[] = '- ' . Translator::t('Current size: %s', [PlanFormatting::bytes((int)$replaces['size'])]);
		}
		if (isset($plan['size'])) {
			$lines[] = '- ' . Translator::t('New size: %s', [PlanFormatting::bytes((int)$plan['size'])]);
		}
		$lines = array_merge($lines, self::type($plan), PlanConsequences::backup($plan));
		$note = PlanFormatting::text($plan, 'backupNote');
		if ($note !== null) {
			$lines[] = '- ' . PlanText::inline($note, 800);
		}
		return array_merge($lines, PlanConsequences::sharing($plan), ['', TransferMessages::planReplace()]);
	}

	/**
	 * @param array<string, mixed> $plan a plan with the type detected in the content
	 * @return list<string> the line naming it, when the plan has one
	 */
	private static function type(array $plan): array {
		$type = PlanFormatting::text($plan, 'detectedType');
		return $type === null ? [] : ['- ' . Translator::t('Detected type: %s', [PlanFormatting::bold($type)])];
	}
}
