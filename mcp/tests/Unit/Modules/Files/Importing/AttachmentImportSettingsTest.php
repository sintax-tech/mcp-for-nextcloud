<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use InvalidArgumentException;
use OCA\Mcp\Controller\ChatAttachmentsController;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings;
use OCA\Mcp\Modules\Files\Integration\AttachmentImportProbe;
use OCA\Mcp\Modules\Files\Integration\ImportTransport;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The administrator's settings start off, with the ChatGPT file host and 20 MiB, and accept only exact host names and
 * a limit up to the maximum; the admin API writes nothing on a refused body. The capability holds only with imports
 * on, at least one host and a qualifying transport, and is false when anything throws.
 */
final class AttachmentImportSettingsTest extends TestCase {
	/** @var array<string, string> app values */
	private array $app = [];
	/** @var array<string, mixed> system values */
	private array $system = [];

	/** @return void a fresh installation is off, with the default host and limit */
	public function testDefaults(): void {
		$settings = new AttachmentImportSettings($this->config());
		self::assertFalse($settings->enabled());
		self::assertSame(['files.oaiusercontent.com'], $settings->hosts());
		self::assertSame(20 * 1024 * 1024, $settings->maxBytes());
	}

	/** @return void a valid save is read back normalized, without duplicates */
	public function testSaveNormalizes(): void {
		$settings = new AttachmentImportSettings($this->config());
		$settings->save(true, [' Files.OAIUserContent.com ', 'files.oaiusercontent.com', 'cdn.example.org'], 64);
		self::assertTrue($settings->enabled());
		self::assertSame(['files.oaiusercontent.com', 'cdn.example.org'], $settings->hosts());
		self::assertSame(64 * 1024 * 1024, $settings->maxBytes());
		$settings->save(false, [], 1);
		self::assertSame([], $settings->hosts());
	}

	/** @return iterable<string, array{list<mixed>, int}> refused hosts and limits */
	public static function refused(): iterable {
		yield 'wildcard' => [['*.oaiusercontent.com'], 20];
		yield 'ip' => [['93.184.216.34'], 20];
		yield 'port' => [['files.oaiusercontent.com:443'], 20];
		yield 'scheme' => [['https://files.oaiusercontent.com'], 20];
		yield 'single label' => [['localhost'], 20];
		yield 'path' => [['files.oaiusercontent.com/x'], 20];
		yield 'not a string' => [[42], 20];
		yield 'zero' => [['files.oaiusercontent.com'], 0];
		yield 'over max' => [['files.oaiusercontent.com'], AttachmentImportSettings::MAX_MIB + 1];
		yield 'too many' => [array_map(static fn (int $i): string => 'h' . $i . '.example.org', range(1, AttachmentImportSettings::MAX_HOSTS + 1)), 20];
	}

	/**
	 * @param list<mixed> $hosts hosts to save
	 * @param int $mib limit to save
	 * @return void a refused value writes nothing, and the admin API answers 400
	 */
	#[DataProvider('refused')]
	public function testRefusedValuesWriteNothing(array $hosts, int $mib): void {
		$settings = new AttachmentImportSettings($this->config());
		try {
			$settings->save(true, $hosts, $mib);
			self::fail('Saved an invalid value');
		} catch (InvalidArgumentException) {
			self::assertSame([], $this->app);
		}
		$response = $this->controller(['enabled' => true, 'hosts' => $hosts, 'mib' => $mib])->update();
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame([], $this->app);
	}

	/** @return void the admin API saves a valid body and reports the transport reasons */
	public function testControllerSavesAndReportsTheTransport(): void {
		$this->system = ['proxy' => 'proxy.local:3128'];
		$data = $this->controller(['enabled' => true, 'hosts' => ['files.oaiusercontent.com'], 'mib' => 5])->update()->getData();
		self::assertTrue($data['enabled']);
		self::assertSame(5, $data['mib']);
		self::assertSame([ImportTransport::PROXY], $data['problems']);
		self::assertSame(Http::STATUS_BAD_REQUEST, $this->controller(['enabled' => 'yes', 'hosts' => [], 'mib' => 5])->update()->getStatus());
	}

	/** @return void disabled native locking is an admin diagnostic and does not disable imports */
	public function testFileLockingDiagnosticDoesNotDisableImports(): void {
		$this->app = [AttachmentImportSettings::ENABLED_KEY => 'yes'];
		self::assertSame([], $this->controller([])->show()->getData()['problems']);
		$this->system['filelocking.enabled'] = false;
		$config = $this->config();
		$transport = new ImportTransport($config);
		$probe = new AttachmentImportProbe(new AttachmentImportSettings($config), $transport, $this->chatGptRequest());
		self::assertTrue($probe->supports(AttachmentImportProbe::KEY));
		self::assertSame(['file-locking-disabled'], $this->controller([])->show()->getData()['problems']);
	}

	/** @return void the capability needs imports on, a host and a qualifying transport */
	public function testProbe(): void {
		$request = $this->chatGptRequest();
		$probe = fn (): CapabilityProbe => new AttachmentImportProbe(new AttachmentImportSettings($this->config()), new ImportTransport($this->config()), $request);
		self::assertSame([AttachmentImportProbe::KEY], $probe()->keys());
		self::assertFalse($probe()->supports(AttachmentImportProbe::KEY), 'off by default');
		$this->app = [AttachmentImportSettings::ENABLED_KEY => 'yes'];
		self::assertTrue($probe()->supports(AttachmentImportProbe::KEY));
		self::assertFalse($probe()->supports('files.other'));
		$this->app[AttachmentImportSettings::HOSTS_KEY] = '[]';
		self::assertFalse($probe()->supports(AttachmentImportProbe::KEY), 'no host');
		$this->app[AttachmentImportSettings::HOSTS_KEY] = '{"not":"a list"}';
		self::assertFalse($probe()->supports(AttachmentImportProbe::KEY), 'unreadable hosts');
		unset($this->app[AttachmentImportSettings::HOSTS_KEY]);
		foreach (['proxy' => 'p:1', 'diagnostics.logging' => true, 'profiler' => true] as $key => $value) {
			$this->system = [$key => $value];
			self::assertFalse($probe()->supports(AttachmentImportProbe::KEY), $key);
		}
		$this->system = [];
		$failing = $this->createMock(IConfig::class);
		$failing->method('getAppValue')->willThrowException(new \RuntimeException('config'));
		$registry = new CapabilityRegistry([new AttachmentImportProbe(new AttachmentImportSettings($failing), new ImportTransport($this->config()), $request)], new NullLogger());
		self::assertFalse($registry->supportsAll([AttachmentImportProbe::KEY]), 'an exception is false');
	}

	/** @return IRequest The compatible client used when testing the server-side settings and transport. */
	private function chatGptRequest(): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('User-Agent')->willReturn('openai-mcp/1.0.0');
		return $request;
	}

	/** @return IConfig app and system values backed by this test */
	private function config(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->app[$key] ?? $default);
		$config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
			$this->app[$key] = $value;
		});
		$config->method('getSystemValueString')->willReturnCallback(fn (string $key, string $default = ''): string => (string)($this->system[$key] ?? $default));
		$config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default = ''): mixed => $this->system[$key] ?? $default);
		$config->method('getSystemValueBool')->willReturnCallback(fn (string $key, bool $default = false): bool => (bool)($this->system[$key] ?? $default));
		return $config;
	}

	/**
	 * @param array<string, mixed> $body request body
	 * @return ChatAttachmentsController the admin API over this test's configuration
	 */
	private function controller(array $body): ChatAttachmentsController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key): mixed => $body[$key] ?? null);
		$config = $this->config();
		return new ChatAttachmentsController('mcp', $request, new AttachmentImportSettings($config), new ImportTransport($config), $config);
	}
}
