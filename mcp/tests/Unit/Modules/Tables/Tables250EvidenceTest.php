<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\DeletionApiShape;
use OCA\Mcp\Modules\Tables\Integration\RelationApiShape;
use OCA\Mcp\Modules\Tables\Integration\SchemaApiShape;
use OCA\Mcp\Modules\Tables\Integration\SchemaVersionFamily;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Tests\Integration\Tables\Write\WriteParserPin;
use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Tables\TablesApiUsage;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/** Verifies the pinned 2.5.0 source delta against the native contracts the MCP already consumes. */
final class Tables250EvidenceTest extends TestCase {
	/** @return void Public schema shape, row call parameters and reviewed row parser facts still fit. */
	public function testPinnedSourceFitsTheSharedProfile(): void {
		$reference = self::fixture('tables-2.4.0');
		$release = self::fixture('tables-2.5.0');
		self::assertSame('5144d6b74f4ea4e907d9942539aade55d9bf3f2e5d0e58468cd2ce5a679a23c4', $release['archiveSha256']);
		self::assertSame($reference['archiveSha256'], $release['rowWrite']['referenceArchiveSha256']);
		self::assertSame($reference['rowWrite']['facts'], WriteParserPin::facts('2.5.0'));
		$manifest = self::fixture('schema-api');
		foreach (['Service/TableService.php', 'Service/ColumnService.php', 'Service/ViewService.php',
			'Dto/Column.php', 'Validation/ColumnDtoValidator.php', 'Db/View.php',
			'Model/ColumnSettings.php', 'Model/ViewSettings.php'] as $file) {
			self::assertSame($manifest['sources']['2.4.0']['files'][$file], $release['files']['lib/' . $file], $file);
		}
		$profile = SchemaVersionFamily::of('2.5.0', 35);
		self::assertSame('2.4.0', $profile);
		self::assertTrue(SchemaVersionFamily::modernDto($profile));

		$surfaces = $reference['surfaces'];
		foreach ($release['surfaceChanges'] as $class => $change) {
			$surfaces[$class] = array_replace($surfaces[$class], $change);
		}
		foreach (SchemaApiShape::members($profile) as [$class, $member]) {
			$key = str_starts_with($member, '@') ? 'fields' : 'methods';
			$before = $reference['surfaces'][$class][$key];
			$after = $surfaces[$class][$key];
			if ($key === 'fields') {
				self::assertContains(substr($member, 1), $after, $class . $member);
				continue;
			}
			self::assertArrayHasKey($member, $after, $class);
			self::assertSame($before[$member], $after[$member], $class . '::' . $member);
			self::assertSame($reference['surfaces'][$class]['types'][$member], $surfaces[$class]['types'][$member], $class . '::' . $member);
		}
		foreach (TablesApiUsage::POSITIONAL as $call => $arguments) {
			[$class, $method] = explode('::', $call);
			if ($arguments === [] && !isset($reference['surfaces'][$class]['methods'][$method])) continue;
			self::assertSame($reference['surfaces'][$class]['methods'][$method], $surfaces[$class]['methods'][$method], $call);
			self::assertSame($reference['surfaces'][$class]['types'][$method], $surfaces[$class]['types'][$method], $call);
		}
	}

	/** @return void The calls of the deletions, of the relations and of the total, their files and their signatures are the ones read in the 2.4.0 and 2.5.0 releases. */
	public function testPinnedSourceHasTheDeletionAndRelationCalls(): void {
		$reference = self::fixture('tables-2.4.0');
		$release = self::fixture('tables-2.5.0');
		foreach ([...DeletionApiShape::MEMBERS, ...RelationApiShape::MEMBERS, ...TablesWriteCapabilities::TOTAL_MEMBERS] as [$class, $method, $parameters]) {
			$names = array_map(static fn (array $parameter): string => $parameter['name'] . ($parameter['optional'] ? '?' : ''), $parameters);
			foreach ([$reference['surfaces'][$class], array_replace($reference['surfaces'][$class], $release['surfaceChanges'][$class] ?? [])] as $surface) {
				self::assertSame($names, $surface['methods'][$method], $class . '::' . $method);
				self::assertSame(array_column($parameters, 'type'), $surface['types'][$method], $class . '::' . $method);
			}
			self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $release['files']['lib/' . str_replace('\\', '/', substr($class, strlen('OCA\\Tables\\'))) . '.php'] ?? '', $class);
		}
	}

	/** @return void The calls are the same in 2.2.2; the row deletion of 1.0.10 takes no table, so the probe keeps the tools closed there. */
	public function testOlderReleasesHaveTheSameCallsOrStayClosed(): void {
		$server = static fn (string $major): array => (require __DIR__ . '/../../../fixtures/nextcloud-api/' . $major . '.php')['classes'];
		$surfaces = $server('35') + self::fixture('schema-api-surfaces')['pins']['2.2.2']['surfaces'];
		foreach ([...DeletionApiShape::MEMBERS, ...TablesWriteCapabilities::TOTAL_MEMBERS] as [$class, $method, $parameters]) {
			self::assertSame(array_map(static fn (array $parameter): string => $parameter['name'] . ($parameter['optional'] ? '?' : ''), $parameters), $surfaces[$class]['methods'][$method], $class . '::' . $method);
			self::assertSame(array_column($parameters, 'type'), $surfaces[$class]['types'][$method], $class . '::' . $method);
		}
		self::assertSame(['id', 'viewId', 'userId'], $server('34')['OCA\\Tables\\Service\\RowService']['methods']['delete']);
		self::assertNull(SchemaVersionFamily::of('1.0.10', 34));
	}

	/** @return void Layout and card members must be present for both schema and sharing on 2.5.0. */
	public function testLayoutAndCardMembersRemainRequired(): void {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('2.5.0');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		foreach (['@layout', '@viewSettings'] as $missing) {
			$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
			$logger->expects(self::once())->method('warning');
			$probe = new TablesWriteCapabilities($apps, $logger, 35, static fn (array $member): bool => $member[1] !== $missing);
			self::assertSame(['code' => 'tables_capability_unknown', 'operations' => ['schema', 'share'],
			'also' => [['code' => 'tables_share_access_api', 'tools' => ['tables_list_shares', 'tables_update_share']],
				['code' => 'tables_relation_api', 'tools' => ['tables_list_relation_targets']]]], $probe->capabilityReason());
			self::assertFalse($probe->supports('tables.native_schema_api'), $missing);
			self::assertFalse($probe->supports('tables.native_sharing_api'), $missing);
		}
	}

	/** @return void A failed sharing surface check leaves the proven schema capability available; a view deletion and an import read shares too. */
	public function testProbeExceptionNamesOnlyTheUnconfirmedOperation(): void {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('2.5.0');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$error = new \RuntimeException('Native sharing API unavailable');
		$logger->expects(self::once())->method('warning')->with(
			'The Tables app compatibility could not be confirmed.',
			['operations' => ['share', 'delete', 'import_file'], 'exception' => $error],
		);
		$probe = new TablesWriteCapabilities($apps, $logger, 35, static function (array $member) use ($error): bool {
			if (str_contains($member[0], 'Share') && $member[1] !== 'jsonSerialize' && $member[1] !== 'findAll') throw $error;
			return true;
		});
		self::assertTrue($probe->supports('tables.native_schema_api'));
		self::assertSame(['code' => 'tables_capability_unknown', 'operations' => ['share', 'delete', 'import_file'],
			'also' => [['code' => 'tables_share_access_api', 'tools' => ['tables_list_shares', 'tables_update_share']]]], $probe->capabilityReason());
	}

	/**
	 * @param string $name Fixture file stem.
	 * @return array<string,mixed> Pinned release evidence.
	 */
	private static function fixture(string $name): array {
		$base = __DIR__ . '/../../../fixtures/nextcloud-api/tables/';
		return json_decode(file_get_contents($base . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
	}
}
