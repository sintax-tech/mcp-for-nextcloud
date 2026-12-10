<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Theming\Integration;

use OCA\Mcp\Mcp\Apps\InstanceBranding;
use OCA\Theming\ImageManager;
use OCP\Defaults;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IConfig;
use OCP\Server;

/** Reads the administrator's Nextcloud Theming values for a chat view. */
final class ThemingBranding implements InstanceBranding {
	/** Limit before base64 encoding, so the resource stays small enough for chat hosts. */
	public const MAX_LOGO_BYTES = 32 * 1024;

	/**
	 * @param Defaults $defaults public defaults facade backed by the global Theming settings
	 * @param IConfig $config public accessor for the MIME identifier used by Theming
	 * @param \Closure(): ImageManager $images resolves the native image manager when needed
	 */
	public function __construct(private Defaults $defaults, private IConfig $config, private \Closure $images) {}

	/**
	 * @param Defaults $defaults Nextcloud defaults facade
	 * @param IConfig $config native configuration
	 * @return self integration with the installed Theming app
	 */
	public static function fromDefaults(Defaults $defaults, IConfig $config): self {
		return new self($defaults, $config, static fn (): ImageManager => Server::get(ImageManager::class));
	}

	/** @return array{name:string, accent:?string, logo:?string} branding as configured at read time */
	public function current(): array {
		$name = trim($this->defaults->getTitle());
		$accent = $this->defaults->getDefaultColorPrimary();
		return [
			'name' => $name === '' ? 'Nextcloud' : mb_substr($name, 0, 128),
			'accent' => preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/iD', $accent) === 1 ? $accent : null,
			'logo' => $this->logo(),
		];
	}

	/** @return string|null the configured PNG or SVG as an img-only data URI, or null if unavailable */
	private function logo(): ?string {
		try {
			$mime = match ($this->config->getAppValue('theming', 'logoMime', '')) {
				'image/svg', 'image/svg+xml' => 'image/svg+xml',
				'image/png' => 'image/png',
				default => null,
			};
			if ($mime === null) {
				return null;
			}
			// The native path returns the originally uploaded bytes. Passing true avoids on-demand SVG conversion.
			$bytes = self::readLogo(($this->images)()->getImage('logo', true));
			return $bytes === null ? null : 'data:' . $mime . ';base64,' . base64_encode($bytes);
		} catch (\Throwable) {
			// Theming is optional, and a missing or unreadable logo must not stop the view from opening.
			return null;
		}
	}

	/**
	 * @param ISimpleFile $file native Theming image object
	 * @return string|null logo bytes, checked both before opening and during read to handle concurrent replacement
	 */
	private static function readLogo(ISimpleFile $file): ?string {
		$size = $file->getSize();
		if ($size <= 0 || $size > self::MAX_LOGO_BYTES) {
			return null;
		}
		$stream = $file->read();
		if (!is_resource($stream)) {
			return null;
		}
		try {
			$bytes = stream_get_contents($stream, self::MAX_LOGO_BYTES + 1);
			return $bytes !== false && $bytes !== '' && strlen($bytes) <= self::MAX_LOGO_BYTES ? $bytes : null;
		} finally {
			fclose($stream);
		}
	}
}
