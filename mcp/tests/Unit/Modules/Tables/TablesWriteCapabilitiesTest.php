<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\{ApplicationApi, DeletionApiShape, ImportApiShape, ImportSources, RelationApiShape, SchemaApiShape, ShareAccessApi, TablesWriteCapabilities};
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Version ceilings, every consumed member, missing probes and probe failures stay fail-closed. */
final class TablesWriteCapabilitiesTest extends TestCase {
	/** @return void Every supported range is bounded; unproved families/prereleases remain hidden. */
	public function testVersionBoundaries(): void {
		foreach ([['2.2.3',35,false],
			['2.5.0',32,false],['2.5.0',33,true],['2.5.0',34,true],['2.5.0',35,true],['2.5.0',36,false],
			['2.5.1',35,false],['2.5.0-rc.1',35,false],
			['2.3.0',35,false],['2.3.1',35,true],['2.3.2',35,true],['2.3.3',35,false],['2.4.0',35,true],['2.4.0',34,true],['2.4.1',35,false],['2.4.0-rc.1',35,false],['2.3.2-rc.1',35,false],['2.0.0',34,false],] as [$version,$major,$allowed]) {
			$probe = $this->probe($version, $major);
			$this->assertSame($allowed, $probe->supports('tables.native_schema_api'), $version . '/' . $major);
			$this->assertSame($allowed, $probe->supports('tables.native_sharing_api'), $version . '/' . $major);
			$this->assertSame($allowed, $probe->supports('tables.native_deletion_api'), $version . '/' . $major);
		}
		$this->assertFalse($this->probe('2.3.2',35,false)->supports('tables.native_schema_api'));
	}
	/** @return void No individual missing native member is silently accepted. */
	public function testEachConsumedMemberIsRequired(): void {
		foreach (['2.2.2' => 34, '2.3.2' => 35, '2.4.0' => 35] as $profile => $major) {
			$members = SchemaApiShape::members($profile);
			foreach ($members as $missing) {
				$key = str_contains($missing[0], 'Share') ? 'tables.native_sharing_api' : 'tables.native_schema_api';
				$probe = $this->probe($profile, $major, true, static fn (array $entry): bool => $entry !== $missing);
				$this->assertFalse($probe->supports($key), $missing[0] . '::' . $missing[1]);
			}
		}
	}
	/** @return void The deletions need each member they call, with its exact signature; a missing one is told by operation. */
	public function testEachMemberOfTheDeletionsIsRequired(): void {
		foreach (DeletionApiShape::MEMBERS as $missing) {
			$probe = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $entry !== $missing);
			$this->assertFalse($probe->supports('tables.native_deletion_api'), $missing[0] . '::' . $missing[1]);
			$this->assertContains('delete', $probe->capabilityReason()['operations'], $missing[1]);
		}
		$probe = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $entry[0] !== 'OCA\\Tables\\Service\\RowService' || $entry[1] !== 'delete');
		$this->assertSame([true, true, true], array_map($probe->supports(...), ['tables.native_schema_api', 'tables.native_sharing_api', 'tables.row_batch_api']));
		$this->assertSame(['delete'], $probe->capabilityReason()['operations']);
	}
	/** @return void A list of rows needs its own native members on any Tables version; without them only that tool goes, with its reason. */
	public function testTheListOfRowsClosesAloneAndSaysWhy(): void {
		$tool = ['code' => 'tables_row_batch_api', 'tools' => ['tables_create_rows']];
		foreach (['getRowsCount', 'canReadRowsByElementId', 'getColumnBusinessObject', 'validateValue'] as $missing) {
			$gone = static fn (array $entry): bool => $entry[1] !== $missing || $entry[0] === 'OCA\\Tables\\Service\\PermissionsService' && count($entry[2]) !== 3;
			$probe = $this->probe('2.5.0', 35, true, $gone);
			$this->assertFalse($probe->supports('tables.row_batch_api'), $missing);
			if ($missing !== 'canReadRowsByElementId') {
				$this->assertTrue($probe->supports('tables.native_schema_api'), $missing);
				$this->assertSame(['code' => 'tables_capability_unknown', 'operations' => ['import_file'], 'also' => [$tool]], $probe->capabilityReason(), 'the import counts and checks rows with the same members');
			}
			$this->assertSame('tables_version', $this->probe('2.0.0', 35, true, $gone)->capabilityReason()['code']);
			$also = $this->probe('2.0.0', 35, true, $gone)->capabilityReason()['also'];
			$this->assertSame(['tables_application_version', $tool['code']], array_column($also, 'code'));
			$this->assertSame($tool, $also[1]);
		}
		$alone = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $entry[0] !== 'OCA\\Tables\\Service\\ColumnTypes\\TextLineBusiness');
		$this->assertSame(['code' => 'tables_row_batch_api', 'operations' => [], 'tools' => ['tables_create_rows']], $alone->capabilityReason());
		$this->assertTrue($this->probe('2.6.0', 35)->supports('tables.row_batch_api'), 'the members decide, not the version');
		$this->assertSame('tables_application_version', $this->probe('2.6.0', 35)->capabilityReason()['also'][0]['code']);
		$this->assertNull($this->probe('2.5.0', 35)->capabilityReason());
		$this->assertFalse($this->probe('2.5.0', 35, false)->supports('tables.row_batch_api'));
		$this->assertNull($this->probe('2.5.0', 35, false, static fn (): bool => false)->capabilityReason());
	}
	/** @return void The import opens with the releases whose importer was read, and needs each member it uses. */
	public function testTheImportNeedsItsReleaseAndEveryMember(): void {
		foreach ([['2.2.2', 34, false], ['2.3.1', 35, false], ['2.3.2', 35, false], ['2.4.0', 35, true], ['2.5.0', 34, true], ['2.5.0', 35, true], ['2.5.1', 35, false], ['2.5.0', 36, false]] as [$version, $major, $open]) {
			self::assertSame($open, $this->probe($version, $major)->supports(TablesWriteCapabilities::IMPORT), $version . '/' . $major);
		}
		self::assertFalse($this->probe('2.5.0', 35, false)->supports(TablesWriteCapabilities::IMPORT));
		foreach (ImportApiShape::MEMBERS as $missing) {
			$probe = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $entry !== $missing);
			self::assertFalse($probe->supports(TablesWriteCapabilities::IMPORT), $missing[0] . '::' . $missing[1]);
			self::assertContains('import_file', $probe->capabilityReason()['operations'], $missing[1]);
		}
		$gone = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $entry[1] !== 'importV2');
		self::assertSame(['code' => 'tables_capability_unknown', 'operations' => ['import_file']], $gone->capabilityReason());
		self::assertTrue($gone->supports('tables.native_schema_api'), 'only the import closes');
	}

	/** @return void An older release that keeps the other tools says which ones have the import. */
	public function testAnOlderReleaseSaysWhichOnesHaveTheImport(): void {
		$reason = $this->probe('2.3.2', 35)->capabilityReason();
		self::assertSame('tables_import_version', $reason['code']);
		self::assertSame('2.3.2', $reason['version']);
		self::assertSame(['import_file'], $reason['operations']);
		self::assertSame(['tables_application_version', ['apps']], [$reason['also'][0]['code'], $reason['also'][0]['operations']]);
		self::assertSame(['2.4.0', '2.5.0'], $reason['supportedVersions']);
		$broken = $this->probe('2.3.2', 35, true, static fn (array $entry): bool => !str_contains($entry[0], 'Share'))->capabilityReason();
		self::assertSame(['tables_capability_unknown', ['share', 'delete']], [$broken['code'], $broken['operations']]);
		self::assertSame(['tables_import_version', ['import_file']], [$broken['also'][0]['code'], $broken['also'][0]['operations']], 'the version is still the reason of the import');
	}

	/** @return void Exact signatures over sources nobody read keep the import closed: the real probe looks at the files. */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	public function testTheRealProbeRefusesAnImporterNobodyRead(): void {
		$source = tempnam(sys_get_temp_dir(), 'mcp-tables-import');
		try {
			file_put_contents($source, self::nativeClassSource(ImportApiShape::MEMBERS));
			require $source;
			foreach (ImportApiShape::MEMBERS as $member) self::assertTrue(SchemaApiShape::matches($member), $member[0] . '::' . $member[1]);
			$apps = $this->createStub(IAppManager::class);
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$apps->method('getAppVersion')->willReturn('2.5.0');
			self::assertFalse(ImportSources::pinned('2.5.0'));
			self::assertFalse((new TablesWriteCapabilities($apps, new \Psr\Log\NullLogger(), 35))->supports(TablesWriteCapabilities::IMPORT));
		} finally {
			unlink($source);
		}
	}

	/** @return void Direct share tools fail independently when an audited method is unavailable. */
	public function testShareAccessNeedsThePinnedVersionAndAllMembers(): void {
		foreach ([ShareAccessApi::LIST => 'tables_list_shares', ShareAccessApi::UPDATE => 'tables_update_share'] as $capability => $tool) {
			self::assertFalse($this->probe('2.4.0', 35)->supports($capability));
			self::assertFalse($this->probe('2.5.1', 35)->supports($capability));
			self::assertTrue($this->probe('2.5.0', 35)->supports($capability));
			foreach (ShareAccessApi::members($capability) as $missing) {
				$probe = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $missing !== $entry);
				self::assertFalse($probe->supports($capability));
				$why = $probe->capabilityReason();
				self::assertContains($tool, array_merge($why['tools'] ?? [], ...array_column($why['also'] ?? [], 'tools')));
			}
		}
		$pin = json_decode((string)file_get_contents(__DIR__ . '/../../../fixtures/nextcloud-api/tables/tables-2.5.0.json'), true, flags: JSON_THROW_ON_ERROR);
		$hashes = (new \ReflectionClass(ShareAccessApi::class))->getConstant('DIGESTS');
		foreach ($hashes as $class => $digest) {
			$path = 'lib/' . str_replace('\\', '/', substr($class, strlen('OCA\\Tables\\'))) . '.php';
			self::assertSame($pin['files'][$path], $digest);
		}
	}

	/** @return void Older supported installations name just the two missing tools in the inspector. */
	public function testInspectorNamesShareVersionWithoutBlockingExistingOperations(): void {
		foreach (['2.2.2', '2.3.1', '2.3.2', '2.4.0'] as $version) {
			$reasons = new \OCA\Mcp\Access\Policy\ModuleCapabilityReasons(
				$this->createStub(\OCA\Mcp\Access\Grants\NewsAvailability::class),
				$this->createStub(\OCA\Mcp\Access\Grants\ActivityAvailability::class),
				$this->probe($version, 35),
				$this->createStub(\OCA\Mcp\Access\Grants\FormsAvailability::class),
			);
			$share = ['code' => 'tables_share_access_version', 'tools' => ['tables_list_shares', 'tables_update_share']];
			$apps = ['code' => 'tables_application_version', 'operations' => ['apps'], 'tools' => ApplicationApi::TOOLS];
			$relation = ['code' => 'tables_relation_version', 'tools' => ['tables_list_relation_targets']];
			self::assertSame($version === '2.4.0' ? $apps + ['also' => [$share]] : [
				'code' => 'tables_import_version', 'operations' => ['import_file'], 'tools' => ['tables_import_file'],
				'version' => $version, 'supportedVersions' => ['2.4.0', '2.5.0'], 'also' => [$apps, $share, $relation],
			], $reasons->all()['tables'], $version);
		}
	}

	/** @return void When three capabilities are unavailable, each hidden group keeps its own reason, and a version that fits is never blamed. */
	public function testBatchReasonSurvivesWithOtherCapabilityReasons(): void {
		$probe = $this->probe('2.5.0', 35, true, static fn (array $member): bool => !in_array($member[1], ['@layout', 'getRowsCount'], true));
		$reason = $probe->capabilityReason();
		self::assertSame(['schema', 'share', 'import_file'], $reason['operations']);
		self::assertSame([
			['code' => 'tables_share_access_api', 'tools' => ['tables_list_shares', 'tables_update_share']],
			['code' => 'tables_row_batch_api', 'tools' => ['tables_create_rows']],
			['code' => 'tables_relation_api', 'tools' => ['tables_list_relation_targets']],
		], $reason['also']);
	}

	/** @return void Even exact native signatures are refused when the real probe detects different sources. */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	public function testRealShareProbeRejectsMatchingSignaturesWithUnpinnedSource(): void {
		$source = tempnam(sys_get_temp_dir(), 'mcp-tables-share');
		try {
			$members = [...\OCA\Mcp\Modules\Tables\Integration\SchemaApiShape::members('2.4.0'),
				...ShareAccessApi::members(ShareAccessApi::LIST), ...ShareAccessApi::members(ShareAccessApi::UPDATE), ...ApplicationApi::members()];
			file_put_contents($source, self::nativeClassSource($members));
			require $source;
			$apps = $this->createStub(IAppManager::class);
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$apps->method('getAppVersion')->willReturn('2.5.0');
			$probe = new TablesWriteCapabilities($apps, new \Psr\Log\NullLogger(), 35);
			self::assertTrue($probe->supports('tables.native_sharing_api'));
			self::assertFalse(ApplicationApi::pinned());
			self::assertFalse($probe->supports(ApplicationApi::KEY));
			foreach ([ShareAccessApi::LIST, ShareAccessApi::UPDATE] as $key) {
				foreach (ShareAccessApi::members($key) as $member) {
					self::assertTrue(\OCA\Mcp\Modules\Tables\Integration\SchemaApiShape::matches($member), $member[1]);
				}
				self::assertFalse(ShareAccessApi::pinned($key));
				self::assertFalse($probe->supports($key));
			}
		} finally {
			unlink($source);
		}
	}

	/** @param list<array> $members Pinned signatures. @return string Minimal synthetic native classes with exactly those signatures. */
	private static function nativeClassSource(array $members): string {
		$classes = [];
		foreach ($members as [$class, $name, $params, $result]) {
			$arguments = [];
			foreach ($params as $param) {
				$type = self::qualifiedType($param['type']);
				$default = $param['optional'] ? match ($type) {
					'bool' => ' = false', 'int' => ' = 0', 'string' => " = ''", 'array' => ' = []', default => ' = null',
				} : '';
				$arguments[] = trim($type . ' $' . $param['name']) . $default;
			}
			$returnType = $result === '' ? '' : ': ' . self::qualifiedType($result);
			$classes[$class][$name] = str_starts_with($name, '@') ? 'public $' . substr($name, 1) . ';'
				: 'public function ' . $name . '(' . implode(', ', $arguments) . ')' . $returnType . ' {}';
		}
		$source = '<?php ';
		foreach ($classes as $class => $definitions) {
			$boundary = strrpos($class, '\\');
			$source .= 'namespace ' . substr($class, 0, $boundary) . ' { class ' . substr($class, $boundary + 1)
				. ' { ' . implode(' ', $definitions) . ' } } ';
		}
		return $source;
	}

	/** @param string $type Pinned native type. @return string Source type for a stub in any namespace. */
	private static function qualifiedType(string $type): string {
		if (str_contains($type, '|')) return implode('|', array_map(self::qualifiedType(...), explode('|', $type)));
		if (!str_contains($type, '\\') && !class_exists($type)) return $type;
		return (str_starts_with($type, '?') ? '?' : '') . '\\' . ltrim($type, '?');
	}

	public function testApplicationProfileAndEveryNativeMemberAreRequired(): void {
		self::assertTrue($this->probe('2.5.0', 34)->supports(ApplicationApi::KEY));
		self::assertFalse($this->probe('2.5.1', 35)->supports(ApplicationApi::KEY));
		self::assertFalse($this->probe('2.5.0', 33)->supports(ApplicationApi::KEY));
		self::assertFalse($this->probe('2.5.0', 35, false)->supports(ApplicationApi::KEY));
		foreach (ApplicationApi::members() as $missing) {
			$probe = $this->probe('2.5.0', 35, true, static fn (array $member): bool => $member !== $missing);
			self::assertFalse($probe->supports(ApplicationApi::KEY), $missing[0] . '::' . $missing[1]);
			$reason = $probe->capabilityReason();
			self::assertContains('tables_application_api', [$reason['code'], ...array_column($reason['also'] ?? [], 'code')]);
		}
	}

	/** @return void Relations need the versions where Tables checks the target, and the member that does it; without them the other tools stay and the tool is named. */
	public function testRelationsNeedTheNativeTargetCheck(): void {
		$named = static function (?array $reason): ?string {
			foreach ([$reason ?? [], ...($reason['also'] ?? [])] as $entry) if (($entry['tools'] ?? []) === ['tables_list_relation_targets']) return $entry['code'];
			return null;
		};
		foreach (['2.2.2' => false, '2.3.1' => false, '2.3.2' => false, '2.4.0' => true, '2.5.0' => true] as $version => $allowed) {
			$probe = $this->probe($version, 35);
			$this->assertSame($allowed, $probe->supports(TablesWriteCapabilities::RELATION), $version);
			$this->assertTrue($probe->supports('tables.native_schema_api'), $version);
			$this->assertSame($allowed ? null : 'tables_relation_version', $named($probe->capabilityReason()), $version);
		}
		$this->assertFalse($this->probe('2.6.0', 35)->supports(TablesWriteCapabilities::RELATION));
		foreach (RelationApiShape::MEMBERS as $missing) {
			$probe = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $entry !== $missing);
			$this->assertFalse($probe->supports(TablesWriteCapabilities::RELATION), $missing[1]);
			$this->assertSame('tables_relation_api', $named($probe->capabilityReason()), 'a missing member is not blamed on the version');
		}
		$schema = $this->probe('2.5.0', 35, true, static fn (array $entry): bool => $entry[1] !== '@layout')->capabilityReason();
		$this->assertContains('schema', $schema['operations']);
		$this->assertSame('tables_relation_api', $named($schema), 'the relation says why even when the schema probe closes');
		$this->assertNull($named($this->probe('2.0.0', 35)->capabilityReason()), 'an unsupported version already says that the schema tools are gone');
	}
	/** @return void Discovery contains probe exceptions and logs once per request. */
	public function testExceptionAndMissingProbe(): void {
		$logger = $this->createMock(LoggerInterface::class); $logger->expects($this->once())->method('warning');
		$probe = $this->probe('2.3.2',35,true,static function (): bool { throw new \RuntimeException('native unavailable'); });
		$registry = new CapabilityRegistry([$probe], $logger);
		$this->assertFalse($registry->supports('tables.native_schema_api'));
		$this->assertFalse($registry->supports('tables.native_schema_api'));
		$this->assertFalse((new CapabilityRegistry([], $this->createMock(LoggerInterface::class)))->supports('tables.native_schema_api'));
	}
	/** @return void Equal short names in different namespaces are incompatible signatures. */
	public function testFullyQualifiedNativeParameterTypesAreRequired(): void {
		$entry = [NativeTypeShapeControl::class, 'accept', [['name' => 'value', 'type' => 'DateTime', 'optional' => false]], 'DateTime'];
		$this->assertTrue(SchemaApiShape::matches($entry));
		$entry[2][0]['type'] = 'Other\\DateTime';
		$this->assertFalse(SchemaApiShape::matches($entry));
	}
	/**
	 * @param string $version Installed version.
	 * @param int $major Server.
	 * @param bool $on Enablement.
	 * @param \Closure|null $shape Member seam.
	 * @return TablesWriteCapabilities Probe without native services.
	 */
	private function probe(string $version, int $major, bool $on = true, ?\Closure $shape = null): TablesWriteCapabilities {
		$apps = $this->createMock(IAppManager::class); $apps->method('getAppVersion')->willReturn($version); $apps->method('isEnabledForAnyone')->willReturn($on);
		return new TablesWriteCapabilities($apps, new \Psr\Log\NullLogger(), $major, $shape ?? static fn (): bool => true);
	}
}

/** Test-only signature control; no native services are constructed. */
final class NativeTypeShapeControl {
	/**
	 * @param \DateTime $value Typed dependency.
	 * @return \DateTime Same dependency.
	 */
	public function accept(\DateTime $value): \DateTime { return $value; }
}
