<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Forms;

use OCA\Mcp\Modules\Forms\Creation\CreateFormTypes;
use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use OCA\Mcp\Modules\Forms\Reading\ResultsTypes;
use OCA\Mcp\Modules\Forms\Restructuring\QuestionTypes;
use PHPUnit\Framework\TestCase;

/** Compares the consumed native API across the official Forms release artifacts. */
final class FormsModernSourceContractTest extends TestCase {
	/** Verifies exact profiles, server ranges, native signatures and the separate read and creation domains. */
	public function testPublishedProfilesKeepTheNativeCallContract(): void {
		$source = file_get_contents(__DIR__ . '/../../../../fixtures/nextcloud-api/forms/fm-48b.json');
		$evidence = json_decode($source, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame(['5.4.2', '5.4.3', '5.4.4', '5.4.5', '5.4.6', '5.5.0', '5.5.1', '5.5.2'], array_keys($evidence));
		$baseline = $evidence['5.4.2'];
		self::assertSame(FormsSourcePins::all()['5.4.2'], $baseline['archiveSha256']);
		foreach (array_slice($evidence, 1, preserve_keys: true) as $version => $release) {
			self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $release['archiveSha256']);
			self::assertSame([33, 35], $release['nextcloud']);
			self::assertSame(FormsVersionProfiles::get('5.4.2'), FormsVersionProfiles::get($version), $version);
			foreach ([32, 33, 34, 35, 36] as $major) {
				self::assertSame($major >= 33 && $major <= 35, FormsVersionProfiles::supportsServer($version, $major), "$version on NC$major");
			}
			foreach ($baseline['sources'] as $class => $entry) {
				foreach ($entry['methods'] ?? [] as $method => [$signature]) {
					if (in_array($version, ['5.5.1', '5.5.2'], true)) {
						// MCP calls canCreateForms() without arguments and resolves FormsService through the native container.
						$signature = match ("$class::$method") {
							'Service/ConfigService::canCreateForms' => 'public function canCreateForms(?IUser $user = null): bool',
							'Service/FormsService::__construct' => str_replace(' )', ' private readonly IUserMountCache $userMountCache, )', $signature),
							default => $signature,
						};
					}
					self::assertSame($signature, $release['sources'][$class]['methods'][$method][0], "$version $class::$method");
				}
			}
			$native = $release['answerTypes'];
			$read = version_compare($version, '5.5.0', '<') ? array_diff(ResultsTypes::SUPPORTED, ['datepoll']) : ResultsTypes::SUPPORTED;
			self::assertEqualsCanonicalizing($read, $native, $version);
		}
		self::assertNotContains('datepoll', CreateFormTypes::SUPPORTED);
		self::assertNotContains('datepoll', QuestionTypes::CREATABLE);
	}
}
