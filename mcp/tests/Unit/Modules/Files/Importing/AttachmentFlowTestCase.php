<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Files\Backups\{BackupPlan, FileBackup};
use OCA\Mcp\Modules\Files\Creation\{FileCreation, ProtectedFileDestination};
use OCA\Mcp\Modules\Files\Editing\{ProtectedFileReplacement, ReplacementReceipt};
use OCA\Mcp\Modules\Files\Importing\{AttachmentAdmission, AttachmentImportSettings};
use OCA\Mcp\Modules\Files\Integration\{AttachmentAddresses, AttachmentDownload, ImportTransport};
use OCA\Mcp\Modules\Files\Writing\{ContentTypeGate, ContentWritePlan};
use OCA\Mcp\Platform\Backups\{BackupCopies, BackupLocation};
use OCA\Mcp\Platform\FileAccess\{ActorRoot, SharedWriteGuard};
use OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture;
use OCA\Mcp\Tests\Unit\Tools\Files\{FilesToolsTestCase, FilesCatalogWiring};
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IUserSession;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Shared wiring of the attachment tool flows: the real admission, the real download over a client double that behaves
 * as Guzzle's cURL handler (headers first, then chunks to the bounded sink), and the real protected creation and
 * replacement of Files over the fake tree, with an exclusion tag for hidden items.
 */
abstract class AttachmentFlowTestCase extends FilesToolsTestCase {
	/** Marker of the signed link's credential. */
	protected const SECRET = 'sig=SECRET-MARKER-789';
	/** The attachment argument as ChatGPT sends it. */
	protected const FILE = ['download_url' => 'https://files.oaiusercontent.com/file-9?se=1&' . self::SECRET, 'file_id' => 'file-9', 'mime_type' => 'application/pdf', 'file_name' => 'Contract.pdf'];
	/** The bytes the origin serves. */
	protected const BYTES = "%PDF-1.7\x00\xff binary\r\n";
	/** Exclusion tag of the tests. */
	protected const HIDDEN_TAG = '999';
	protected AttachmentAdmission $admission;
	protected ProtectedFileDestination $destination;
	protected ProtectedFileReplacement $replacement;
	protected FilesAccessGuard $visibility;
	/** @var int requests the origin received */
	protected int $requests = 0;
	/** @var int HTTP status of the origin */
	protected int $status = 200;
	/** @var (\Closure(): void)|null what happens on the server while the bytes arrive */
	protected ?\Closure $during = null;
	/** @var array<string, list<string>> exclusion tags by node id */
	protected array $tagged = [];

	/** Builds the real admission, download, creation and replacement around native doubles; imports on, both grants. */
	protected function setUp(): void {
		parent::setUp();
		$this->config->app['mcp'][AttachmentImportSettings::ENABLED_KEY] = 'yes';
		$this->config->app['mcp'][VisibilityGuard::CONFIG_KEY] = json_encode([self::HIDDEN_TAG]);
		$this->config->app['mcp'][BackupLocation::KEY] = json_encode(['version' => 1, 'folder' => 'MCP backups', 'reserved' => ['MCP backups', '.mcp-backups'], 'copies' => true]);
		foreach (['import_url', 'create', 'edit'] as $operation) {
			$this->sharePolicy->setGrant('alice', 'files', $operation, true);
		}
		$tags = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$tags->method('getTagIdsForObjects')->willReturnCallback(function (array $ids): array {
			return array_combine(array_map('strval', $ids), array_map(fn ($id): array => $this->tagged[(string)$id] ?? [], $ids));
		});
		$root = $this->visibilityRoot();
		$visibility = new FilesAccessGuard($this->config->mock($this), $tags, $root);
		$location = new BackupLocation(\OCA\Mcp\Tests\Unit\Service\BackupDocumentFixture::fromConfig($this, $this->config->appConfig($this)));
		$this->visibility = $visibility;
		$policy = new BackupCopies($location, $this->apps, $this->users);
		$wiring = FilesCatalogWiring::of($this->module);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->user);
		$access = $wiring->named('accessInfo');
		$locks = $wiring->named('locks');
		$types = (new FileTypePolicyFixture())->guard($this);
		$creation = new FileCreation($access, new SharedWriteGuard($access), $wiring->named('checkout'), $this->filenames,
			$visibility, $this->creationLogger, $locks, $types, $location, $this->tree->exclusiveCreation($this->config->mock($this)));
		$this->destination = new ProtectedFileDestination(new ActorRoot($root, $session), $creation, new SharedWriteGuard($access),
			$access, $visibility, $this->createMock(LoggerInterface::class));
		$this->replacement = new ProtectedFileReplacement(new ActorRoot($root, $session), $visibility,
			new ContentWritePlan(new SharedWriteGuard($access), $access, $locks, new BackupPlan($location, $policy)),
			new SharedWriteGuard($access), new ContentTypeGate($types),
			new FileBackup($this->apps, $this->users, $this->time, $this->config->mock($this), $visibility, $locks, $location, $policy),
			$locks, new ReplacementReceipt($visibility, $access), new \OCA\Mcp\Modules\Files\Writing\UnchangedWrite(new \OCA\Mcp\Modules\Files\Writing\PreWriteCheck()), $this->createMock(LoggerInterface::class));
		$config = $this->config->mock($this);
		$transport = new ImportTransport($config);
		$download = new AttachmentDownload($this->origin(), new AttachmentAddresses(static fn (string $host): array => ['93.184.216.34']), $transport, $this->createMock(LoggerInterface::class));
		$this->admission = new AttachmentAdmission(new AttachmentImportSettings($config), $transport, $this->sharePolicy, $download,
			\OCA\Mcp\Tests\Unit\InMemoryConfig::resolver($config), $this->createMock(LoggerInterface::class));
	}

	/** @return IClientService the origin: answers {@see self::$status} with {@see self::BYTES} in two chunks */
	private function origin(): IClientService {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $options): IResponse {
			$this->requests++;
			$response = $this->createMock(ResponseInterface::class);
			$response->method('getStatusCode')->willReturn($this->status);
			$response->method('getHeaderLine')->willReturnCallback(static fn (string $name): string => $name === 'Content-Length' ? (string)strlen(self::BYTES) : '');
			try {
				$options['on_headers']($response);
			} catch (\Throwable $e) {
				throw new \RuntimeException('on_headers failed for ' . $url, 0, $e);
			}
			if ($this->during !== null) {
				($this->during)();
			}
			foreach (str_split(self::BYTES, 8) as $chunk) {
				if ($options['sink']->write($chunk) !== strlen($chunk)) {
					throw new \RuntimeException('cURL error 23 for ' . $url);
				}
			}
			return $this->createMock(IResponse::class);
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		return $clients;
	}

	/**
	 * @param mixed $value a plan, a receipt or a message
	 * @return void the signed link appears nowhere in it
	 */
	protected function assertNoLink(mixed $value): void {
		$text = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString(self::SECRET, $text);
		self::assertStringNotContainsString('file-9?', $text);
	}

	/** @return list<string> paths of the files under every backup folder */
	protected function copies(): array {
		return array_values(array_filter(array_keys($this->tree->nodes), fn (string $p): bool => str_contains($p, '/MCP backups/') && $this->tree->nodes[$p]['type'] === 'file'));
	}
}
