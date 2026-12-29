<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Forms;

use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use PHPUnit\Framework\TestCase;

/** Keeps the destructive Forms surface on the exact archive reviewed for this workflow. */
final class FormsDeleteSourceContractTest extends TestCase {
	public function testOnlyThePinnedDeletionSurfaceIsPublished(): void {
		$directory = __DIR__ . '/../../../../fixtures/nextcloud-api/forms/';
		$evidence = json_decode(file_get_contents($directory . 'fm-48h.json'), true, flags: JSON_THROW_ON_ERROR);
		$reference = json_decode(file_get_contents($directory . 'fm-48b.json'), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['5.5.2'], array_keys($evidence));
		self::assertSame($reference['5.5.2']['archiveSha256'], $evidence['5.5.2']['archiveSha256']);
		$sources = $evidence['5.5.2']['sources'];
		foreach ($sources as $source) {
			self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $source['sha256']);
			foreach ($source['methods'] as [$signature, $digest]) {
				self::assertNotSame('', $signature);
				self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $digest);
			}
		}
		self::assertSame('public function deleteForm(Form $form): void', $sources['Service/FormsService']['methods']['deleteForm'][0]);
		self::assertSame('public function deleteForm(Form $form): void', $sources['Db/FormMapper']['methods']['deleteForm'][0]);
		self::assertSame('public function removeAllForForm(Form $form): void', $sources['Service/UploadedFilesShareService']['methods']['removeAllForForm'][0]);
		self::assertSame('public function getFormsFolder(string $ownerId): ?Folder', $sources['Helper/FilePathHelper']['methods']['getFormsFolder'][0]);
		self::assertSame(['5.5.2'], array_values(array_filter(array_keys(FormsVersionProfiles::PROFILES), FormsVersionProfiles::supportsDeletion(...))));
		self::assertFalse(FormsVersionProfiles::supportsDeletion('5.5.3'));
	}
}
