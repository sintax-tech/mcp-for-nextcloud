<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings;
use OCP\IRequest;

/**
 * The request must come from a client that provides OpenAI file parameters, on an installation where the
 * administrator enabled attachment imports and the transport meets the safeguards in {@see ImportTransport}.
 * This is a compatibility check. Authentication, grants and the attachment safeguards still apply.
 */
final class AttachmentImportProbe implements CapabilityProbe {
	/** Capability key of the attachment tools. */
	public const KEY = 'files.attachment_import';

	/**
	 * @param AttachmentImportSettings $settings the administrator's switch and hosts
	 * @param ImportTransport $transport the server's HTTP transport profile
	 * @param IRequest $request the HTTP request whose client will see and call the tools
	 */
	public function __construct(private AttachmentImportSettings $settings, private ImportTransport $transport, private IRequest $request) {
	}

	/** {@inheritDoc} */
	public function keys(): array {
		return [self::KEY];
	}

	/** {@inheritDoc} */
	public function supports(string $key): bool {
		return $key === self::KEY && $this->supportsFileParams() && $this->settings->enabled()
			&& $this->settings->hosts() !== [] && $this->transport->problems() === [];
	}

	/** @return bool Whether the first User-Agent product identifies the ChatGPT MCP client. */
	private function supportsFileParams(): bool {
		// The endpoint is stateless. Initialize's clientInfo is unavailable on subsequent requests.
		$agent = ltrim($this->request->getHeader('User-Agent'), " \t");
		return preg_match('~\Aopenai-mcp(?:/[^/\s,]+)?(?=[ \t]|\z)~i', $agent) === 1;
	}
}
