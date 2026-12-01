<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Guests\ExternalStorageReading;
use OCA\Mcp\Access\Guests\NativeGuests;
use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCA\Mcp\Access\ResourceScope\FilesScope;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Files\Integration\AppDavPlugins;
use OCA\Mcp\Modules\Files\Integration\ProtectionDavListener;
use OCA\Mcp\Modules\Files\Integration\ProtectionDavPlugin;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserSession;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sabre\DAV\INode;
use Sabre\DAV\IProperties;
use Sabre\DAV\PropFind;
use Sabre\DAV\PropPatch;
use Sabre\DAV\PropertyStorage\Backend\PDO as PropertyStoragePdo;
use Sabre\DAV\PropertyStorage\Plugin as PropertyStoragePlugin;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\DAV\SimpleFile;

/**
 * The `mcp-protection` property on the native DAV server, with the verbatim `OCA\DAV\Connector\Sabre\Node` and
 * `SabrePluginAddEvent` of each pin: answered only for a Files node of the signed-in user's own tree while the app is
 * enabled for that user, only when asked for, reserved against `PropertyStorage` fallback (on ineligible nodes,
 * multi-property asks and `allprop`), returning `unknown` lazily without logging when protection resolution fails for an
 * eligible node, read-only against `PROPPATCH`, and never on a public share, another tree or the embedded metadata server.
 */
#[RunTestsInSeparateProcesses]
final class ProtectionDavPluginTest extends TestCase {
	private const CUSTOM_PROPERTY = '{https://example.com/ns}custom';

	private ?string $sessionUid = 'alice';
	private bool $enabled = true;
	private bool $enablementFails = false;
	private bool $containerFails = false;
	private bool $nodeFails = false;
	private string $answer = EffectiveProtection::EXCLUDED;
	private string $currentUid = '';
	private int $built = 0;
	/** @var list<array{string, Node}> users and nodes the protection was asked about */
	private array $asked = [];

	/** @return iterable<string, array{string}> the supported source pins */
	public static function pins(): iterable {
		yield 'NC34 server v34.0.4' => ['34'];
		yield 'NC35 server v35.0.1' => ['35'];
	}

	#[DataProvider('pins')]
	public function testTheOwnFilesOfTheSignedInUserGetTheProtection(string $major): void {
		$this->load($major);
		foreach (['files/alice', 'files/alice/Documents/report.odt'] as $path) {
			$value = $this->ask($path, $this->filesNode(str_replace('files/alice', '/alice/files', $path)));
			$this->assertSame(EffectiveProtection::EXCLUDED, $value, $path);
		}
		$this->answer = EffectiveProtection::REACHABLE;
		$this->assertSame(EffectiveProtection::REACHABLE, $this->ask('files/alice/b.txt', $this->filesNode('/alice/files/b.txt')));
		$this->answer = EffectiveProtection::UNKNOWN;
		$this->assertSame(EffectiveProtection::UNKNOWN, $this->ask('files/alice/a.txt', $this->filesNode('/alice/files/a.txt')));
		$this->assertSame(['alice', 'alice', 'alice', 'alice'], array_column($this->asked, 0));
	}

	/** Adding the plugin builds nothing; a PROPFIND that does not ask for the property computes nothing. */
	#[DataProvider('pins')]
	public function testNothingIsComputedUnlessTheClientAsks(string $major): void {
		$this->load($major);
		$plugin = $this->plugin();
		$propFind = new PropFind('files/alice/a.txt', ['{DAV:}getetag']);
		$plugin->propFind($propFind, $this->filesNode('/alice/files/a.txt'));
		$this->assertSame(0, $this->built);
		$this->assertSame([], $this->asked);
		$this->assertNull($propFind->get(ProtectionDavPlugin::PROPERTY));
	}

	/** @return iterable<string, array{string, string, string, string}> pin, DAV path, node path and session change */
	public static function unanswered(): iterable {
		foreach (self::pins() as $pin => [$major]) {
			yield 'signed out on ' . $pin => [$major, 'files/alice/a.txt', '/alice/files/a.txt', 'signed-out'];
			yield 'empty user id on ' . $pin => [$major, 'files//a.txt', '//files/a.txt', 'empty-uid'];
			yield 'app disabled for the user on ' . $pin => [$major, 'files/alice/a.txt', '/alice/files/a.txt', 'disabled'];
			yield 'enablement unreadable on ' . $pin => [$major, 'files/alice/a.txt', '/alice/files/a.txt', 'enablement-fails'];
			yield 'broken node on ' . $pin => [$major, 'files/alice/a.txt', '/alice/files/a.txt', 'node-fails'];
			yield 'another user tree on ' . $pin => [$major, 'files/bob/a.txt', '/bob/files/a.txt', ''];
			yield 'a prefix of the user id on ' . $pin => [$major, 'files/alice2/a.txt', '/alice2/files/a.txt', ''];
			yield 'a node outside the user files on ' . $pin => [$major, 'files/alice/a.txt', '/bob/files/a.txt', ''];
			// A public link reached with the owner's cookie: the DAV path names the share token, not the user.
			yield 'public share with a user cookie on ' . $pin => [$major, 'files/kX2pQ9rTz8LmN3w/a.txt', '/alice/files/a.txt', ''];
			yield 'versions of the user on ' . $pin => [$major, 'versions/alice/versions/42', '/alice/files/a.txt', ''];
		}
	}

	#[DataProvider('unanswered')]
	public function testOtherRequestsLeaveThePropertyUnanswered(string $major, string $path, string $nodePath, string $session): void {
		$this->load($major);
		match ($session) {
			'signed-out' => $this->sessionUid = null,
			'empty-uid' => $this->sessionUid = '',
			'disabled' => $this->enabled = false,
			'enablement-fails' => $this->enablementFails = true,
			'node-fails' => $this->nodeFails = true,
			default => null,
		};
		$propFind = new PropFind($path, [ProtectionDavPlugin::PROPERTY]);
		$this->plugin()->propFind($propFind, $this->filesNode($nodePath));
		$this->assertNull($propFind->get(ProtectionDavPlugin::PROPERTY));
		$this->assertSame(404, $propFind->getStatus(ProtectionDavPlugin::PROPERTY));
		$this->assertSame(0, $this->built, 'protection is never built when admission fails');
		$this->assertSame([], $this->asked, 'the protection is never asked');
	}

	/**
	 * A failure building or evaluating the protection of an already-eligible node reports `unknown` lazily and without
	 * logging, whereas an eligibility failure leaves the property at 404 without touching the protection factory.
	 */
	#[DataProvider('pins')]
	public function testBrokenProtectionOnAnEligibleNodeAnswersUnknownLazilyWithoutLogging(string $major): void {
		$this->load($major);
		$this->containerFails = true;
		$server = new Server(new SimpleCollection('root'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('log');
		$server->setLogger($logger);
		$this->listener()->handle(new \OCA\DAV\Events\SabrePluginAddEvent($server));
		$node = $this->filesNode('/alice/files/a.txt');

		$other = new PropFind('files/alice/a.txt', ['{DAV:}getetag']);
		$server->emit('propFind', [$other, $node]);
		$this->assertSame(0, $this->built, 'non-asking PROPFIND must stay lazy even with a broken container');

		$asked = new PropFind('files/alice/a.txt', [ProtectionDavPlugin::PROPERTY]);
		$server->emit('propFind', [$asked, $node]);
		$this->assertSame(1, $this->built);
		$this->assertSame(200, $asked->getStatus(ProtectionDavPlugin::PROPERTY));
		$this->assertSame(EffectiveProtection::UNKNOWN, $asked->get(ProtectionDavPlugin::PROPERTY));
	}

	/**
	 * Pre-stored rows in Sabre PropertyStorage (priority 130) must never answer `mcp-protection` when ineligible or on
	 * `allprop`, and must never overwrite a computed answer when another 404 property triggers storage, while unrelated
	 * custom properties in the same storage keep working normally.
	 */
	#[DataProvider('pins')]
	public function testPropertyStorageFallbackIsNeutralizedWithoutAffectingOtherProperties(string $major): void {
		$this->load($major);
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE propertystorage (id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT NOT NULL, name TEXT NOT NULL, valuetype INTEGER, value BLOB, UNIQUE(path, name))');
		$insert = $pdo->prepare('INSERT INTO propertystorage (path, name, valuetype, value) VALUES (?, ?, 1, ?)');
		foreach (['files/alice/a.txt', 'files/bob/b.txt', 'files/kX2pQ9rTz8LmN3w/a.txt', 'comments/files/42'] as $path) {
			$insert->execute([$path, ProtectionDavPlugin::PROPERTY, EffectiveProtection::REACHABLE]);
			$insert->execute([$path, self::CUSTOM_PROPERTY, 'kept']);
		}

		$server = new Server(new SimpleCollection('root'));
		$server->addPlugin(new PropertyStoragePlugin(new PropertyStoragePdo($pdo)));
		$this->listener()->handle(new \OCA\DAV\Events\SabrePluginAddEvent($server));
		$aliceNode = $this->filesNode('/alice/files/a.txt');

		// 1. App disabled + pre-stored value -> 404 for mcp-protection, 200 for custom property.
		$this->enabled = false;
		$disabled = new PropFind('files/alice/a.txt', [ProtectionDavPlugin::PROPERTY, self::CUSTOM_PROPERTY]);
		$server->emit('propFind', [$disabled, $aliceNode]);
		$this->assertSame(404, $disabled->getStatus(ProtectionDavPlugin::PROPERTY));
		$this->assertNull($disabled->get(ProtectionDavPlugin::PROPERTY));
		$this->assertSame(200, $disabled->getStatus(self::CUSTOM_PROPERTY));
		$this->assertSame('kept', $disabled->get(self::CUSTOM_PROPERTY));

		// 2. Signed out, another user, public share path and non-Files node -> 404 for mcp-protection, 200 for custom.
		$this->enabled = true;
		$this->sessionUid = null;
		$signedOut = new PropFind('files/alice/a.txt', [ProtectionDavPlugin::PROPERTY, self::CUSTOM_PROPERTY]);
		$server->emit('propFind', [$signedOut, $aliceNode]);
		$this->assertSame(404, $signedOut->getStatus(ProtectionDavPlugin::PROPERTY));
		$this->assertSame('kept', $signedOut->get(self::CUSTOM_PROPERTY));

		$this->sessionUid = 'alice';
		foreach ([
			['files/bob/b.txt', $this->filesNode('/bob/files/b.txt')],
			['files/kX2pQ9rTz8LmN3w/a.txt', $aliceNode],
			['comments/files/42', new SimpleCollection('42')],
		] as [$path, $node]) {
			$ineligible = new PropFind($path, [ProtectionDavPlugin::PROPERTY, self::CUSTOM_PROPERTY]);
			$server->emit('propFind', [$ineligible, $node]);
			$this->assertSame(404, $ineligible->getStatus(ProtectionDavPlugin::PROPERTY), $path);
			$this->assertSame('kept', $ineligible->get(self::CUSTOM_PROPERTY), $path);
		}
		$this->assertSame(0, $this->built);

		// 3. Eligible node + another 404 property forcing PDO::propFind() -> computed value wins over pre-stored row.
		$this->answer = EffectiveProtection::EXCLUDED;
		$eligible = new PropFind('files/alice/a.txt', [ProtectionDavPlugin::PROPERTY, self::CUSTOM_PROPERTY, '{https://example.com/ns}missing']);
		$server->emit('propFind', [$eligible, $aliceNode]);
		$this->assertSame(200, $eligible->getStatus(ProtectionDavPlugin::PROPERTY));
		$this->assertSame(EffectiveProtection::EXCLUDED, $eligible->get(ProtectionDavPlugin::PROPERTY));
		$this->assertSame('kept', $eligible->get(self::CUSTOM_PROPERTY));

		// 4. allprop must keep custom properties and never leak pre-stored mcp-protection.
		$allProps = new PropFind('files/alice/a.txt', [], 0, PropFind::ALLPROPS);
		$server->emit('propFind', [$allProps, $aliceNode]);
		$multi = $allProps->getResultForMultiStatus();
		$this->assertSame('kept', $multi[200][self::CUSTOM_PROPERTY] ?? null);
		$this->assertArrayNotHasKey(ProtectionDavPlugin::PROPERTY, $multi[200]);
	}

	/** Comments, tags and any node that is not a Files node are left alone, so the embedded metadata server is inert. */
	#[DataProvider('pins')]
	public function testTheEmbeddedMetadataServerGetsAnInertPlugin(string $major): void {
		$this->load($major);
		$server = new Server(new SimpleCollection('root'));
		$listener = $this->listener();
		$events = $this->createMock(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(static function (Event $event) use ($listener): void {
			$listener->handle($event);
		});
		AppDavPlugins::install($server, new SimpleCollection('root'), $events, static fn (): array => [[], []]);
		$this->assertInstanceOf(ProtectionDavPlugin::class, $server->getPlugin('mcp-protection'));
		foreach (['comments/files/42' => new SimpleCollection('42'), 'systemtags/1' => new SimpleFile('1', 'tag')] as $path => $node) {
			$propFind = new PropFind($path, [ProtectionDavPlugin::PROPERTY]);
			$server->emit('propFind', [$propFind, $node]);
			$this->assertSame(404, $propFind->getStatus(ProtectionDavPlugin::PROPERTY), $path);
		}
		$this->assertSame(0, $this->built);
	}

	/** The listener joins the typed server event and answers through the server it was added to. */
	#[DataProvider('pins')]
	public function testTheListenerAddsThePluginToTheNativeServer(string $major): void {
		$this->load($major);
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerEventListener')
			->with('OCA\\DAV\\Events\\SabrePluginAddEvent', ProtectionDavListener::class);
		ProtectionDavListener::register($context);

		$server = new Server(new SimpleCollection('root'));
		$this->listener()->handle(new \OCA\DAV\Events\SabrePluginAddEvent($server));
		$this->assertSame(0, $this->built, 'adding the plugin builds no protection');
		$this->assertSame('mcp', $server->xml->namespaceMap[ProtectionDavPlugin::NS]);
		$this->assertContains(ProtectionDavPlugin::PROPERTY, $server->protectedProperties);
		$propFind = new PropFind('files/alice/a.txt', [ProtectionDavPlugin::PROPERTY]);
		$server->emit('propFind', [$propFind, $this->filesNode('/alice/files/a.txt')]);
		$this->assertSame(EffectiveProtection::EXCLUDED, $propFind->get(ProtectionDavPlugin::PROPERTY));
		$this->assertSame(1, $this->built);
	}

	/** A client PROPPATCH cannot write or forge the protection property because the plugin registers it as protected. */
	#[DataProvider('pins')]
	public function testProppatchOnTheProtectionPropertyIsRefusedWith403(string $major): void {
		$this->load($major);
		$root = new SimpleCollection('root', [
			new SimpleCollection('files', [new SimpleCollection('alice', [$this->filesNode('/alice/files/a.txt')])]),
		]);
		$server = new Server($root);
		$this->listener()->handle(new \OCA\DAV\Events\SabrePluginAddEvent($server));
		$propPatch = new PropPatch([ProtectionDavPlugin::PROPERTY => EffectiveProtection::REACHABLE]);
		$server->emit('propPatch', ['files/alice/a.txt', $propPatch]);
		$this->assertFalse($propPatch->commit());
		$this->assertSame([ProtectionDavPlugin::PROPERTY => 403], $propPatch->getResult());
		$this->assertSame(0, $this->built);
	}

	/** Public share servers dispatch their own event, which this listener ignores. */
	#[DataProvider('pins')]
	public function testAPublicShareServerGetsNoPlugin(string $major): void {
		$this->load($major);
		$server = new Server(new SimpleCollection('root'));
		$this->listener()->handle(new BeforeSabrePubliclyLoadedEvent($server));
		$this->assertNull($server->getPlugin('mcp-protection'));
	}

	/** Loads the verbatim native declarations of one pin. */
	private function load(string $major): void {
		foreach (['apps/dav/lib/Events/SabrePluginAddEvent.php', 'apps/dav/lib/Connector/Sabre/Node.php'] as $file) {
			require_once MetadataDavNative::DIR . '/' . $major . '/' . $file;
		}
	}

	/** @param string $path DAV path @param INode $node DAV node */
	private function ask(string $path, INode $node): ?string {
		$propFind = new PropFind($path, [ProtectionDavPlugin::PROPERTY]);
		$this->plugin()->propFind($propFind, $node);
		return $propFind->get(ProtectionDavPlugin::PROPERTY);
	}

	/** @return ProtectionDavPlugin the plugin over the doubles of this test */
	private function plugin(): ProtectionDavPlugin {
		return new ProtectionDavPlugin($this->session(), $this->apps(), fn (): EffectiveProtection => $this->protection());
	}

	/** @return ProtectionDavListener the listener over the doubles of this test */
	private function listener(): ProtectionDavListener {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(EffectiveProtection::class)->willReturnCallback(fn (): EffectiveProtection => $this->protection());
		return new ProtectionDavListener($this->session(), $this->apps(), $container);
	}

	/** @return EffectiveProtection a real protection instance backed by doubles answering {@see self::$answer} */
	private function protection(): EffectiveProtection {
		$this->built++;
		if ($this->containerFails) {
			throw new RuntimeException('broken protection binding');
		}
		$guard = $this->createMock(VisibilityGuard::class);
		$guard->method('isConfigurationValid')->willReturn(true);
		$guard->method('isVisible')->willReturn(true);
		$scope = $this->createMock(FilesScope::class);
		$scope->method('items')->willReturnCallback(function (string $uid): array {
			$this->currentUid = $uid;
			return ['1'];
		});
		$scope->method('snapshot')->willReturnCallback(function (string $uid): \OCA\Mcp\Access\ResourceScope\ScopeGuard {
			$this->currentUid = $uid;
			return \OCA\Mcp\Tests\Unit\Access\ResourceScope\FilesScopes::snapshot($this, ['1']);
		});
		$scope->method('candidates')->willReturnCallback(function (Node $node): array {
			$this->asked[] = [$this->currentUid, $node];
			if ($this->answer === EffectiveProtection::UNKNOWN) {
				throw new RuntimeException('chain unresolved');
			}
			return $this->answer === EffectiveProtection::REACHABLE ? ['1'] : ['99'];
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn(false);
		$guests = new ExternalStorageReading($apps, $this->createMock(NativeGuests::class));
		$state = $this->createMock(\OCA\Mcp\Db\PolicyStateMapper::class);
		$state->method('state')->willReturn(['revision' => '0', 'lock_seq' => '0', 'auth_epoch' => '0']);
		return new EffectiveProtection($guard, $scope, $guests, new \OCA\Mcp\Access\ResourceScope\ProtectionScopeSnapshots($scope, $state));
	}

	/** @return IUserSession the session of {@see self::$sessionUid} */
	private function session(): IUserSession {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(function (): ?IUser {
			if ($this->sessionUid === null) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($this->sessionUid);
			return $user;
		});
		return $session;
	}

	/** @return IAppManager whether this app is enabled for the user, per {@see self::$enabled} */
	private function apps(): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(function (string $app): bool {
			if ($this->enablementFails) {
				throw new RuntimeException('app config unreadable');
			}
			return $app === 'mcp' && $this->enabled;
		});
		return $apps;
	}

	/** @return INode a Files DAV node wrapping a Nextcloud node with writable property storage */
	private function filesNode(string $path): INode {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getMountType')->willReturn('local');
		$files = $this->createMock(Node::class);
		$files->method('getPath')->willReturn($path);
		$files->method('getMountPoint')->willReturn($mount);
		$fails = $this->nodeFails;
		return new class($files, $fails) extends \OCA\DAV\Connector\Sabre\Node implements IProperties {
			/** @param Node $files the Nextcloud node @param bool $fails whether getNode() throws */
			public function __construct(Node $files, private bool $fails) { $this->node = $files; }
			/** @return Node */
			public function getNode(): Node {
				if ($this->fails) {
					throw new RuntimeException('node unreadable');
				}
				return $this->node;
			}
			/** @return int */
			public function getLastModified(): int { return 0; }
			/** @return string node name for Sabre tree lookup */
			public function getName(): string { return basename($this->node->getPath()); }
			/** @return void */
			public function delete(): void {}
			/** @return void */
			public function propPatch(PropPatch $propPatch): void {
				$propPatch->handleRemaining(static fn (): bool => true);
			}
			/** @param list<string> $properties @return array<string, mixed> */
			public function getProperties($properties): array { return []; }
		};
	}
}
