<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Modules\Files\Transfer\ReplaceBase64Handler;
use OCA\Mcp\Modules\Files\Transfer\ReplaceBase64Preview;

/** Publishes files_replace_base64: an existing small file replaced by base64 content, under files.edit like files_replace. */
final class ReplaceBase64 implements WriteTool {
	/**
	 * @param ReplaceBase64Handler $handler the confirmed write
	 * @param ReplaceBase64Preview $plans the plan without effect
	 */
	public function __construct(private ReplaceBase64Handler $handler, private ReplaceBase64Preview $plans) {
	}

	/** @return ToolDefinition the static definition */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_replace_base64', 'module' => 'files', 'operation' => 'edit',
			'description' => TransferMessages::replaceTool(),
			'inputSchema' => FilesSchema::schema([
				'path' => ['type' => 'string', 'minLength' => 1, 'description' => TransferMessages::existingPath()],
				'content_base64' => ['type' => 'string', 'minLength' => 1, 'description' => TransferMessages::content()],
				'etag' => ['type' => 'string', 'description' => TransferMessages::etag()],
				'confirm_shared' => ['type' => 'boolean', 'description' => FilesMessages::confirmShared()],
				PlanState::ARGUMENT => ['description' => \OCA\Mcp\Modules\Files\Presentation\EditingMessages::planStateParameter()] + PlanState::property(),
			], ['path', 'content_base64'])]);
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string, mixed> the receipt
	 */
	public function execute(#[\SensitiveParameter] array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string, mixed> the plan
	 */
	public function preview(#[\SensitiveParameter] array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
