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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Sabre\DAV\INode;
use Sabre\DAV\IProperties;
use Sabre\DAV\PropFind;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\DAV\SimpleFile;

/**
 * The `mcp-protection` property on the native DAV server, with the verbatim `OCA\DAV\Connector\Sabre\Node` and
 * `SabrePluginAddEvent` of each pin: answered only for a Files node of the signed-in user's own tree while the app is
 * enabled for that user, only when asked for, read-only against `PROPPATCH`, and never on a public share, another tree
 * or the embedded metadata server. Each test runs in its own process because each pin declares the same native classes.
 */
#[RunTestsInSeparateProcesses]
final class ProtectionDavPluginTest extends TestCase {
	private ?string $sessionUid = 'alice';
	private bool $enabled = true;
	private bool $enablementFails = false;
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
			default => null,
		};
		$propFind = new PropFind($path, [ProtectionDavPlugin::PROPERTY]);
		$this->plugin()->propFind($propFind, $this->filesNode($nodePath));
		$this->assertNull($propFind->get(ProtectionDavPlugin::PROPERTY));
		$this->assertSame(404, $propFind->getStatus(ProtectionDavPlugin::PROPERTY));
		$this->assertSame([], $this->asked, 'the protection is never asked');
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
		$guard = $this->createMock(VisibilityGuard::class);
		$guard->method('isConfigurationValid')->willReturn(true);
		$guard->method('isVisible')->willReturn(true);
		$scope = $this->createMock(FilesScope::class);
		$scope->method('items')->willReturnCallback(function (string $uid): array {
			$this->currentUid = $uid;
			return ['1'];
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
		return new EffectiveProtection($guard, $scope, $guests);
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
		return new class($files) extends \OCA\DAV\Connector\Sabre\Node implements IProperties {
			/** @param Node $files the Nextcloud node */
			public function __construct(Node $files) { $this->node = $files; }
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
