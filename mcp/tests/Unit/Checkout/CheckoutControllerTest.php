<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Checkout;

use OCA\Mcp\Controller\CheckoutController;
use OCA\Mcp\Modules\Files\Checkout\CheckoutToken;
use OCA\Mcp\L10n\UserL10n;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Presentation\{CheckoutMessages, EditingMessages};
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLock;
use OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLockManager;
use OCP\Files\Lock\ILock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The controller with the request body staged, since php://input is not readable from a unit test.
 */
final class TestableCheckoutController extends CheckoutController {
	/** @var string the body the next upload will read */
	public string $staged = '';

	/** @var array<string, string> parameters the router put in the URL */
	public array $route = [];

	/** @return resource a readable stream over the staged body */
	protected function inputStream() {
		$handle = fopen('php://memory', 'w+');
		fwrite($handle, $this->staged);
		rewind($handle);
		return $handle;
	}

	/** The token as the URL carried it; a body could never reach this. */
	protected function routeToken(): ?string {
		return $this->route['token'] ?? null;
	}
}

/**
 * The two checkout routes. The token is the credential, so what matters here is the order of the checks:
 * a token is spent before anything else is trusted, the policy is re-read on every request, and a file
 * that changed since the checkout is refused before any backup is taken.
 */
final class CheckoutControllerTest extends TestCase {
	private const FILE = '/alice/files/Documentos/ata.md';
	private const TOKEN = 'ncmcp_co_u_ABCdefghijklmnopqrstuvwxyz0123456789ABCDEFG';
	private const UPLOAD_LIMIT = 64;

	private FakeTree $tree;
	/** files_lock behind ILockManager, without any lock until a test puts one. */
	private FakeLockManager $locks;
	private InMemoryCheckoutTokenStore $store;
	private InMemoryConfig $config;
	private TestableCheckoutController $controller;
	/** The real issuer over the same store, whose links carry the seal of the file. */
	private CheckoutService $service;
	/** @var array<string, string> headers the fake request answers */
	private array $headers = ['Content-Type' => 'application/octet-stream', 'Content-Length' => '12'];
	private GrantPolicy $policy;
	private IAppManager $apps;
	private IUserManager $users;
	private IUserSession $session;
	private ITimeFactory $time;
	private ITempManager $temp;
	private TokenHasher $hasher;
	private string $body = 'conteúdo novo';
	/** What the account of alice answers to isEnabled(): an administrator can switch it off after the link was issued. */
	private bool $aliceEnabled = true;
	private bool $aliceExists = true;
	/** Temporary files the controller asked for, i.e. bodies it copied to disk. */
	private int $tempFiles = 0;
	/** @var bool|null what the Guests restrictions answer for the owner; null builds the controller without them */
	private ?bool $guestAllowed = null;
	/** @var list<string> owners the Guests restrictions were applied to, with the folder state at that moment */
	private array $guestCalls = [];

	/** Stages the request body the controller will stream into its temporary file. */
	private function stage(string $body): void {
		$this->body = $body;
		$this->controller->staged = $body;
		$this->headers['Content-Length'] = (string)strlen($body);
	}

	private InMemoryConfig $policyData;
	private \OCP\IConfig $policyConfig;

	protected function setUp(): void {
		$this->tree = new FakeTree($this);
		$this->tree->addFile(self::FILE, '# Ata', 'text/markdown');
		$this->locks = new FakeLockManager();
		$this->store = new InMemoryCheckoutTokenStore();
		$this->config = new InMemoryConfig();
		$this->policyData = new InMemoryConfig();
		$this->policyConfig = $this->policyData->mock($this);
		$this->policy = \OCA\Mcp\Tests\Unit\InMemoryConfig::policy($this->policyConfig, new \OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore());
		$this->policy->setGlobalEnabled(true);
		$this->policy->setEligible('alice', true);
		$this->policy->setConnected('alice', true);
		$this->policy->setGrant('alice', 'files', 'edit', true);

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $uid === 'alice'
			? $this->tree->rootFolder()
			: throw new \LogicException('other user'));
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn(null);
		$this->temp = $this->createMock(ITempManager::class);
		$this->temp->method('getTemporaryFile')->willReturnCallback(function () {
			$this->tempFiles++;
			return tempnam(sys_get_temp_dir(), 'mcp');
		});
		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('getTime')->willReturn(1790000000);
		// Alice's timezone stamps the backup copy, exactly as in the Files tool tests; the small upload
		// limit keeps the 413 boundary testable.
		$this->config->user['alice']['core']['timezone'] = 'America/Sao_Paulo';
		$this->config->app['mcp'][CheckoutService::MAX_BYTES_KEY] = (string)self::UPLOAD_LIMIT;
		$config = $this->config->mock($this);
		$this->hasher = new TokenHasher($config);
		$this->apps = $this->createMock(IAppManager::class);
		$this->apps->method('isEnabledForUser')->willReturn(true);
		$this->users = $this->createMock(IUserManager::class);
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$alice->method('isEnabled')->willReturnCallback(fn (): bool => $this->aliceEnabled);
		$this->users->method('get')->willReturnCallback(fn (string $uid) => $uid === 'alice' && $this->aliceExists ? $alice : null);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(fn (string $route, array $args = []) => '/apps/mcp/' . ($args['token'] ?? ''));
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$backup = new FileBackup($this->apps, $this->users, $this->time, $config);

		$controller = $this->build($root, $session ?? $this->session, $config, $urls, $backup, $access);
		$controller->route = ['token' => self::TOKEN];
		$this->controller = $controller;
	}

	/**
	 * @param \OCP\Files\IRootFolder $root the user's folder
	 * @param IUserSession $session the logged-in user, if any
	 * @param IConfig $config instance config, carrying the upload limit
	 * @param IURLGenerator $urls route builder for the two links
	 * @param FileBackup $backup the backup preparation
	 * @param NodeAccessInfo $access ownership description
	 * @return TestableCheckoutController the controller under test
	 */
	private function build($root, $session, $config, $urls, FileBackup $backup, NodeAccessInfo $access, ?UserL10n $l10n = null): TestableCheckoutController {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(fn (string $name): string => $this->headers[$name] ?? '');
		$request->method('getMethod')->willReturn('PUT');
		$this->service = new CheckoutService($urls, $config, $this->time, $this->hasher, $this->store, $this->apps, $this->users);
		return new TestableCheckoutController('mcp', $request, CheckoutFlowFixture::build($root, $session,
			$this->temp, $this->time, $this->policy, $this->store, $this->hasher,
			$this->service, $backup,
			new SharedWriteGuard($access), $access, $this->createMock(LoggerInterface::class), $this->tree->unchangedWrite(),
			$l10n, $this->users, locks: $this->locks->service($this), guests: $this->guests(), fileTypes: \OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture::off($this)));
	}

	/** @return \OCA\Mcp\Access\Guests\GuestRestrictions|null a double answering {@see self::$guestAllowed}, recording when it ran */
	private function guests(): ?\OCA\Mcp\Access\Guests\GuestRestrictions {
		$guests = $this->createMock(\OCA\Mcp\Access\Guests\GuestRestrictions::class);
		$guests->method('applyToOwner')->willReturnCallback(function (IUser $owner): bool {
			$this->guestCalls[] = $owner->getUID() . ($this->tree->opened === [] && $this->tree->ops === [] ? ' before any file' : ' after a file');
			return $this->guestAllowed ?? true;
		});
		return $guests;
	}

	/** Stores an upload token for the file, standing for a checkout the agent already made. */
	private function issue(string $kind = CheckoutToken::KIND_UPLOAD, string $scope = 'personal', bool $confirmed = false, ?string $path = null): void {
		$path ??= '/Documentos/ata.md';
		$this->store->insert([
			'token_hash' => $this->hasher->hash(self::TOKEN),
			'kind' => $kind,
			'user_id' => 'alice',
			// A path that no longer resolves for this user keeps whatever id it had, so the row is
			// still a realistic leftover and the controller has to refuse it on the node, not on the id.
			'file_id' => (int)($this->tree->nodes['/alice/files' . $path]['id'] ?? 0),
			'path' => $path,
			'etag' => (string)($this->tree->nodes['/alice/files' . $path]['etag'] ?? 'e0'),
			'scope' => $scope,
			'shared_confirmed' => $confirmed ? 1 : 0,
			'created_at' => 1790000000,
			'expires_at' => 1790000000 + 900,
		], 1790000000);
	}

	/**
	 * @param \OCP\AppFramework\Http\Response $response response to read
	 * @return array<string, string> its headers, read without the server container OCP needs
	 */
	private function headers(\OCP\AppFramework\Http\Response $response): array {
		$property = new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers');
		return $property->getValue($response);
	}

	/** @return int the HTTP status of a response */
	private function code(\OCP\AppFramework\Http\Response $response): int {
		return $response->getStatus();
	}

	private function payload(\OCP\AppFramework\Http\Response $response): array {
		$this->assertInstanceOf(\OCP\AppFramework\Http\DataDisplayResponse::class, $response);
		return json_decode((string)$response->render(), true, 512, JSON_THROW_ON_ERROR);
	}

	/** Presents a token the store has never seen, by putting it in the route. */
	private function unknown(): \OCP\AppFramework\Http\Response {
		$this->controller->route = ['token' => 'ncmcp_co_u_desconhecido'];
		return $this->controller->upload();
	}

	public function testTheRoutesArePublicAndWithoutCsrfBecauseTheTokenIsTheCredential(): void {
		foreach (['download', 'upload', 'uploadPost'] as $method) {
			$attributes = (new \ReflectionMethod(CheckoutController::class, $method))->getAttributes();
			$names = array_map(static fn (\ReflectionAttribute $a) => $a->getName(), $attributes);
			$this->assertContains(PublicPage::class, $names, $method);
			$this->assertContains(NoCSRFRequired::class, $names, $method);
		}
	}

	public function testHappyPathBacksUpThenWritesAndReturnsTheReceipt(): void {
		$this->issue();
		$response = $this->controller->upload();
		$this->assertSame(200, $this->code($response));
		$out = $this->payload($response);
		$this->assertSame(['path', 'size', 'etag', 'access', 'backup'], array_keys($out));
		$this->assertSame('/Documentos/ata.md', $out['path']);
		$this->assertSame('# Ata', $this->tree->nodes['/alice/files' . $out['backup']]['content']);
		$this->assertSame(['mkdir /alice/files/MCP backups', 'mkdir /alice/files/MCP backups/Documentos',
			'create /alice/files' . $out['backup'], 'write /alice/files' . $out['backup'],
			'write /alice/files/Documentos/ata.md'], $this->tree->ops);
	}

	/** curl -T may omit Content-Type or use the actual file MIME type. */
	public function testRawUploadAcceptsMissingAndFileContentTypes(): void {
		foreach (['', 'text/plain', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/octet-stream'] as $type) {
			$this->refresh();
			$this->store->rows = [];
			$this->issue();
			$this->stage('raw file bytes');
			$this->headers['Content-Type'] = $type;
			$this->assertSame(200, $this->code($this->controller->upload()), $type);
			$this->assertSame('raw file bytes', $this->tree->nodes['/alice/files/Documentos/ata.md']['content']);
		}
	}

	public function testAnUnknownTokenIsRefused(): void {
		$this->assertSame(404, $this->code($this->unknown()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testADownloadTokenIsNotAcceptedOnTheUploadRoute(): void {
		$this->store->rows = [];
		$this->issue(CheckoutToken::KIND_DOWNLOAD);
		$this->assertSame(404, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testATokenIsSpentOnFirstUseAndRefusedAfterwards(): void {
		$this->issue();
		$this->assertSame(200, $this->code($this->controller->upload()));
		$this->tree->ops = [];
		$this->assertSame(410, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testAnExpiredTokenIsRefusedAndWritesNothing(): void {
		$this->issue();
		$this->store->rows[array_key_first($this->store->rows)]['expires_at'] = 1789999999;
		$this->assertSame(410, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testAFileThatChangedSinceTheCheckoutIsAConflictWithoutABackup(): void {
		$this->issue();
		$this->store->moveEtag('e-outro');
		$this->assertSame(409, $this->code($this->controller->upload()));
		$this->assertSame('# Ata', $this->tree->nodes[self::FILE]['content']);
		$this->assertSame([], $this->tree->ops);
	}

	/**
	 * T11: an issued link reads the policy of its owner again on use, groups included. A grant held only through a
	 * group of indeterminate policy is unknown: 503, nothing written, and the link is not spent.
	 */
	public function testAGroupGrantFollowsTheLinkAndAnUnknownOneAnswers503WithoutSpendingIt(): void {
		unset($this->policyData->user['alice']['mcp']['grant_files_edit']);
		$this->policyData->groupBackends = [new \OCA\Mcp\Tests\Unit\ArrayGroupBackend(static fn (): array => ['team' => ['alice']])];
		InMemoryConfig::groupPolicy($this->policyConfig, 'team', ['files' => ['edit']], 'needs_confirm');
		$this->issue();
		$this->assertSame(503, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
		InMemoryConfig::groupPolicy($this->policyConfig, 'team', ['files' => ['edit']]);
		$this->assertSame(200, $this->code($this->controller->upload()), 'the same link, now granted by the group');
	}

	public function testRevokingTheGrantBetweenCheckoutAndUploadBlocksIt(): void {
		$this->issue();
		$this->policy->setGrant('alice', 'files', 'edit', false);
		$this->assertSame(403, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testTurningTheServiceOffBetweenCheckoutAndUploadBlocksIt(): void {
		$this->issue();
		$this->policy->setGlobalEnabled(false);
		$this->assertSame(403, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testLosingEligibilityBlocksTheUpload(): void {
		$this->issue();
		$this->policy->setEligible('alice', false);
		$this->assertSame(403, $this->code($this->controller->upload()));
	}

	public function testDisconnectingBlocksTheUpload(): void {
		$this->issue();
		$this->policy->setConnected('alice', false);
		$this->assertSame(403, $this->code($this->controller->upload()));
	}

	/**
	 * P16: a disabled account keeps whatever link it was issued, unless the controller asks the account. The
	 * refusal is the same as for a revoked grant (it does not say why), and it must not spend the link.
	 */
	public function testADisabledAccountCannotUploadWithAnEarlierLink(): void {
		$this->issue();
		$this->aliceEnabled = false;

		$response = $this->controller->upload();

		$this->assertSame(403, $this->code($response));
		$this->assertSame([], $this->tree->ops, 'nothing was backed up or written');
		$this->assertSame('# Ata', $this->tree->nodes[self::FILE]['content']);
		$this->assertNotContains('consume', $this->store->ops, 'the link was not spent');
		$this->assertSame(0, $this->tempFiles, 'the body was not even read');
	}

	public function testTheSameRefusalComesViaThePostAlias(): void {
		$this->issue();
		$this->aliceEnabled = false;

		$this->assertSame(403, $this->code($this->controller->uploadPost()));
		$this->assertSame([], $this->tree->ops);
	}

	/**
	 * A link carries no session, so Guests never restricted its owner: a guest whom Guests no longer lets reach this app
	 * (removed from the guest's app list after the link was issued) is refused before any file is resolved, opened or
	 * written, the link unspent, with the answer of an unknown link.
	 */
	public function testAGuestOwnerGuestsRefusesCannotUseAnEarlierLink(): void {
		$this->guestAllowed = false;
		$this->setUp();
		$this->issue(CheckoutToken::KIND_DOWNLOAD);
		$download = $this->controller->download();
		$this->store->rows = [];
		$this->issue();
		$upload = $this->controller->upload();

		foreach (['download' => $download, 'upload' => $upload] as $route => $response) {
			$this->assertSame(404, $this->code($response), $route);
			$this->assertSame(CheckoutMessages::tokenInvalid(), $response->render(), "$route: the answer of an unknown link");
		}
		$this->assertSame(['alice before any file', 'alice before any file'], $this->guestCalls);
		$this->assertSame([], $this->tree->ops, 'nothing was backed up or written');
		$this->assertNotContains(self::FILE, $this->tree->opened);
		$this->assertSame('# Ata', $this->tree->nodes[self::FILE]['content']);
		$this->assertNotContains('consume', $this->store->ops, 'the links were not spent');
	}

	/** The same owner with Guests letting them through, or a user who is no guest: the link works as before. */
	public function testAnOwnerGuestsLetsThroughUsesTheLinkAsBefore(): void {
		$this->guestAllowed = true;
		$this->setUp();
		$this->issue();
		$this->assertSame(200, $this->code($this->controller->upload()));
		$this->assertSame(['alice before any file'], $this->guestCalls);
	}

	public function testADisabledAccountCannotDownloadWithAnEarlierLink(): void {
		$this->issue(CheckoutToken::KIND_DOWNLOAD);
		$this->aliceEnabled = false;

		$response = $this->controller->download();

		$this->assertSame(403, $this->code($response));
		$this->assertNotContains('consume', $this->store->ops);
	}

	public function testAnAccountThatWasRemovedIsRefusedTheSameWay(): void {
		$this->issue();
		$this->aliceExists = false;

		$this->assertSame(403, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
		$this->assertNotContains('consume', $this->store->ops);
	}

	/** The agent learns that the link is no longer valid, not that the administrator switched the account off. */
	public function testTheRefusalOfADisabledAccountIsTheOneOfARevokedGrant(): void {
		$this->issue();
		$this->policy->setGrant('alice', 'files', 'edit', false);
		$revoked = $this->controller->upload();
		$this->policy->setGrant('alice', 'files', 'edit', true);
		$this->aliceEnabled = false;
		$disabled = $this->controller->upload();

		$this->assertSame($revoked->getStatus(), $disabled->getStatus());
		$this->assertSame((string)$revoked->render(), (string)$disabled->render());
	}

	/** The account coming back is the proof that the refusal did not burn the link. */
	public function testTheLinkWorksAgainOnceTheAccountIsEnabled(): void {
		$this->issue();
		$this->stage('conteúdo novo');
		$this->aliceEnabled = false;
		$this->assertSame(403, $this->code($this->controller->upload()));
		$this->aliceEnabled = true;

		$this->assertSame(200, $this->code($this->controller->upload()));
		$this->assertSame('conteúdo novo', $this->tree->nodes[self::FILE]['content']);
	}

	public function testALinkOfAnotherUserIsRefusedEvenWithThatUsersSession(): void {
		$this->issue();
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($bob);
		$this->refresh();
		$this->assertSame(404, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testAPathOutsideTheTokenOwnersFolderIsRefused(): void {
		// The file exists for someone else, so it does not resolve in alice's view of her own folder.
		$this->tree->addFile('/bob/files/Documentos/alheio.md', 'alheio', 'text/markdown');
		$this->issue(CheckoutToken::KIND_UPLOAD, 'personal', false, '/Documentos/alheio.md');
		$this->assertSame(404, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testAFileWhoseIdChangedIsRefused(): void {
		$this->issue();
		$this->store->rows[array_key_first($this->store->rows)]['file_id'] = 999999;
		$this->assertSame(404, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testAFileNextcloudWillNotUpdateIsRefused(): void {
		$this->issue();
		$this->tree->nodes[self::FILE]['updateable'] = false;
		$this->assertSame(403, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testABodyOverTheLimitIsRefusedAndTheTokenIsAlreadySpent(): void {
		$this->issue();
		$this->stage(str_repeat('x', self::UPLOAD_LIMIT + 1));
		$this->assertSame(413, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	/** A body exactly at the limit is accepted, so the check is inclusive. */
	public function testABodyExactlyAtTheLimitIsAccepted(): void {
		$this->issue();
		$this->stage(str_repeat('x', self::UPLOAD_LIMIT));
		$this->assertSame(200, $this->code($this->controller->upload()));
		$this->assertSame(self::UPLOAD_LIMIT, strlen($this->tree->nodes[self::FILE]['content']));
	}

	/** Without versioning the upload is refused, exactly as files_edit is. */
	public function testUploadIsBlockedWhenVersioningIsOff(): void {
		$this->issue();
		$this->apps = $this->createMock(IAppManager::class);
		$this->apps->method('isEnabledForUser')->willReturn(false);
		$this->refresh();
		$this->assertSame(400, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
	}

	public function testTheTokenIsSpentBeforeAnythingElseIsChecked(): void {
		$this->issue();
		$this->controller->upload();
		$this->assertSame(['insert', 'find', 'consume'], array_slice($this->store->ops, 0, 3));
	}

	/** A shared file whose checkout was never confirmed must come back as a confirmation, not a write. */
	public function testASharedFileWithoutConfirmationAsksAgainWithoutWriting(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', 'plano', 'text/markdown', ['scope' => 'shared']);
		$this->issue(CheckoutToken::KIND_UPLOAD, 'personal', false, '/Compartilhado/plano.md');
		$response = $this->controller->upload();
		// Not a 2xx: the link is spent, so "try again" would be a 410. The status has to say so.
		$this->assertSame(409, $this->code($response));
		$out = $this->payload($response);
		$this->assertTrue($out['requiresConfirmation']);
		$this->assertSame('shared', $out['scope']);
		$this->assertSame('/Compartilhado/plano.md', $out['resource']);
		$this->assertSame('plano', $this->tree->nodes['/alice/files/Compartilhado/plano.md']['content']);
		$this->assertSame([], $this->tree->ops);
	}

	/**
	 * The token is spent before the guards run, so the message cannot tell the agent to repeat the call:
	 * it has to ask for a new checkout. Wording and status are asserted together, because a 200 with this
	 * text is exactly the bug the review found.
	 */
	public function testTheConfirmationAsksForANewCheckoutBecauseTheLinkIsSpent(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', 'plano', 'text/markdown', ['scope' => 'shared']);
		$this->issue(CheckoutToken::KIND_UPLOAD, 'personal', false, '/Compartilhado/plano.md');
		$message = $this->payload($this->controller->upload())['message'];
		$this->assertStringContainsString('files_checkout', $message);
		$this->assertStringContainsString('confirm_shared: true', $message);
		$this->assertStringNotContainsString('repeat the call', $message);
		$this->assertSame(410, $this->code($this->controller->upload()), 'o link já foi gasto');
	}

	/** Same for the conflict: the file moved on, so the agent rereads and checks out again. */
	public function testTheConflictSaysToCheckOutAgainInsteadOfRetryingTheLink(): void {
		$this->issue();
		$this->store->moveEtag('e-outro');
		$response = $this->controller->upload();
		$this->assertSame(409, $this->code($response));
		$this->assertStringContainsString('files_checkout', (string)$response->render());
		$this->assertStringNotContainsString('etag', (string)$response->render());
	}

	public function testAConfirmedSharedCheckoutWrites(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', 'plano', 'text/markdown', ['scope' => 'shared']);
		$this->issue(CheckoutToken::KIND_UPLOAD, 'shared', true, '/Compartilhado/plano.md');
		$response = $this->controller->upload();
		$this->assertSame(200, $this->code($response));
		$this->assertContains('write /alice/files/Compartilhado/plano.md', $this->tree->ops);
	}

	public function testChangedDownloadEtagRefusesWithoutSpendingOrOpeningTheFile(): void {
		$this->store->rows = [];
		$this->issue(CheckoutToken::KIND_DOWNLOAD);
		$this->tree->nodes[self::FILE]['etag'] = 'changed';
		$response = $this->controller->download();
		$this->assertSame(409, $this->code($response));
		$this->assertNotContains(self::FILE, $this->tree->opened);
		$this->assertNotContains('consume', $this->store->ops);
		$row = reset($this->store->rows);
		$this->assertNull($row['used_at']);
	}

	public function testDownloadStreamsTheFileAndSpendsItsToken(): void {
		$this->store->rows = [];
		$this->issue(CheckoutToken::KIND_DOWNLOAD);
		$response = $this->controller->download();
		$this->assertSame(200, $this->code($response));
		$headers = $this->headers($response);
		$this->assertSame('text/markdown', $headers['Content-Type']);
		$this->assertStringContainsString('attachment; filename="ata.md"', $headers['Content-Disposition']);
		$this->assertSame('no-store', $headers['Cache-Control']);
		$this->assertSame(410, $this->code($this->controller->download()));
	}

	/**
	 * The token must never be a method argument: Request::decodeContent() merges a JSON or urlencoded body
	 * into the same parameter array (lib/private/AppFramework/Http/Request.php:388-425), so an argument
	 * would let a body choose which file it writes.
	 */
	public function testNeitherRouteTakesTheTokenAsAnArgument(): void {
		foreach (['download', 'upload', 'uploadPost'] as $method) {
			$this->assertSame([], (new \ReflectionMethod(CheckoutController::class, $method))->getParameters(),
				"$method() must read the token from the route, not from a parameter");
		}
		$source = (string)file_get_contents((string)(new \ReflectionClass(CheckoutController::class))->getFileName());
		$this->assertStringContainsString("urlParams['token']", $source, 'the token has to come from urlParams');
		$this->assertStringNotContainsString('getParam(', $source, 'getParam() also reads the decoded body');
	}

	/** A body that is not raw bytes is refused before anything is spent, written or read. */
	public function testAMultipartBodyIsRefusedWithoutSpendingTheToken(): void {
		$this->issue();
		$this->stage('qualquer coisa');
		$this->headers['Content-Type'] = 'multipart/form-data; boundary=x';
		$response = $this->controller->upload();
		$this->assertSame(400, $this->code($response));
		$this->assertSame(CheckoutMessages::uploadMultipart(), (string)$response->render());
		$this->assertSame([], $this->tree->ops);
		$this->assertNotContains('consume', $this->store->ops, 'o link tem que continuar valendo');
	}

	/** JSON and form MIME types are also file bytes, never decoded parameters. */
	public function testAnInterpretedContentTypeIsWrittenAsRawBytes(): void {
		foreach (['application/json', 'application/x-www-form-urlencoded'] as $type) {
			$this->refresh();
			$this->store->rows = [];
			$this->issue();
			$this->stage('{"token":"outro"}');
			$this->headers['Content-Type'] = $type;
			$response = $this->controller->upload();
			$this->assertSame(200, $this->code($response), $type);
			$this->assertSame('{"token":"outro"}', $this->tree->nodes['/alice/files/Documentos/ata.md']['content']);
			$this->assertContains('consume', $this->store->ops);
		}
	}

	/** A JSON body cannot redirect the write: the token comes from the route whatever the body says. */
	public function testAJsonBodyCannotChooseTheToken(): void {
		$this->issue();
		$this->stage('{"token":"ncmcp_co_u_atacante","path":"/Documentos/outro.md"}');
		$this->headers['Content-Type'] = 'application/json';
		$this->assertSame(200, $this->code($this->controller->upload()));
		$this->assertSame('{"token":"ncmcp_co_u_atacante","path":"/Documentos/outro.md"}',
			$this->tree->nodes['/alice/files/Documentos/ata.md']['content']);
		$this->assertArrayNotHasKey('/alice/files/Documentos/outro.md', $this->tree->nodes);
	}

	/** An empty body is refused without writing and without spending the link. */
	public function testAnEmptyBodyIsRefusedWithoutSpendingTheToken(): void {
		$this->issue();
		$this->stage('');
		$response = $this->controller->upload();
		$this->assertSame(400, $this->code($response));
		$this->assertSame(CheckoutMessages::uploadEmpty(), (string)$response->render());
		$this->assertSame([], $this->tree->ops);
		$this->assertNotContains('consume', $this->store->ops, 'o link tem que continuar valendo');
	}

	/** A declared length over the limit is caught before the body is even copied. */
	public function testADeclaredLengthOverTheLimitIsRefusedWithoutSpendingTheToken(): void {
		$this->issue();
		$this->headers['Content-Length'] = (string)(self::UPLOAD_LIMIT + 1);
		$this->controller->staged = str_repeat('x', self::UPLOAD_LIMIT + 1);
		$this->assertSame(413, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
		$this->assertNotContains('consume', $this->store->ops, 'o link tem que continuar valendo');
	}

	/** A session belonging to somebody else is refused before the token is spent, so the rightful owner can still use it. */
	public function testAnotherUsersSessionDoesNotSpendTheToken(): void {
		$this->issue();
		$this->controller->route = ['token' => self::TOKEN];
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($bob);
		$this->refresh();
		$this->assertSame(404, $this->code($this->controller->upload()));
		$this->assertSame([], $this->tree->ops);
		$this->assertNotContains('consume', $this->store->ops, 'outro usuário não pode gastar o token');
	}

	/** Every rejection that leaves the token usable is one the agent can fix without a new checkout. */
	public function testTheRejectionsThatKeepTheLinkAreExactlyTheOnesBeforeTheGuard(): void {
		$this->issue();
		foreach ([
			'multipart body' => ['Content-Type' => 'multipart/form-data; boundary=x'],
			'corpo vazio' => ['Content-Length' => '0'],
			'acima do limite' => ['Content-Length' => (string)(self::UPLOAD_LIMIT + 1)],
		] as $label => $headers) {
			$this->refresh();
			$this->store->rows = [];
			$this->store->ops = [];
			$this->issue();
			$this->controller->staged = str_repeat('x', self::UPLOAD_LIMIT + 1);
			$this->headers = array_merge(['Content-Type' => 'application/octet-stream', 'Content-Length' => '12'], $headers);
			$this->assertGreaterThanOrEqual(400, $this->code($this->controller->upload()), $label);
			$this->assertNotContains('consume', $this->store->ops, "$label não pode gastar o token");
			$this->assertSame([], $this->tree->ops, $label);
			// All three are refused on the body itself, before the token is even looked up.
			$this->assertSame(['insert'], $this->store->ops, $label);
		}
	}

	/**
	 * A body longer than it declared is not kept, and what was not kept is never written: the file stays as it was,
	 * nothing is backed up and the link still works for a correct request.
	 */
	public function testABodyThatCouldNotBeKeptIsNeverWritten(): void {
		$this->issue();
		$this->controller->staged = str_repeat('x', self::UPLOAD_LIMIT + 1);
		$this->headers['Content-Length'] = '12';
		$this->assertSame(413, $this->code($this->controller->upload()));
		$this->assertSame('# Ata', $this->tree->nodes[self::FILE]['content']);
		$this->assertSame([], $this->tree->ops);
		$this->assertNotContains('consume', $this->store->ops, 'o link tem que continuar valendo');
	}

	/**
	 * The upload route is public: a request without a valid link (unknown, of another kind, spent, expired or of
	 * another user's session) is refused before its body is copied to disk, so it cannot fill the temporary folder.
	 */
	public function testNoBodyIsStoredBeforeTheLinkIsKnownToBeValid(): void {
		$this->assertSame(404, $this->code($this->unknown()), 'unknown');
		$this->controller->route = ['token' => self::TOKEN];
		$this->issue(CheckoutToken::KIND_DOWNLOAD);
		$this->assertSame(404, $this->code($this->controller->upload()), 'download link');
		foreach (['used_at' => 1789999999, 'expires_at' => 1789999999] as $column => $value) {
			$this->store->rows = [];
			$this->issue();
			$this->store->rows[array_key_first($this->store->rows)][$column] = $value;
			$this->assertSame(410, $this->code($this->controller->upload()), $column);
		}
		$this->assertSame(0, $this->tempFiles);
		$this->assertSame([], $this->tree->ops);
	}

	/** A failed write names the copy, so the user knows where the original still is. */
	public function testAFailedWriteNamesTheBackupCopy(): void {
		$this->issue();
		$this->tree->failWrite = true;
		$response = $this->controller->upload();
		$this->assertSame(500, $this->code($response));
		$this->assertStringContainsString('/MCP backups/Documentos/ata.md.', (string)$response->render());
	}

	/** A file open in an editor when the upload arrives: 423, nothing written, and the link still usable afterwards. */
	public function testAnUploadOfAFileOpenInAnEditorIsALockedRefusalThatKeepsTheLink(): void {
		$this->issue();
		$this->locks->put(new FakeLock($this->tree->nodes[self::FILE]['id'], ILock::TYPE_APP, 'text'));
		$response = $this->controller->upload();
		$this->assertSame(423, $this->code($response));
		$this->assertStringStartsWith('The file “/Documentos/ata.md” is locked by Text', (string)$response->render());
		$this->assertSame([], $this->tree->ops);
		$this->assertNotContains('consume', $this->store->ops);
		$this->assertSame([], $this->locks->forbidden);
	}

	/** The capability route runs without the user's session, where files_lock refuses even the user's own manual lock. */
	public function testTheOwnManualLockIsRefusedOnTheLinkWithoutSession(): void {
		$this->issue();
		$this->locks->put(new FakeLock($this->tree->nodes[self::FILE]['id'], ILock::TYPE_USER, 'alice'));
		$response = $this->controller->upload();
		$this->assertSame(423, $this->code($response));
		$this->assertStringContainsString('You locked this file yourself.', (string)$response->render());
		$this->assertNotContains('consume', $this->store->ops);
	}

	public function testTheOwnManualLockLetsTheUploadThroughWithTheUsersSession(): void {
		$this->issue();
		$this->locks->put(new FakeLock($this->tree->nodes[self::FILE]['id'], ILock::TYPE_USER, 'alice'));
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($alice);
		$this->refresh();
		$this->assertSame(200, $this->code($this->controller->upload()));
	}

	/** A lock that appears after the link was spent: 423 instead of 500, the backup named, and a new checkout asked for. */
	public function testALockAfterTheLinkWasSpentIsALockedRefusalThatAsksForANewCheckout(): void {
		$this->issue();
		$this->tree->writeFailure = FakeLockManager::refusal(new FakeLock($this->tree->nodes[self::FILE]['id'], ILock::TYPE_APP, 'richdocuments'));
		$response = $this->controller->upload();
		$text = (string)$response->render();
		$this->assertSame(423, $this->code($response));
		$this->assertStringContainsString('is locked, and Nextcloud does not say by whom.', $text);
		$this->assertStringContainsString('The original is kept in /MCP backups/Documentos/ata.md.', $text);
		$this->assertStringEndsWith('This upload link has already been used: once the lock ends, run a new files_checkout.', $text);
		$this->assertSame('# Ata', $this->tree->nodes[self::FILE]['content']);
	}

	public function testALockedBackupFolderIsALockedRefusalOfTheUpload(): void {
		$this->issue();
		$this->tree->backupWriteFailure = new \OCP\Lock\ManuallyLockedException('/alice/files/MCP backups/x', null, 'files_lock/b', 'pedro', -1);
		$response = $this->controller->upload();
		$this->assertSame(423, $this->code($response));
		$this->assertStringContainsString(\OCA\Mcp\Modules\Files\Presentation\FilesMessages::backupFailed(), (string)$response->render());
		$this->assertSame('# Ata', $this->tree->nodes[self::FILE]['content']);
	}

	/** The download offers the RFC 6266 form so a name with spaces survives. */
	public function testTheDownloadEncodesTheFileNameBothWays(): void {
		$this->tree->addFile('/alice/files/Documentos/ata da reunião.md', '# Ata', 'text/markdown');
		$this->issue(CheckoutToken::KIND_DOWNLOAD, 'personal', false, '/Documentos/ata da reunião.md');
		$this->controller->route = ['token' => self::TOKEN];
		$headers = $this->headers($this->controller->download());
		$this->assertStringContainsString("filename*=UTF-8''ata%20da%20reuni%C3%A3o.md", $headers['Content-Disposition']);
		$this->assertStringNotContainsString('filename="ata da', $headers['Content-Disposition']);
	}

	public function testEarlyRefusalsReachTheClientInTheLanguageOfTheTokenOwner(): void {
		$factory = JsonL10n::wire($this->createMock(\OCP\L10N\IFactory::class), ['alice' => 'pt_BR']);
		$l10n = new UserL10n($factory);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $uid === 'alice'
			? $this->tree->rootFolder()
			: throw new \LogicException('other user'));
		$config = $this->config->mock($this);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(fn (string $route, array $args = []) => '/apps/mcp/' . ($args['token'] ?? ''));
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$controller = $this->build($root, $this->session, $config, $urls,
			new FileBackup($this->apps, $this->users, $this->time, $config), $access, $l10n);
		$controller->route = ['token' => self::TOKEN];

		// 1. Multipart refusal in Portuguese
		$this->issue(CheckoutToken::KIND_UPLOAD);
		$this->headers['Content-Type'] = 'multipart/form-data; boundary=xyz';
		$response = $controller->upload();
		$this->assertSame(400, $this->code($response));
		$this->assertStringContainsString('Envie os bytes do arquivo como corpo bruto (curl -T), não como formulário multipart.', (string)$response->render());

		// 2. Empty body refusal in Portuguese
		$this->controller = $controller;
		$this->headers['Content-Type'] = 'application/octet-stream';
		$this->stage('');
		$response = $controller->upload();
		$this->assertSame(400, $this->code($response));
		$this->assertStringContainsString('O corpo enviado está vazio; nada foi gravado.', (string)$response->render());

		// 3. Revoked grant refusal in Portuguese
		$this->stage('conteudo valido');
		$this->policy->setGrant('alice', 'files', 'edit', false);
		$response = $controller->upload();
		$this->assertSame(403, $this->code($response));
		$this->assertStringContainsString('A conexão com o MCP foi desligada ou o acesso a esta pasta não está mais concedido.', (string)$response->render());

		// 4. Download with revoked grant refusal in Portuguese
		$this->store->rows = [];
		$this->issue(CheckoutToken::KIND_DOWNLOAD);
		$response = $controller->download();
		$this->assertSame(403, $this->code($response));
		$this->assertStringContainsString('A conexão com o MCP foi desligada ou o acesso a esta pasta não está mais concedido.', (string)$response->render());
	}

	public function testAnUploadTokenIsNotAcceptedOnTheDownloadRoute(): void {
		$this->issue(CheckoutToken::KIND_UPLOAD);
		$this->assertSame(404, $this->code($this->controller->download()));
	}

	/** Rebuilds the controller, for the tests that swap a collaborator. */
	private function refresh(): void {
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $uid === 'alice'
			? $this->tree->rootFolder()
			: throw new \LogicException('other user'));
		$config = $this->config->mock($this);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('/apps/mcp/x');
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$controller = $this->build($root, $this->session, $config, $urls,
			new FileBackup($this->apps, $this->users, $this->time, $config), $access);
		$controller->route = ['token' => self::TOKEN];
		$this->controller = $controller;
	}

	/** @return iterable<string, array{string, string}> */
	public static function checkoutVisibilityKinds(): iterable {
		yield 'download' => [CheckoutToken::KIND_DOWNLOAD, 'download'];
		yield 'upload' => [CheckoutToken::KIND_UPLOAD, 'upload'];
	}

	/** @dataProvider checkoutVisibilityKinds */
	public function testV1CheckoutExcludedAndMissingAreByteIdentical(string $kind, string $method): void {
		$tagMapper = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$this->config->app['mcp'][\OCA\Mcp\Access\Visibility\VisibilityGuard::CONFIG_KEY] = json_encode(['999']);
		$tagMapper->method('getTagIdsForObjects')->willReturn([(string)$this->tree->nodes['/alice/files/Documentos/ata.md']['id'] => ['999']]);
		$guard = new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($this->config->mock($this), $tagMapper, $this->tree->filesystemRoot());

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $uid === 'alice'
			? $this->tree->rootFolder()
			: throw new \LogicException('other user'));

		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$backup = new FileBackup($this->apps, $this->users, $this->time, $this->config->mock($this), $guard);

		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(fn (string $name): string => $this->headers[$name] ?? '');
		$request->method('getMethod')->willReturn($method === 'download' ? 'GET' : 'PUT');

		$controller = new TestableCheckoutController('mcp', $request, CheckoutFlowFixture::build($root, $this->session,
			$this->temp, $this->time, $this->policy, $this->store, $this->hasher,
			new CheckoutService($this->createMock(IURLGenerator::class), $this->config->mock($this), $this->time, $this->hasher, $this->store, $this->apps, $this->users),
			$backup, new SharedWriteGuard($access), $access, $this->createMock(LoggerInterface::class), $this->tree->unchangedWrite(),
			null, $this->users, $guard, fileTypes: \OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture::off($this)));
		$controller->route = ['token' => self::TOKEN];

		$controller->staged = 'new content';
		$this->headers['Content-Length'] = '11';
		$this->issue($kind);
		$res = $controller->$method();
		$this->assertSame(404, $this->code($res));
		unset($this->tree->nodes[self::FILE]);
		$guard->clearCache();
		$missing = $controller->$method();
		$this->assertSame($this->code($missing), $this->code($res));
		$this->assertStringContainsString(\OCA\Mcp\Platform\FileAccess\CommonMessages::notFound(), json_encode($res->getData()));
		$this->assertSame(json_encode($missing->getData()), json_encode($res->getData()));
		$this->assertSame([], $this->tree->ops);
	}

	/**
	 * A controller whose Files gate reads $items as alice's Files scope, and knows whose scope applies only from the
	 * policy operation the controller itself opens for the link's owner.
	 *
	 * @param \Closure(): (list<string>|null|false) $items selected folders, null unrestricted, false unreadable
	 */
	private function scopedController(string $method, \Closure $items): TestableCheckoutController {
		$policy = $this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class);
		$policy->method('operationUser')->willReturnCallback(fn (): ?string => $this->policy->operationUser());
		$policy->method('scopeItems')->willReturnCallback(static function () use ($items): ?array {
			$value = $items();
			return $value === false ? throw new \OCA\Mcp\Access\Policy\PolicyUnavailable('Resource scope unavailable') : $value;
		});
		$policy->method('scopeSnapshot')->willReturnCallback(fn () => \OCA\Mcp\Tests\Unit\Access\ResourceScope\FilesScopes::snapshot($this, $items()));
		$tags = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$tags->method('getTagIdsForObjects')->willReturn([]);
		$plain = new \OCA\Mcp\Access\Visibility\VisibilityGuard($this->config->mock($this), $tags, $this->tree->filesystemRoot());
		$guard = new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($this->config->mock($this), $tags, $this->tree->filesystemRoot(), null, null, null,
			new \OCA\Mcp\Access\ResourceScope\FilesScope($policy, $plain, $this->tree->filesystemRoot()));
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $uid === 'alice' ? $this->tree->rootFolder() : throw new \LogicException('other user'));
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(fn (string $name): string => $this->headers[$name] ?? '');
		$request->method('getMethod')->willReturn($method === 'download' ? 'GET' : 'PUT');
		$controller = new TestableCheckoutController('mcp', $request, CheckoutFlowFixture::build($root, $this->session,
			$this->temp, $this->time, $this->policy, $this->store, $this->hasher,
			new CheckoutService($this->createMock(IURLGenerator::class), $this->config->mock($this), $this->time, $this->hasher, $this->store, $this->apps, $this->users),
			new FileBackup($this->apps, $this->users, $this->time, $this->config->mock($this)), new SharedWriteGuard($access), $access,
			$this->createMock(LoggerInterface::class), $this->tree->unchangedWrite(), null, $this->users, $guard, locks: $this->locks->service($this), fileTypes: \OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture::off($this)));
		$controller->route = ['token' => self::TOKEN];
		$controller->staged = 'new content';
		$this->headers['Content-Length'] = '11';
		return $controller;
	}

	/**
	 * S2: a link issued before a Files scope is judged by the scope of its use. Outside the scope it answers exactly
	 * like a missing file (D6); inside it works; an unreadable scope answers 503 without spending the link.
	 *
	 * @dataProvider checkoutVisibilityKinds
	 */
	public function testS2ALinkIssuedBeforeTheScopeFollowsTheScopeOfItsUse(string $kind, string $method): void {
		$items = null;
		$controller = $this->scopedController($method, function () use (&$items): array|null|false {
			return $items;
		});
		$this->issue($kind);
		$items = [(string)$this->tree->addFolder('/alice/files/Projects')];
		$outside = $controller->$method();
		$this->assertSame(404, $this->code($outside));
		$file = $this->tree->nodes[self::FILE];
		unset($this->tree->nodes[self::FILE]);
		$missing = $controller->$method();
		$this->tree->nodes[self::FILE] = $file;
		$this->assertSame(json_encode($missing->getData()), json_encode($outside->getData()), 'outside the scope is byte-identical to missing');
		$this->assertSame([], $this->tree->ops);

		$items = false;
		$unavailable = $controller->$method();
		$this->assertSame(503, $this->code($unavailable));
		$this->assertSame(CheckoutMessages::checkoutUnavailable(), $unavailable->getData());

		$items = [(string)$this->tree->nodes['/alice/files/Documentos']['id']];
		$this->assertSame(200, $this->code($controller->$method()), 'no refusal spent the link');
		$this->assertNull($this->policy->operationUser(), 'the operation of the link is closed afterwards');
	}

	/** An issued link still checks the share before opening a stream. */
	public function testCheckoutDownloadChecksTheCurrentShareAttribute(): void {
		$this->store->rows = [];
		$this->tree->nodes[self::FILE]['scope'] = 'shared';
		$this->tree->nodes[self::FILE]['download'] = true;
		$this->issue(CheckoutToken::KIND_DOWNLOAD, 'shared', true);

		$this->tree->nodes[self::FILE]['download'] = false;
		self::assertSame(404, $this->code($this->controller->download()));
		self::assertNotContains(self::FILE, $this->tree->opened);
		self::assertNotContains('consume', $this->store->ops);

		$this->tree->nodes[self::FILE]['download'] = true;
		self::assertSame(200, $this->code($this->controller->download()));
	}

	/**
	 * Issues the link with the real service and puts it in the route.
	 *
	 * @param int|null $ceiling read ceiling in bytes; null keeps the default, far above the file
	 * @return void
	 */
	private function checkout(?int $ceiling = null): void {
		if ($ceiling !== null) {
			$this->config->app['mcp'][FileReadLimit::MAX_BYTES_KEY] = (string)$ceiling;
		}
		$this->store->rows = [];
		$link = $this->service->issue('alice', $this->tree->node(self::FILE), '/Documentos/ata.md', ['scope' => 'personal'], false)['upload_url'];
		$this->tree->opened = [];
		$this->controller->route = ['token' => basename($link)];
	}

	/** @return array<string, array{int|null, bool}> read ceiling and whether the ETag tells the change */
	public static function changesAfterTheCopy(): array {
		return ['small, same ETag' => [null, false], 'small, new ETag' => [null, true], 'over the ceiling, new ETag' => [4, true]];
	}

	/**
	 * @param int|null $ceiling read ceiling in bytes
	 * @param bool $etag whether the other client's write changed the ETag
	 * @return void another client writes once the copy is there: its bytes stay and the refusal names the copy
	 */
	#[DataProvider('changesAfterTheCopy')]
	public function testAChangeAfterTheCopyIsAConflictAndIsKept(?int $ceiling, bool $etag): void {
		$this->checkout($ceiling);
		$this->tree->beforeWrite = function (string $path) use ($etag): void {
			if ($path === self::FILE) {
				$this->tree->nodes[self::FILE]['content'] = '# Eta';
				$this->tree->nodes[self::FILE]['etag'] .= $etag ? '+' : '';
			}
		};
		$response = $this->controller->upload();
		self::assertSame(409, $this->code($response));
		// Over the ceiling the bytes of the original were never read, so nothing tells that the copy holds them.
		self::assertStringStartsWith(CheckoutMessages::uploadConflict() . ($ceiling === null ? ' The original is kept in' : ' The copy in') . ' /MCP backups/Documentos/ata.md.', (string)$response->render());
		self::assertSame('# Eta', $this->tree->nodes[self::FILE]['content']);
	}

	/** @return void the link knows the bytes it was issued for, so a second write in the same second is a conflict before any copy */
	public function testAChangeThatKeptTheEtagSinceTheCheckoutIsAConflictWithoutACopy(): void {
		$this->checkout();
		$this->tree->nodes[self::FILE]['content'] = '# Eta';
		self::assertSame(409, $this->code($this->controller->upload()));
		self::assertSame(['# Eta', []], [$this->tree->nodes[self::FILE]['content'], $this->tree->ops]);
	}

	/** @return array<string, array{array<string, mixed>, int}> metadata another write of the same second leaves, and the answer */
	public static function metadataOverTheCeiling(): array {
		return ['other size' => [['content' => '# Longer'], 409], 'other time' => [['mtime' => 1789999999], 409], 'nothing changed' => [[], 200]];
	}

	/**
	 * @param array<string, mixed> $change what changed after the checkout, with the ETag kept
	 * @param int $status expected answer
	 * @return void over the ceiling size and time decide, and the file is not read while the server holds its lock
	 */
	#[DataProvider('metadataOverTheCeiling')]
	public function testOverTheCeilingTheMetadataIsCompared(array $change, int $status): void {
		$this->checkout(4);
		$this->tree->nodes[self::FILE] = $change + $this->tree->nodes[self::FILE];
		$opened = null;
		$this->tree->beforeWrite = function (string $path) use (&$opened): void {
			$opened = $path === self::FILE ? count($this->tree->opened) : $opened;
		};
		$this->tree->afterWrite = function (string $path) use (&$opened): void {
			if ($path === self::FILE) {
				self::assertCount($opened, $this->tree->opened, 'nothing was read under the lock');
			}
		};
		self::assertSame($status, $this->code($this->controller->upload()));
	}

	/** @return void below the ceiling the bytes are read again under the lock */
	public function testUpToTheCeilingTheBytesAreReadUnderTheLock(): void {
		$this->checkout(5);
		$this->tree->beforeWrite = function (string $path): void {
			if ($path === self::FILE) {
				$this->tree->opened = [];
			}
		};
		self::assertSame(200, $this->code($this->controller->upload()));
		self::assertContains(self::FILE, $this->tree->opened);
	}

	/** @return array<string, array{int, int}> read ceiling when the link is issued and when it is used, around the 5 bytes of the file */
	public static function ceilingsThatChange(): array {
		return ['lowered below the file' => [20, 4], 'raised above the file' => [4, 20]];
	}

	/**
	 * @param int $issued read ceiling at the checkout
	 * @param int $used read ceiling at the upload
	 * @return void the link keeps the comparison it was issued with, so an untouched file is replaced
	 */
	#[DataProvider('ceilingsThatChange')]
	public function testChangingTheCeilingAfterTheCheckoutKeepsTheLinkValid(int $issued, int $used): void {
		$this->checkout($issued);
		$this->config->app['mcp'][FileReadLimit::MAX_BYTES_KEY] = (string)$used;
		$underLock = 0;
		$this->tree->beforeWrite = function (string $path): void {
			$this->tree->opened = $path === self::FILE ? [] : $this->tree->opened;
		};
		$this->tree->afterWrite = function (string $path) use (&$underLock): void {
			$underLock = $path === self::FILE ? count(array_keys($this->tree->opened, self::FILE, true)) : $underLock;
		};
		self::assertSame(200, $this->code($this->controller->upload()));
		self::assertSame($issued > $used ? 1 : 0, $underLock, 'the bytes are read under the lock only for a link that promised it');
	}

	/** @return void a lowered ceiling does not weaken the comparison: a change that kept ETag, size and time is still told */
	public function testALoweredCeilingStillComparesTheBytes(): void {
		$this->checkout(20);
		$this->config->app['mcp'][FileReadLimit::MAX_BYTES_KEY] = '4';
		$this->tree->nodes[self::FILE]['content'] = '# Eta';
		self::assertSame(409, $this->code($this->controller->upload()));
		self::assertSame(['# Eta', []], [$this->tree->nodes[self::FILE]['content'], $this->tree->ops]);
	}

	/** @return void a link altered in its seal finds no row, and one of an older version, without a seal, still works */
	public function testTheSealIsPartOfTheLinkAndALinkWithoutItStillWorks(): void {
		$this->checkout();
		$token = $this->controller->route['token'];
		$this->controller->route = ['token' => substr($token, 0, -1) . ($token[-1] === 'A' ? 'E' : 'A')];
		self::assertSame(404, $this->code($this->controller->upload()));
		$this->store->rows = [];
		$this->issue();
		$this->controller->route = ['token' => self::TOKEN];
		self::assertSame(200, $this->code($this->controller->upload()));
	}

	/** @return void without native locking the upload is refused before the link is spent */
	public function testWithoutNativeLockingTheUploadIsRefusedAndTheLinkKept(): void {
		$this->checkout();
		$this->tree->fileLocking = false;
		$response = $this->controller->upload();
		self::assertSame([503, EditingMessages::lockingUnavailable()], [$this->code($response), (string)$response->render()]);
		self::assertNotContains('consume', $this->store->ops);
		self::assertSame([], $this->tree->ops);
		$this->tree->fileLocking = true;
		self::assertSame(200, $this->code($this->controller->upload()));
	}

	/** @return void a server that wrote without asking the check never gives a receipt */
	public function testAWriteWithoutTheCheckIsUnconfirmed(): void {
		$this->checkout();
		$this->tree->beforeWrite = function (string $path): void {
			$this->tree->writeSignal = $path !== self::FILE;
		};
		$response = $this->controller->upload();
		self::assertSame(500, $this->code($response));
		self::assertMatchesRegularExpression('#could not be confirmed\..* The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', (string)$response->render());
	}

	/** @return void a write with the same size and ETag between the read and the copy: the copy holds that write, so it is not announced as the original */
	public function testACopyOfAnotherWriteIsNotAnnouncedAsTheOriginal(): void {
		$this->checkout();
		$this->tree->afterOpen = function (string $path): void {
			if ($path === self::FILE) {
				$this->tree->afterOpen = null;
				$this->tree->nodes[self::FILE]['content'] = '# Eta';
			}
		};
		$response = $this->controller->upload();
		self::assertSame(409, $this->code($response));
		self::assertMatchesRegularExpression('#^' . preg_quote(CheckoutMessages::uploadConflict(), '#')
			. ' The copy in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak may not match the original\. Check the versions of the file in Nextcloud#', (string)$response->render());
		self::assertSame('# Eta', $this->tree->nodes[self::FILE]['content']);
	}

	/** @return void over the ceiling a copy altered without changing its size is not told apart, so it is never announced as the original */
	public function testOverTheCeilingTheCopyIsNeverAnnouncedAsTheOriginal(): void {
		$this->checkout(4);
		$this->tree->writeFailure = new \RuntimeException('storage');
		$this->tree->beforeWrite = function (string $path): void {
			foreach (array_keys($this->tree->nodes) as $node) {
				if ($path === self::FILE && str_ends_with($node, '.bak')) {
					$this->tree->nodes[$node]['content'] = '# Eta';
				}
			}
		};
		$response = $this->controller->upload();
		self::assertSame(500, $this->code($response));
		self::assertMatchesRegularExpression('#^Failed to write file\. The copy in /MCP backups/\S+\.bak may not match the original\. Check the versions of the file in Nextcloud#', (string)$response->render());
	}

	/** @return void a file of another size than at the checkout is a conflict without reading any of it */
	public function testAFileOfAnotherSizeIsRefusedWithoutBeingRead(): void {
		$this->checkout();
		$this->tree->nodes[self::FILE]['content'] = str_repeat('x', 4096);
		self::assertSame(409, $this->code($this->controller->upload()));
		self::assertSame([[], [], []], [$this->tree->opened, $this->tree->contentReads, $this->tree->ops]);
	}

	/** @return void a stream longer than the size at the checkout is a conflict, although the size still says the same */
	public function testAStreamLongerThanTheCheckoutIsAConflict(): void {
		$this->checkout();
		$this->tree->nodes[self::FILE] = ['content' => '# Ata and more', 'size' => 5] + $this->tree->nodes[self::FILE];
		self::assertSame(409, $this->code($this->controller->upload()));
		self::assertSame([], $this->tree->ops);
	}

	/** @return void a copy that no longer holds the original stops the upload and is not announced as the original */
	public function testAnInvalidCopyStopsTheUpload(): void {
		$this->checkout();
		$this->tree->beforeWrite = function (string $path): void {
			foreach (array_keys($this->tree->nodes) as $node) {
				if ($path === self::FILE && str_ends_with($node, '.bak')) {
					$this->tree->nodes[$node]['content'] = 'cut';
				}
			}
		};
		$response = $this->controller->upload();
		self::assertSame(400, $this->code($response));
		self::assertStringNotContainsString('The original is kept', (string)$response->render());
		self::assertSame('# Ata', $this->tree->nodes[self::FILE]['content']);
	}

	/** @return void the download attribute of the share rules the reads of the upload on both sides of the ceiling */
	public function testAShareWithoutDownloadStopsTheUploadBeforeTheCopy(): void {
		foreach ([null, 4] as $ceiling) {
			$this->tree->nodes[self::FILE]['download'] = true;
			$this->checkout($ceiling);
			$this->tree->nodes[self::FILE]['scope'] = 'shared';
			foreach ($this->store->rows as &$row) {
				$row['shared_confirmed'] = 1;
			}
			unset($row);
			$this->tree->nodes[self::FILE]['download'] = false;
			$response = $this->controller->upload();
			self::assertSame([400, 'Downloading the contents of this item is not allowed.'], [$this->code($response), (string)$response->render()]);
			self::assertSame([], $this->tree->ops);
			$this->tree->nodes[self::FILE]['scope'] = 'personal';
		}
	}
}
