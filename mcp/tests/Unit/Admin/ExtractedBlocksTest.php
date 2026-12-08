<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

/**
 * The RE-12 connections split remains byte-for-byte; the personal scope baseline includes the approved SC-TK families.
 *
 * The hashes are those of the two blocks as they stood in `js/connections.js` at 1.2.5 (lines 13-254, the connections
 * script, and lines 261-298, the personal scope script). The personal block subsequently gained the approved Deck/Mail/Tables/Notes/Talk scope labels; its reviewed SC-TK hash is explicit below.
 */
final class ExtractedBlocksTest extends TestCase {
	/** SHA-256 of the connections IIFE, the old lines 13-254. */
	private const CONNECTIONS = 'ca4d6dcdccf4d8dde2f59e239c5204ca59a1d86ec99fdf87fe36b0b8a9644067';

	/** SHA-256 of the personal scope IIFE after the reviewed SC-TK composition. */
	private const SCOPE = '2d5c38b3f92648366d7decae44e9151022927649376a9cce4cd36114cf034054';

	/**
	 * The shared fragment still carries the connections IIFE exactly and ends with it.
	 *
	 * @return void
	 */
	public function testTheSharedFragmentExecutesTheOriginalConnectionsBlock(): void {
		$lines = $this->lines('src/shared/connections.js');
		$this->assertSame(self::CONNECTIONS, hash('sha256', implode('', array_slice($lines, 12, 242))));
		$this->assertCount(254, $lines);
	}

	/**
	 * The personal fragment is the SPDX header, its own doc comment and exactly the original scope IIFE.
	 *
	 * @return void
	 */
	public function testThePersonalFragmentExecutesTheOriginalScopeBlock(): void {
		$lines = $this->lines('src/settings/my-scope.js');
		$start = array_search("(function () {\n", $lines, true);
		$this->assertIsInt($start);
		$this->assertSame(self::SCOPE, hash('sha256', implode('', array_slice($lines, $start))));
	}

	/**
	 * Both bundles are the fragments of their manifests: the personal one is the shared fragment then the scope one.
	 *
	 * @return void
	 */
	public function testThePersonalManifestIsTheSharedFragmentThenTheScopeFragment(): void {
		$manifest = file(dirname(__DIR__, 3) . '/src/settings.manifest', FILE_IGNORE_NEW_LINES) ?: [];
		$this->assertSame(['shared/connections.js', 'settings/my-scope.js', 'settings/my-marks-picker.js', 'settings/my-marks.js'], $manifest);
	}

	/**
	 * @param string $path path relative to the app directory
	 * @return list<string> the lines, each with its newline
	 */
	private function lines(string $path): array {
		return file(dirname(__DIR__, 3) . '/' . $path) ?: [];
	}
}
