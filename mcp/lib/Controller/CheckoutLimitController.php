<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;

/**
 * Admin JSON API of the files_checkout upload limit, so it never needs occ. Admin-only and CSRF-protected by
 * Nextcloud's defaults. The limit is edited in whole MiB and stored in bytes under CheckoutService::MAX_BYTES_KEY;
 * the effective limit never exceeds PHP's post_max_size. The smaller limit of a file inside a call
 * ({@see InlineTransferLimit}) is edited in the same place, in whole KiB, and never exceeds the checkout limit.
 */
class CheckoutLimitController extends Controller {
	/** Bytes per MiB. */
	private const MIB = 1024 * 1024;
	/** Highest limit accepted, in MiB (100 GiB); far above any sensible php.ini, it only bounds the input. */
	public const MAX_MIB = 102400;
	/** Bytes per KiB. */
	private const KIB = 1024;
	/** Highest limit of a file inside a call accepted, in KiB. */
	public const MAX_INLINE_KIB = InlineTransferLimit::MAX_BYTES / self::KIB;

	public function __construct(
		string $appName,
		IRequest $request,
		private CheckoutService $checkout,
		private IConfig $config,
		private InlineTransferLimit $inline,
	) {
		parent::__construct($appName, $request);
	}

	/** @return JSONResponse the limit (see state()) */
	public function show(): JSONResponse {
		return new JSONResponse($this->state());
	}

	/**
	 * Body {mib: int}, a whole number of MiB from 1 to MAX_MIB, {inlineKib: int}, a whole number of KiB from 1 to
	 * MAX_INLINE_KIB, or both; a limit that is not sent keeps its value, and an explicit null is invalid.
	 *
	 * @return JSONResponse the new limits (see state()), or 400 without writing anything
	 */
	public function update(): JSONResponse {
		$mib = $this->request->getParam('mib');
		$kib = $this->request->getParam('inlineKib');
		$sent = array_intersect_key($this->request->getParams(), ['mib' => true, 'inlineKib' => true]);
		if ($sent === [] || in_array(null, $sent, true) || !self::within($mib, self::MAX_MIB) || !self::within($kib, self::MAX_INLINE_KIB)) {
			return new JSONResponse(['error' => 'Invalid request'], Http::STATUS_BAD_REQUEST);
		}
		if ($mib !== null) {
			$this->config->setAppValue($this->appName, CheckoutService::MAX_BYTES_KEY, (string)($mib * self::MIB));
		}
		if ($kib !== null) {
			$this->config->setAppValue($this->appName, InlineTransferLimit::KEY, (string)($kib * self::KIB));
		}
		return new JSONResponse($this->state());
	}

	/**
	 * @param mixed $value the value sent, null when absent
	 * @param int $maximum highest value accepted
	 * @return bool whether it is absent or a whole number from 1 to the maximum
	 */
	private static function within(mixed $value, int $maximum): bool {
		return $value === null || (is_int($value) && $value >= 1 && $value <= $maximum);
	}

	/**
	 * @return array{configuredBytes:int, effectiveBytes:int, phpBytes:int, defaultBytes:int, inlineConfiguredBytes:int,
	 *     inlineEffectiveBytes:int, inlineMaxBytes:int} sizes in bytes; phpBytes 0 = unlimited
	 */
	private function state(): array {
		return [
			'configuredBytes' => $this->checkout->configuredMaxBytes(),
			'effectiveBytes' => $this->checkout->maxBytes(),
			'phpBytes' => $this->checkout->phpMaxBytes(),
			'defaultBytes' => CheckoutService::DEFAULT_MAX_BYTES,
			'inlineConfiguredBytes' => $this->inline->configured(),
			'inlineEffectiveBytes' => $this->inline->bytes(),
			'inlineMaxBytes' => InlineTransferLimit::MAX_BYTES,
		];
	}
}
