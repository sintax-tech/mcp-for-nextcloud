<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Attaching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\Presentation\MailFileMessages;
use OCP\App\IAppManager;

/** Native attachment copies predate the draft save that actually preserves them (Mail 5.12.5). */
final class MailDraftFileSupport {
	/** First fixed Mail release retaining handled attachments in saveLocalDraft's MIME part. */
	public const MINIMUM_VERSION = '5.12.5';
	/** Static capability check only. */
	private function __construct() {}
	/** @param IAppManager $apps Installed app metadata. @return void Refuse unknown or lossy native versions before planning or copying. */
	public static function assertKept(IAppManager $apps): void {
		try { $kept = self::kept((string)$apps->getAppVersion(MailServices::APP_ID)); }
		catch (\Throwable) { $kept = false; }
		if (!$kept) { throw new ToolFailure(MailFileMessages::versionRequired()); }
	}
	/** @param string $version Installed Mail version. @return bool Whether the native draft path retains attachments. */
	public static function kept(string $version): bool {
		return preg_match('/^\d+\.\d+\.\d+/', $version) === 1 && version_compare($version, self::MINIMUM_VERSION, '>=');
	}
}
