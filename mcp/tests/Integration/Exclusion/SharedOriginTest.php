<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Exclusion;

use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * V4 (real): a file or subfolder that alice shares with bob is judged by the chain of alice's own tree, not by the
 * mount bob sees: a tag on the file, on its immediate parent or on an ancestor far above the share root hides it for
 * bob, with a real share created through the share manager and read by bob through his own login.
 */
final class SharedOriginTest extends ExclusionTestCase {
	private const FILE = 'proj/inner/f.txt';
	private const DEEP = 'proj/inner/deep/g.txt';

	/** @return array<string, array{string, string, list<string>, list<string>}> share kind, tagged path of alice, hidden paths of bob, visible paths of bob */
	public static function cases(): array {
		return [
			'file share, tag on the file' => ['file', 'proj/inner/f.txt', ['/f.txt'], []],
			'file share, tag on the immediate parent' => ['file', 'proj/inner', ['/f.txt'], []],
			'file share, tag on a high ancestor' => ['file', 'proj', ['/f.txt'], []],
			'folder share, tag on a high ancestor' => ['folder', 'proj', ['/inner', '/inner/f.txt', '/inner/deep/g.txt'], []],
			'folder share, tag on the shared folder itself' => ['folder', 'proj/inner', ['/inner', '/inner/f.txt', '/inner/deep/g.txt'], []],
			'folder share, tag on a subfolder inside it' => ['folder', 'proj/inner/deep', ['/inner/deep', '/inner/deep/g.txt'], ['/inner/f.txt']],
			'folder share, tag on a file inside it' => ['folder', 'proj/inner/f.txt', ['/inner/f.txt'], ['/inner/deep/g.txt']],
		];
	}

	/**
	 * @param list<string> $hidden
	 * @param list<string> $visible
	 */
	#[DataProvider('cases')]
	public function testTheOwnersChainDecidesWhatTheRecipientSees(string $share, string $tagged, array $hidden, array $visible): void {
		$this->makeFile('home', $this->sourcePath(self::FILE, $share), 'file content');
		$this->makeFile('home', $this->sourcePath(self::DEEP, $share), 'deep content');
		$ownerRoot = $this->path('home', $this->sourcePath($share === 'file' ? self::FILE : 'proj/inner', $share));
		$shared = $this->node(self::ALICE, $ownerRoot);
		$received = $this->readShare($this->shareToUser($shared, self::ALICE, self::BOB));
		$hidden = $this->mountedPaths($hidden, $share, $received);
		$visible = $this->mountedPaths($visible, $share, $received);
		$this->exclude();
		$bob = $this->mcp(self::BOB);

		$everything = array_merge($hidden, $visible);
		foreach ($everything as $path) {
			$this->assertReachable($bob, $path, sprintf('before any tag (share=%s node=%d target=%s)',
				$received->getId(), $received->getNodeId(), $received->getTarget()));
		}

		$target = $this->node(self::ALICE, $this->path('home', $this->sourcePath($tagged, $share)));
		$this->tag($target);
		foreach ($hidden as $path) {
			$this->assertRefusedAsMissing($bob, $this->reach($bob, $path), "bob at $path with $tagged tagged");
			if (substr_count($path, '/') === 1) {
				$this->assertNotContains(substr($path, 1), $this->listNames($bob, '/') ?? [], "$path is not listed in the root of bob");
			}
		}
		foreach ($visible as $path) {
			$this->assertReachable($bob, $path, "outside the tagged branch ($tagged tagged)");
		}

		$this->untag($target);
		foreach ($everything as $path) {
			$this->assertReachable($bob, $path, 'after the tag is removed');
		}
	}

	/**
	 * A share bob received and then moved into a folder of his own that is tagged: the share is outside what the
	 * owner's chain says, and the folder above its mount point (bob's) must still be checked.
	 *
	 * @return array<string, array{string}>
	 */
	public static function receivedShareKinds(): array {
		return ['file share' => ['file'], 'folder share' => ['folder']];
	}

	#[DataProvider('receivedShareKinds')]
	public function testAShareMovedByTheRecipientIntoOneOfTheirTaggedFoldersIsHidden(string $kind): void {
		$this->makeFile('home', $this->sourcePath(self::FILE, $kind), 'file content');
		$shared = $this->node(self::ALICE, $this->path('home', $this->sourcePath($kind === 'file' ? self::FILE : 'proj/inner', $kind)));
		$received = $this->readShare($this->shareToUser($shared, self::ALICE, self::BOB, true));
		$this->exclude();
		$bob = $this->mcp(self::BOB);
		$dav = $this->dav(self::BOB);
		$shareTarget = rtrim((string)$received->getTarget(), '/');
		$shareName = basename($shareTarget);
		$reachable = $shareTarget . ($kind === 'file' ? '' : '/f.txt');
		$bobsFolder = 'locked-' . $this->run;
		$this->later(fn () => $this->deleteQuietly(self::BOB, $bobsFolder));

		$this->assertReadable($bob, $reachable, 'file content', 'the share where it was received');
		$dav->mkcol('/' . $bobsFolder);
		$dav->move($shareTarget, '/' . $bobsFolder . '/' . $shareName);
		$moved = '/' . $bobsFolder . '/' . $shareName . ($kind === 'file' ? '' : '/f.txt');
		$this->assertReadable($bob, $moved, 'file content', 'the share after bob moved it into an untagged folder of his own');

		$folder = $this->node(self::BOB, $bobsFolder);
		$this->tag($folder);
		$this->assertHiddenFromRead($bob, $moved, 'the share moved into a folder of bob that is tagged');
		$this->untag($folder);
		$this->assertReadable($bob, $moved, 'file content', 'after bob\'s folder is untagged');
	}

	/**
	 * A8 (real): one guard instance meets one file id through two aliases whose ancestors differ, the owner's own path
	 * (visible) and the recipient's share moved into a tagged folder of the recipient (hidden). Each verdict stays with
	 * its own path whichever alias is asked first, also when both are asked again. Removing the tag makes both aliases
	 * visible, proving that the hidden verdict was not a metadata failure. The probe runs in a fresh process,
	 * the way one web request sees a share received a moment ago; this process still holds the recipient's old mounts.
	 */
	public function testOneGuardInstanceKeepsTheVerdictsOfTwoAliasesOfOneFileApart(): void {
		$owner = $this->path('home', $this->sourcePath(self::FILE, 'file'));
		$this->makeFile('home', $this->sourcePath(self::FILE, 'file'), 'file content');
		$shared = $this->node(self::ALICE, $owner);
		$received = $this->readShare($this->shareToUser($shared, self::ALICE, self::BOB, true));
		$this->exclude();
		$dav = $this->dav(self::BOB);
		$bobsFolder = 'locked-' . $this->run;
		$this->later(fn () => $this->deleteQuietly(self::BOB, $bobsFolder));
		$dav->mkcol('/' . $bobsFolder);
		$shareTarget = rtrim((string)$received->getTarget(), '/');
		$recipient = $bobsFolder . '/' . basename($shareTarget);
		$dav->move($shareTarget, '/' . $recipient);
		$folder = $this->node(self::BOB, $bobsFolder);
		$this->tag($folder);
		$this->later(fn () => $this->untag($folder));

		$owner = trim($owner, '/');
		$ownerFirst = $this->probeAliases('owner', $owner, $recipient);
		$this->assertSame($ownerFirst['ids'][0], $ownerFirst['ids'][1], 'both aliases are one file id');
		$this->assertSame([true, false, true, false], $ownerFirst['verdicts'], 'owner path asked first, then the recipient alias, twice');
		$recipientFirst = $this->probeAliases('recipient', $owner, $recipient);
		$this->assertSame([false, true, false, true], $recipientFirst['verdicts'], 'recipient alias asked first, then the owner path, twice');

		$this->assertHiddenFromRead($this->mcp(self::BOB), '/' . $recipient, 'bob, the alias inside his tagged folder');
		$this->assertReadable($this->mcp(), '/' . $owner, 'file content', 'alice, her own path of the same file');
		$this->untag($folder);
		$untagged = $this->probeAliases('recipient', $owner, $recipient);
		$this->assertSame([true, true, true, true], $untagged['verdicts'], 'both aliases are visible after the tag is removed');
	}

	/** @return array{ids: list<int>, verdicts: list<bool>} what Support/alias-probe.php answered */
	private function probeAliases(string $first, string $owner, string $recipient): array {
		$output = [];
		exec('php -d memory_limit=512M ' . escapeshellarg(dirname(__DIR__) . '/Support/alias-probe.php') . ' ' . escapeshellarg($first)
			. ' ' . escapeshellarg(self::ALICE) . ' ' . escapeshellarg($owner) . ' ' . escapeshellarg(self::BOB) . ' ' . escapeshellarg($recipient) . ' 2>&1', $output);
		$answer = json_decode((string)end($output), true);
		$this->assertIsArray($answer, "alias probe ($first first) prints JSON: " . implode("\n", $output));
		$this->assertArrayNotHasKey('error', $answer, "alias probe ($first first): " . implode("\n", $output));
		return $answer;
	}

	private function reach(McpClient $client, string $path): \OCA\Mcp\Tests\Integration\Support\ToolReply {
		return str_ends_with($path, '.txt')
			? $client->tool('files_read', ['path' => $path])
			: $client->tool('files_list', ['path' => $path]);
	}

	private function assertReachable(McpClient $client, string $path, string $when): void {
		$reply = $this->reach($client, $path);
		$this->assertTrue($reply->ok(), "$path must be reachable $when: " . $reply->describe());
	}

	/**
	 * Make the shared item's basename unique as well as its owner's run directory: recipients mount by basename.
	 * @param string $relative Original owner-relative dataset path.
	 * @param string $kind File share or folder share.
	 * @return string Same scene with a unique shared root, preserving ancestors and descendants.
	 */
	private function sourcePath(string $relative, string $kind): string {
		$original = $kind === 'file' ? self::FILE : 'proj/inner';
		$unique = $kind === 'file' ? 'proj/inner/f-' . $this->run . '.txt' : 'proj/inner-' . $this->run;
		return $relative === $original || str_starts_with($relative, $original . '/')
			? $unique . substr($relative, strlen($original)) : $relative;
	}

	/**
	 * Re-read the native share after creation; getters neither initialize the recipient's mounts nor call MCP.
	 * @param IShare $created Share returned by the native manager.
	 * @return IShare Current stored target and identity, not the creation object's stale target.
	 */
	private function readShare(IShare $created): IShare {
		return Server::get(IManager::class)->getShareById($created->getFullId());
	}

	/**
	 * @param list<string> $paths Dataset paths under its nominal mount root.
	 * @param string $kind File share or folder share.
	 * @param IShare $share Freshly read native share.
	 * @return list<string> Paths under the server's stored target, preserving each relative descendant.
	 */
	private function mountedPaths(array $paths, string $kind, IShare $share): array {
		$prefix = $kind === 'file' ? '/f.txt' : '/inner';
		$target = rtrim((string)$share->getTarget(), '/');
		return array_map(static fn (string $path): string => $target . substr($path, strlen($prefix)), $paths);
	}
}
