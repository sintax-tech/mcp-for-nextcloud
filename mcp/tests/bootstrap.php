<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
// nextcloud/ocp ships interfaces without an autoloader of its own, and a few of them extend server classes that
// the package does not ship either. OC\ is served first because those few are the reason the OCP interface cannot
// even be loaded.
spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'OC\\')) {
		$file = __DIR__ . '/stubs/' . str_replace('\\', '/', $class) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
	if (str_starts_with($class, 'OCP\\')) {
		$file = __DIR__ . '/../vendor/nextcloud/ocp/' . str_replace('\\', '/', $class) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
});
require __DIR__ . '/stubs/OcStubs.php';
require __DIR__ . '/stubs/OcHook.php';
require_once __DIR__ . '/Unit/Scripts/Dev/DevTestTimeout.php';
\OCA\Mcp\Tests\Unit\Scripts\Dev\DevTestTimeout::register();
