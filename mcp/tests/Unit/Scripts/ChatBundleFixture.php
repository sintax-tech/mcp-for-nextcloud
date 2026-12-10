<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Scripts;

/** Minimal view bundles for existing tests of the admin and personal asset generator. */
final class ChatBundleFixture {
	public const BUNDLE = '<script>[]</script><script>' . "\n" . '</script>';

	/** @param string $root temporary app tree */
	public static function addTo(string $root): void {
		mkdir("$root/src/chat", 0777, true);
		file_put_contents("$root/src/chat-status.manifest", '');
		file_put_contents("$root/src/chat/status.html", '<script><!-- mcp:translations --></script><script><!-- mcp:script --></script>');
		file_put_contents("$root/src/chat-availability.manifest", '');
		file_put_contents("$root/src/chat/availability.html", '<script><!-- mcp:translations --></script><script><!-- mcp:script --></script>');
	}
}
