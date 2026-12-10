<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\News;

use OCA\Mcp\Access\Grants\NewsAvailability;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\News\Integration\NewsCapabilities;
use OCA\Mcp\Modules\News\Integration\NewsSurface;
use OCA\Mcp\Modules\News\NewsRegistration;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

require_once __DIR__ . '/NewsNativeStubs.php';

/** Verifies fail-closed version bounds, surface reflection, registry caching, and boot registration for News. */
final class NewsCapabilitiesTest extends TestCase {
	/**
	 * @param string $version Installed News version or '' when missing.
	 * @param bool $enabled Whether News is enabled for anyone.
	 * @return IAppManager Stubbed app manager.
	 */
	private function apps(string $version, bool $enabled = true): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn($version);
		$apps->method('isEnabledForAnyone')->willReturn($enabled);
		return $apps;
	}

	/** @return iterable<string, array{0:int, 1:string, 2:bool}> Major, version, expected availability. */
	public static function versions(): iterable {
		yield 'NC34 proven minimum' => [34, '28.7.0', true];
		yield 'NC34 patch release' => [34, '28.7.1', true];
		yield 'NC34 below minimum' => [34, '28.6.9', false];
		yield 'NC34 News 29' => [34, '29.0.0', true];
		yield 'NC34 at exclusive maximum' => [34, '30.0.0', false];
		yield 'NC35 pinned release' => [35, '29.0.0', true];
		yield 'NC35 minor release' => [35, '29.1.0', true];
		yield 'NC35 shared minimum' => [35, '28.7.0', true];
		yield 'NC35 below minimum' => [35, '28.6.9', false];
		yield 'NC35 at exclusive maximum' => [35, '30.0.0', false];
		yield 'NC33 unsupported' => [33, '28.7.0', false];
		yield 'NC36 unsupported' => [36, '29.0.0', false];
		yield 'not installed' => [35, '', false];
	}

	/**
	 * @param int $major Nextcloud major.
	 * @param string $version News version.
	 * @param bool $expected Expected capability state.
	 * @return void
	 */
	#[DataProvider('versions')]
	public function testVersionRangePerMajorMatchesProvenReleases(int $major, string $version, bool $expected): void {
		$cap = new NewsCapabilities($this->apps($version, $version !== ''), $major, static fn (): bool => true);
		self::assertSame([NewsCapabilities::KEY], $cap->keys());
		self::assertSame($expected, $cap->native());
		self::assertSame($expected, $cap->supports(NewsCapabilities::KEY));
		if ($version !== '' && version_compare($version, '28.7.0', '<')) {
			self::assertNull($cap->incompatibility(), 'The shared minimum-version notice already covers this release');
			self::assertNull($cap->unsupportedVersion());
		}
	}

	/** @return void Disabled app, unknown key, or any missing native member fails closed. */
	public function testDisabledAppUnknownKeyAndMissingMembersFailClosed(): void {
		self::assertFalse((new NewsCapabilities($this->apps('29.0.0', false), 35, static fn (): bool => true))->supports(NewsCapabilities::KEY));
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::never())->method('getAppVersion');
		self::assertFalse((new NewsCapabilities($apps, 35, static fn (): bool => true))->supports('news.other'));

		foreach (NewsSurface::MEMBERS as [$class, $member]) {
			$cap = new NewsCapabilities(
				$this->apps('29.0.0'),
				35,
				static fn (string $c, string $m): bool => !($c === $class && $m === $member),
			);
			self::assertFalse($cap->supports(NewsCapabilities::KEY), "missing $class::$member");
			self::assertSame(NewsAvailability::API, $cap->incompatibility());
		}
	}

	/** @return void Reflected surface validates exact entity base, parameter counts, and return types. */
	public function testNewsSurfaceChecksRealSignaturesAndRejectsShapeDrift(): void {
		self::assertTrue((new NewsCapabilities($this->apps('28.7.0'), 34))->supports(NewsCapabilities::KEY));
		self::assertTrue((new NewsCapabilities($this->apps('29.0.0'), 35))->supports(NewsCapabilities::KEY));
		self::assertTrue((new NewsSurface())->supported());

		self::assertFalse((new NewsSurface([[NewsSurface::FEED, 'getTitle', [], 'string', 0]]))->supported());
		self::assertFalse((new NewsSurface([[NewsSurface::FOLDER, 'getParentId', [], 'int', 0]]))->supported());
		self::assertFalse((new NewsSurface([[NewsSurface::ITEM_SERVICE, 'find', ['string', 'int'], 'array', 2]]))->supported());
		self::assertFalse((new NewsSurface([[NewsSurface::ITEM_SERVICE, 'findAllWithFilters', ['string', 'int', 'int', 'int', 'bool', 'array', 'int'], 'array', 6]]))->supported());
		self::assertFalse((new NewsSurface([[NewsSurface::ITEM, 'missingMethod', [], 'void', 0]]))->supported());
	}

	/** @return void Probe exceptions propagate to CapabilityRegistry, which caches false with one sanitized warning. */
	public function testRegistryCatchesProbeThrowWithOneWarningAndCachesFalse(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::once())->method('getAppVersion')->willThrowException(new RuntimeException('secret details'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			'MCP capability probe failed: {probe}: {exception_class} (code {exception_code})',
			[
				'app' => 'mcp',
				'probe' => NewsCapabilities::class,
				'exception_class' => RuntimeException::class,
				'exception_code' => 0,
			],
		);
		$registry = new CapabilityRegistry([new NewsCapabilities($apps, 35)], $logger);
		self::assertFalse($registry->supports(NewsCapabilities::KEY));
		self::assertFalse($registry->supports(NewsCapabilities::KEY));
	}

	/** @return void A release beyond the shared ceiling reports the installed version before checking native classes. */
	public function testIncompatibilityAndToolDiscoveryShareTheInstallationResult(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::once())->method('getAppVersion')->with('news')->willReturn('30.0.0');
		$probe = new NewsCapabilities($apps, 35, static fn (): bool => throw new RuntimeException('must not probe classes'));
		self::assertSame(NewsAvailability::VERSION, $probe->incompatibility());
		self::assertSame('30.0.0', $probe->unsupportedVersion());
		self::assertFalse($probe->supports(NewsCapabilities::KEY));
	}

	/** @return void Boot binds the admin port lazily to the same probe used by tool discovery. */
	public function testRegistrationBindsAdminPortToTheProbe(): void {
		$registration = new NewsRegistration();
		$context = $this->createMock(IRegistrationContext::class);
		$probe = new NewsCapabilities($this->apps('29.0.0'), 35);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::once())->method('get')->with(NewsCapabilities::class)->willReturn($probe);
		$factory = null;
		$context->expects(self::once())->method('registerService')->with(NewsAvailability::class)
			->willReturnCallback(static function (string $service, callable $boundFactory) use (&$factory): void {
				$factory = $boundFactory;
			});
		$registration->register($context);
		self::assertSame([NewsCapabilities::class], $registration->probes());
		self::assertSame($probe, $factory($container));
	}
}
