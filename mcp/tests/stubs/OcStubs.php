<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Private core interfaces referenced by public OCP interfaces; nextcloud/ocp does not ship them.

namespace OC\Hooks {

if (!interface_exists(Emitter::class)) {
	interface Emitter {
		public function listen($scope, $method, callable $callback);
		public function removeListener($scope = null, $method = null, ?callable $callback = null);
	}
}
}

namespace OC\Files {
	/** Active filesystem used by the View's pre-write signals in FakeTree. */
	final class Filesystem {
		public static ?string $root = null;

		public static function getView(): ?self {
			return self::$root === null ? null : new self();
		}

		public static function getRoot(): ?string {
			return self::$root;
		}

		public static function normalizePath(string $path): string {
			return \Normalizer::normalize($path);
		}
	}
}

namespace {
	/** Server container used by OCP\Server::get() in the native API package. */
	final class OC {
		public static object $server;
	}
}
