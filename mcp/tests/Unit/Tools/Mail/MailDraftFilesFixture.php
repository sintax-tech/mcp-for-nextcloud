<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Mail\Attaching\MailDraftFiles;
use OCA\Mcp\Modules\Mail\Integration\{MailServices, MailLocalAttachmentCopies};
use OCA\Mcp\Modules\Mail\Writing\MailSaveBudget;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\TestCase;

/** Legacy no-attachment draft tests retain strict, unreadable Files collaborators. */
final class MailDraftFilesFixture {
	/** @param TestCase $test Running test. @param MailServices $services Native fixture. @param GrantPolicy $grants Existing grants. @return MailDraftFiles Protected attachment work, unused for no-attachment requests. */
	public static function make(TestCase $test, MailServices $services, GrantPolicy $grants): MailDraftFiles {
		$source = new class implements AttachmentFiles {
			public function inspect(string $userId, array $paths): array { throw new \LogicException('Files must not be read'); }
			public function contents(string $userId, array $snapshots, int $limit): array { throw new \LogicException('Files must not be read'); }
		};
		return new MailDraftFiles($grants, $source, new MailLocalAttachmentCopies($services), new MailSaveBudget((new InMemoryConfig())->mock($test)),
			\Closure::bind(static fn () => TestCase::createStub(\OCP\App\IAppManager::class), null, TestCase::class)());
	}
}
