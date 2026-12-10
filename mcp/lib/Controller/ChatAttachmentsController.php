<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use InvalidArgumentException;
use OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings;
use OCA\Mcp\Modules\Files\Integration\ImportTransport;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;

/**
 * Admin JSON API of chat attachment imports, so they never need occ: the switch, the exact allowed hosts and the limit
 * in whole MiB, plus transport and file creation diagnostics. Admin-only and CSRF-protected by Nextcloud's
 * defaults. The per-user permission is the files.import_url grant of the matrix; this page only opens the feature.
 */
class ChatAttachmentsController extends Controller {
	/**
	 * @param string $appName app id
	 * @param IRequest $request the admin request
	 * @param AttachmentImportSettings $settings the stored switch, hosts and limit
	 * @param ImportTransport $transport the server transport profile
	 * @param IConfig $config the Nextcloud transactional file locking setting
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private AttachmentImportSettings $settings,
		private ImportTransport $transport,
		private IConfig $config,
	) {
		parent::__construct($appName, $request);
	}

	/** @return JSONResponse the settings (see state()) */
	public function show(): JSONResponse {
		return new JSONResponse($this->state());
	}

	/**
	 * Body {enabled: bool, hosts: list<string>, mib: int}: exact host names (at most MAX_HOSTS) and a whole number of MiB
	 * from 1 to MAX_MIB.
	 *
	 * @return JSONResponse the new settings (see state()), or 400 without writing anything
	 */
	public function update(): JSONResponse {
		$enabled = $this->request->getParam('enabled');
		$hosts = $this->request->getParam('hosts');
		$mib = $this->request->getParam('mib');
		if (!is_bool($enabled) || !is_array($hosts) || !array_is_list($hosts) || !is_int($mib)) {
			return new JSONResponse(['error' => 'Invalid request'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$this->settings->save($enabled, $hosts, $mib);
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid request'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse($this->state());
	}

	/** @return array{enabled:bool, hosts:list<string>, mib:int, maxMib:int, maxHosts:int, defaultHosts:list<string>, problems:list<string>} the settings and diagnostics */
	private function state(): array {
		$problems = $this->transport->problems();
		if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
			$problems[] = 'file-locking-disabled';
		}
		return [
			'enabled' => $this->settings->enabled(),
			'hosts' => $this->settings->hosts(),
			'mib' => intdiv($this->settings->maxBytes() + AttachmentImportSettings::MIB - 1, AttachmentImportSettings::MIB),
			'maxMib' => AttachmentImportSettings::MAX_MIB,
			'maxHosts' => AttachmentImportSettings::MAX_HOSTS,
			'defaultHosts' => AttachmentImportSettings::DEFAULT_HOSTS,
			'problems' => $problems,
		];
	}
}
