<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\{DeletionApiShape, ShareAccessApi, TablesWriteCapabilities, SchemaApiShape};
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
				$this->assertSame(['code' => 'tables_row_batch_api', 'operations' => [], 'tools' => ['tables_create_rows']], $probe->capabilityReason());
			}
			$this->assertSame('tables_version', $this->probe('2.0.0', 35, true, $gone)->capabilityReason()['code']);
			$this->assertSame($tool, $this->probe('2.0.0', 35, true, $gone)->capabilityReason()['also']);
		}
		$this->assertTrue($this->probe('2.6.0', 35)->supports('tables.row_batch_api'), 'the members decide, not the version');
		$this->assertArrayNotHasKey('also', $this->probe('2.6.0', 35)->capabilityReason());
		$this->assertNull($this->probe('2.5.0', 35)->capabilityReason());
		$this->assertFalse($this->probe('2.5.0', 35, false)->supports('tables.row_batch_api'));
		$this->assertNull($this->probe('2.5.0', 35, false, static fn (): bool => false)->capabilityReason());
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
				self::assertContains($tool, $why['tools'] ?? $why['also']['tools'] ?? []);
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
			self::assertSame([
				'code' => 'tables_share_access_version', 'tools' => ['tables_list_shares', 'tables_update_share'], 'operations' => [],
			], $reasons->all()['tables'], $version);
		}
	}

	/** @return void Matching native class names alone do not prove the source. */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	public function testAlteredNativeSourceIsRefusedEvenWithKnownClassNames(): void {
		$source = tempnam(sys_get_temp_dir(), 'mcp-tables-share');
		try {
			file_put_contents($source, '<?php namespace OCA\Tables\Service { class ShareService {} class PermissionsService {} class ContextService {} } namespace OCA\Tables\Db { class Share {} }');
			require $source;
			self::assertFalse(ShareAccessApi::pinned(ShareAccessApi::LIST));
			self::assertFalse(ShareAccessApi::pinned(ShareAccessApi::UPDATE));
		} finally {
			unlink($source);
		}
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
