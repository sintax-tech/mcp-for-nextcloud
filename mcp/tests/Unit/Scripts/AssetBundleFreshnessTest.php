<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts;

use FilesystemIterator;
use OCA\Mcp\Scripts\AssetBuilder;
use OCA\Mcp\Scripts\AssetTargets;
use OCA\Mcp\Scripts\SourceCoverage;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__ . '/../../../scripts/AssetBuilder.php';

/**
 * Covers bundle freshness and the constant list of manifests that must exist.
 *
 * The list is not discovered by reading `src/`. RE-11 requires the admin manifest here and on
 * {@see AssetTargets::REQUIRED}; removing it must fail even when the source tree is empty.
 */
final class AssetBundleFreshnessTest extends TestCase {
	/**
	 * Manifests that must exist, as paths relative to the app directory.
	 *
	 * Each settings script and chat view has a required manifest.
	 *
	 * @var list<string>
	 */
	private const REQUIRED_MANIFESTS = ['src/admin.manifest', 'src/settings.manifest', 'src/chat-status.manifest', 'src/chat-availability.manifest', 'src/chat-plan.manifest', 'src/chat-files.manifest', 'src/chat-deck.manifest', 'src/chat-agenda.manifest', 'src/chat-tasks.manifest', 'src/chat-mail.manifest', 'src/chat-talk.manifest', 'src/chat-my-day.manifest'];

	/** @var list<string> temporary app directories created by this test */
	private array $dirs = [];

	/** Deletes only the directories this test created. */
	protected function tearDown(): void {
		foreach ($this->dirs as $dir) {
			$files = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST,
			);
			foreach ($files as $file) {
				$file->isLink() || !$file->isDir() ? unlink($file->getPathname()) : rmdir($file->getPathname());
			}
			rmdir($dir);
		}
	}

	/** The production constant and this test name the same manifests, and absence on disk does not shrink the list. */
	public function testRequiredManifestsAreAConstantNotADirectoryListing(): void {
		$this->assertSame(self::REQUIRED_MANIFESTS, AssetTargets::REQUIRED);
		$dir = sys_get_temp_dir() . '/mcp-fresh-' . bin2hex(random_bytes(4));
		mkdir($dir . '/src', 0777, true);
		$this->dirs[] = $dir;
		file_put_contents("$dir/src/other.manifest", "admin/a.js\n");
		$this->assertSame(
			['missing required manifest: src/admin.manifest', 'missing required manifest: src/chat-agenda.manifest',
				'missing required manifest: src/chat-availability.manifest', 'missing required manifest: src/chat-deck.manifest',
				'missing required manifest: src/chat-files.manifest', 'missing required manifest: src/chat-mail.manifest', 'missing required manifest: src/chat-my-day.manifest', 'missing required manifest: src/chat-plan.manifest', 'missing required manifest: src/chat-status.manifest', 'missing required manifest: src/chat-talk.manifest', 'missing required manifest: src/chat-tasks.manifest', 'missing required manifest: src/settings.manifest'],
			AssetBuilder::problems($dir, self::REQUIRED_MANIFESTS),
		);
		$this->assertSame(
			['missing required manifest: src/admin.manifest', 'missing required manifest: src/chat-agenda.manifest',
				'missing required manifest: src/chat-availability.manifest', 'missing required manifest: src/chat-deck.manifest',
				'missing required manifest: src/chat-files.manifest', 'missing required manifest: src/chat-mail.manifest', 'missing required manifest: src/chat-my-day.manifest', 'missing required manifest: src/chat-plan.manifest', 'missing required manifest: src/chat-status.manifest', 'missing required manifest: src/chat-talk.manifest', 'missing required manifest: src/chat-tasks.manifest', 'missing required manifest: src/settings.manifest'],
			AssetBuilder::problems($dir),
		);
	}

	/** Deleting one manifest at a time fails the build and the package check. */
	public function testDeletingAnyRequiredManifestFails(): void {
		foreach (AssetTargets::REQUIRED as $missing) {
			$dir = sys_get_temp_dir() . '/mcp-fresh-' . bin2hex(random_bytes(4));
			mkdir($dir . '/src', 0777, true);
			$this->dirs[] = $dir;
			ChatBundleFixture::addTo($dir);
			foreach (AssetTargets::REQUIRED as $manifest) {
				file_put_contents("$dir/$manifest", '');
			}
			unlink("$dir/$missing");
			$this->assertSame(["missing required manifest: $missing"], AssetBuilder::problems($dir));
			$this->assertSame(["missing required manifest: $missing"], AssetBuilder::packageProblems($dir));
			$this->assertSame(["missing required manifest: $missing"], AssetBuilder::build($dir));
		}
	}

	/** A bundle that does not match its sources is stale, and a rebuild clears that. */
	public function testAStaleBundleFailsUntilRebuilt(): void {
		$dir = sys_get_temp_dir() . '/mcp-fresh-' . bin2hex(random_bytes(4));
		mkdir($dir . '/src/admin', 0777, true);
		mkdir($dir . '/js', 0777, true);
		$this->dirs[] = $dir;
		file_put_contents("$dir/src/admin/a.js", "var a = 1\n");
		file_put_contents("$dir/src/admin.manifest", "admin/a.js\n");
		file_put_contents("$dir/src/settings.manifest", '');
		ChatBundleFixture::addTo($dir);
		file_put_contents("$dir/js/mcp-admin.js", "var stale = 1\n");
		$this->assertSame(['stale bundle: js/mcp-admin.js', 'stale bundle: js/mcp-personal.js', 'stale bundle: js/mcp-chat-status.html',
			'stale bundle: js/mcp-chat-availability.html', 'stale bundle: js/mcp-chat-plan.html', 'stale bundle: js/mcp-chat-files.html',
			'stale bundle: js/mcp-chat-deck.html', 'stale bundle: js/mcp-chat-agenda.html', 'stale bundle: js/mcp-chat-tasks.html', 'stale bundle: js/mcp-chat-mail.html', 'stale bundle: js/mcp-chat-talk.html', 'stale bundle: js/mcp-chat-my-day.html'], AssetBuilder::freshnessProblems($dir));
		$this->assertSame([], AssetBuilder::build($dir));
		$this->assertSame([], AssetBuilder::freshnessProblems($dir));
	}

	/** The migrated admin sources are covered by their required manifest and the committed bundle is fresh. */
	public function testTheApplicationTreeIsFresh(): void {
		$root = dirname(__DIR__, 3);
		$this->assertNotEmpty(SourceCoverage::javascript($root));
		$this->assertSame([], AssetBuilder::problems($root));
		$this->assertSame([], AssetBuilder::freshnessProblems($root));
	}
}
