<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

if (!class_exists('OC_Hook')) {
	/** The server's hook registry behind OCP\Util::connectHook(), which nextcloud/ocp does not ship. */
	class OC_Hook {
		/** @var array<string, list<array{object|string, string}>> connected slots by signal */
		private static array $slots = [];

		/**
		 * @param string $class emitter
		 * @param string $signal signal name
		 * @param object|string $slotClass receiver
		 * @param string $slot method of the receiver
		 * @return bool always connected
		 */
		public static function connect($class, $signal, $slotClass, $slot): bool {
			self::$slots["$class::$signal"][] = [$slotClass, $slot];
			return true;
		}

		/**
		 * @param string $class emitter
		 * @param string $signal signal name
		 * @param array<string, mixed> $params parameters; the run flag is a reference, as in the server
		 * @return void
		 */
		public static function emit($class, $signal, $params = []): void {
			foreach (self::$slots["$class::$signal"] ?? [] as $slot) {
				try {
					$slot($params);
				} catch (\Throwable) {
					// The server logs it and goes on.
				}
			}
		}

		/** @return void forgets every slot */
		public static function clear(): void {
			self::$slots = [];
		}
	}
}
