<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use RuntimeException;

/** Disposable HTTPS origin with its own trust root and an HTTP/1.1 wire fixture. */
final class AttachmentTlsOrigin {
	public const HOST = 'attachment.invalid';
	public const BYTES = "synthetic attachment\0\xff\r\n";
	public const LIMIT = 8192;

	/** @var resource|null */
	private $process = null;
	/** @var array<int, resource> */
	private array $pipes = [];
	private string $base;
	public readonly string $certificate;
	public readonly int $port;

	public function __construct(string $scenario) {
		$base = tempnam(sys_get_temp_dir(), 'mcp-attachment-');
		if ($base === false) {
			throw new RuntimeException('Cannot allocate the test TLS certificate');
		}
		$this->base = $base;
		$this->certificate = $base . '.crt';
		try {
			$this->certify();
			$this->process = proc_open(
				[PHP_BINARY, __DIR__ . '/attachment-tls-origin.php', $this->certificate, $base . '.key', $scenario],
				[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
				$this->pipes,
			);
			if (!is_resource($this->process)) {
				throw new RuntimeException('Cannot start the test TLS origin');
			}
			stream_set_timeout($this->pipes[1], 5);
			$port = (int)fgets($this->pipes[1]);
			if ($port <= 0) {
				throw new RuntimeException('The test TLS origin did not report its port');
			}
			$this->port = $port;
		} catch (\Throwable $e) {
			$this->close();
			throw $e;
		}
	}

	public function close(): void {
		if (is_resource($this->process)) {
			proc_terminate($this->process);
			foreach ($this->pipes as $pipe) {
				fclose($pipe);
			}
			proc_close($this->process);
		}
		foreach ([$this->base, $this->certificate, $this->base . '.key'] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
	}

	private function certify(): void {
		file_put_contents($this->base, "[req]\ndistinguished_name=dn\n[dn]\n[tls]\nsubjectAltName=DNS:" . self::HOST . "\n");
		$options = ['config' => $this->base, 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'tls'];
		$key = openssl_pkey_new($options);
		$request = $key === false ? false : openssl_csr_new(['commonName' => self::HOST], $key, $options);
		$certificate = $request === false ? false : openssl_csr_sign($request, null, $key, 1, $options);
		if ($certificate === false
			|| !openssl_x509_export_to_file($certificate, $this->certificate)
			|| !openssl_pkey_export_to_file($key, $this->base . '.key', null, $options)) {
			throw new RuntimeException('Cannot create the test TLS certificate');
		}
	}
}
