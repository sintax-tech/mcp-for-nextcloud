<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Protocol;

use OCP\App\IAppManager;
use OCP\IURLGenerator;

/**
 * Builds the MCP `Implementation` payload (`serverInfo`) for `initialize` and modern `_meta`.
 *
 * The version comes from `IAppManager` with the core cache left enabled; icon URLs are built
 * exclusively with `IURLGenerator` so overwrite.cli.url, overwritehost and trusted_domains
 * govern the URL, instead of building it by hand from request headers.
 */
final class ServerIdentity {
	/** Product name reported in initialize and modern results. */
	public const SERVER_NAME = 'mcp-for-cloud';
	private const APP_ID = 'mcp';
	private const ICON_MIME_TYPE = 'image/svg+xml';

	/**
	 * Nextcloud's `-dark` asset suffix names the stroke colour (`#000`, for light UIs, matching
	 * AdminSection), whereas MCP 2025-11-25 `Icon.theme` names the background (`light` for dark
	 * strokes, `dark` for light `#fff` strokes). The light-background variant is listed first.
	 *
	 * @var list<array{file:string, theme:'light'|'dark'}>
	 */
	private const ICONS = [
		['file' => 'app-dark.svg', 'theme' => 'light'],
		['file' => 'app.svg', 'theme' => 'dark'],
	];

	/**
	 * @param IAppManager $apps installed app version and path; the core caches info.xml
	 * @param IURLGenerator $urls resolves packaged asset paths and absolute instance URLs
	 */
	public function __construct(
		private IAppManager $apps,
		private IURLGenerator $urls,
	) {}

	/**
	 * @return array{name:string, version:string, icons?:list<array{src:string, mimeType:string, theme:'light'|'dark'}>}
	 */
	public function serverInfo(): array {
		$info = [
			'name' => self::SERVER_NAME,
			'version' => $this->apps->getAppVersion(self::APP_ID),
		];
		$icons = $this->icons();
		if ($icons !== []) {
			$info['icons'] = $icons;
		}
		return $info;
	}

	/** @return list<array{src:string, mimeType:string, theme:'light'|'dark'}> */
	private function icons(): array {
		$appPath = $this->apps->getAppPath(self::APP_ID);
		if ($appPath === '') {
			return [];
		}
		$dir = $appPath . '/img';
		$icons = [];
		foreach (self::ICONS as $icon) {
			if (!is_file($dir . '/' . $icon['file'])) {
				continue;
			}
			$path = $this->urls->imagePath(self::APP_ID, $icon['file']);
			$src = $path !== '' ? $this->urls->getAbsoluteURL($path) : '';
			if ($src === '') {
				continue;
			}
			$icons[] = [
				'src' => $src,
				'mimeType' => self::ICON_MIME_TYPE,
				'theme' => $icon['theme'],
			];
		}
		return $icons;
	}
}
