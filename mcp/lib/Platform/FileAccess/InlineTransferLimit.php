<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCP\IConfig;

/**
 * Size of a file that travels inside a tool call or its answer (base64), and the MCP request body that size needs.
 *
 * The administrator setting never raises the limit above the checkout limit, above what fits in PHP's post_max_size
 * once encoded, or above {@see self::MAX_BYTES}: a file sent this way is held in memory several times over (request
 * body, decoded JSON, decoded bytes, encoded answer), unlike the checkout links, which stream it.
 */
final class InlineTransferLimit {
	/** App preference with the limit in bytes. */
	public const KEY = 'inline_transfer_max_bytes';
	/** Limit without a valid preference: 512 KiB, the size nc://files already returns. */
	public const DEFAULT_BYTES = 512 * 1024;
	/** Highest limit the administrator can set: 16 MiB, so one call stays far below the 512 MiB of memory Nextcloud asks for. */
	public const MAX_BYTES = 16 * 1024 * 1024;
	/** MCP request body accepted when the limit needs no more: 1 MiB. */
	public const BASE_BODY_BYTES = 1024 * 1024;
	/** Room for the JSON-RPC envelope and the other arguments around the encoded file. */
	private const ENVELOPE_BYTES = 64 * 1024;

	/** @param IConfig $config Nextcloud application preferences */
	public function __construct(private IConfig $config) {
	}

	/** @return int the limit the administrator set, in bytes; the default when none or an invalid one is stored */
	public function configured(): int {
		$bytes = (int)$this->config->getAppValue('mcp', self::KEY, (string)self::DEFAULT_BYTES);
		return $bytes > 0 ? min($bytes, self::MAX_BYTES) : self::DEFAULT_BYTES;
	}

	/** @return int largest file, in decoded bytes, accepted or returned inside a call */
	public function bytes(): int {
		$limit = min($this->configured(), UploadSizeLimit::configured($this->config));
		$post = UploadSizeLimit::postBytes();
		return $post > 0 ? min($limit, self::fitting($post)) : $limit;
	}

	/** @return int largest MCP request body read, in bytes: 1 MiB, or more only when the limit needs it */
	public function bodyBytes(): int {
		return max(self::BASE_BODY_BYTES, self::bodyFor($this->bytes()));
	}

	/**
	 * @param int $bytes decoded size
	 * @return int body that carries it: the base64 text, some slashes escaped by the client, and the envelope
	 */
	private static function bodyFor(int $bytes): int {
		$encoded = intdiv($bytes + 2, 3) * 4;
		return $encoded + intdiv($encoded, 32) + self::ENVELOPE_BYTES;
	}

	/**
	 * @param int $body request body PHP accepts, in bytes
	 * @return int largest decoded size whose {@see self::bodyFor()} fits in it, 0 when none does
	 */
	private static function fitting(int $body): int {
		return max(0, intdiv(intdiv(max(0, $body - self::ENVELOPE_BYTES) * 32, 33), 4) * 3 - 3);
	}
}
