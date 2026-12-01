<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Exclusion;

use OCA\Mcp\Tests\Integration\Support\McpClient;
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
		$this->makeFile('home', self::FILE, 'file content');
		$this->makeFile('home', self::DEEP, 'deep content');
		$ownerRoot = $this->path('home', $share === 'file' ? self::FILE : 'proj/inner');
		$shared = $this->node(self::ALICE, $ownerRoot);
		$received = $this->shareToUser($shared, self::ALICE, self::BOB);
		$this->exclude();
		$bob = $this->mcp(self::BOB);

		$everything = array_merge($hidden, $visible);
		foreach ($everything as $path) {
			$this->assertReachable($bob, $path, 'before any tag', $received, $ownerRoot);
		}

		$target = $this->node(self::ALICE, $this->path('home', $tagged));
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
		$this->makeFile('home', self::FILE, 'file content');
		$shared = $this->node(self::ALICE, $this->path('home', $kind === 'file' ? self::FILE : 'proj/inner'));
		$this->shareToUser($shared, self::ALICE, self::BOB, true);
		$this->exclude();
		$bob = $this->mcp(self::BOB);
		$dav = $this->dav(self::BOB);
		$shareName = $kind === 'file' ? 'f.txt' : 'inner';
		$reachable = $kind === 'file' ? '/f.txt' : '/inner/f.txt';
		$bobsFolder = 'locked-' . $this->run;
		$this->later(fn () => $this->deleteQuietly(self::BOB, $bobsFolder));

		$this->assertReadable($bob, $reachable, 'file content', 'the share where it was received');
		$dav->mkcol('/' . $bobsFolder);
		$dav->move('/' . $shareName, '/' . $bobsFolder . '/' . $shareName);
		$moved = '/' . $bobsFolder . ($kind === 'file' ? '/f.txt' : '/inner/f.txt');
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
		$this->makeFile('home', self::FILE, 'file content');
		$shared = $this->node(self::ALICE, $this->path('home', self::FILE));
		$this->shareToUser($shared, self::ALICE, self::BOB, true);
		$this->exclude();
		$dav = $this->dav(self::BOB);
		$bobsFolder = 'locked-' . $this->run;
		$this->later(fn () => $this->deleteQuietly(self::BOB, $bobsFolder));
		$dav->mkcol('/' . $bobsFolder);
		$dav->move('/f.txt', '/' . $bobsFolder . '/f.txt');
		$folder = $this->node(self::BOB, $bobsFolder);
		$this->tag($folder);
		$this->later(fn () => $this->untag($folder));

		$owner = trim($this->path('home', self::FILE), '/');
		$recipient = $bobsFolder . '/f.txt';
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

	/**
	 * Preserve the first MCP answer; only a failed pre-tag control starts the metadata-only diagnostic process.
	 * @param McpClient $client Recipient's real MCP client.
	 * @param string $path Path whose first answer must be reachable.
	 * @param string $when Assertion context.
	 * @param IShare|null $share Only pre-tag controls carry the share to diagnose on failure.
	 * @param string $ownerRoot Owner-relative path of the shared root.
	 * @return void
	 */
	private function assertReachable(McpClient $client, string $path, string $when, ?IShare $share = null, string $ownerRoot = ''): void {
		$reply = $this->reach($client, $path);
		$diagnostic = !$reply->ok() && $share !== null ? $this->diagnoseFailedControl($share, $ownerRoot, $path) : '';
		$this->assertTrue($reply->ok(), "$path must be reachable $when: " . $reply->describe() . $diagnostic);
	}

	/**
	 * Record synthetic share metadata after the failed answer without retrying, warming or repairing the scene.
	 * Diagnostic errors must not replace the original failed assertion.
	 * @param IShare $share Native share returned by creation in the test process.
	 * @param string $ownerRoot Owner-relative path of the shared root.
	 * @param string $requested Recipient path that failed its first MCP call.
	 * @return string Captured JSON for both the assertion and observations.txt, or the diagnostic error class.
	 */
	private function diagnoseFailedControl(IShare $share, string $ownerRoot, string $requested): string {
		try {
			$context = ['share' => ['id' => $share->getId(), 'full_id' => $share->getFullId(), 'node_id' => $share->getNodeId(),
				'owner' => $share->getShareOwner(), 'recipient' => $share->getSharedWith(), 'shared_by' => $share->getSharedBy(),
				'target' => $share->getTarget(), 'status' => $share->getStatus()], 'owner_root' => $ownerRoot, 'requested' => $requested];
			$output = [];
			$status = 0;
			exec('php -d memory_limit=512M ' . escapeshellarg(dirname(__DIR__) . '/Support/shared-origin-probe.php') . ' '
				. escapeshellarg(json_encode($context, JSON_THROW_ON_ERROR)) . ' 2>&1', $output, $status);
			$answer = json_decode((string)end($output), true);
			$context['probe_exit'] = $status;
			$context['probe'] = is_array($answer) ? $answer : ['invalid_json' => true, 'output_lines' => count($output)];
			$json = json_encode($context, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
			$this->observe('failed pre-tag share control: ' . $json);
			return ' | share diagnostic: ' . $json;
		} catch (\Throwable $e) {
			return ' | share diagnostic failed: ' . $e::class;
		}
	}
}
