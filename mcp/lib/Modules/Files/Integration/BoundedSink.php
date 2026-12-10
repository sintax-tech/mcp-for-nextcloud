<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * The temporary destination of one attachment download, given to Nextcloud's HTTP client as its `sink`.
 *
 * The client writes each chunk as it arrives; a chunk that would take the total past the limit is refused by writing
 * nothing, and cURL stops the transfer on that short write (CURLE_WRITE_ERROR), so the limit holds while the response
 * is being received, whatever the headers announced. Bytes go to a PHP temporary stream that keeps at most
 * {@see self::MEMORY_BYTES} in memory and spills the rest to a temporary file PHP deletes when the stream is closed;
 * the attachment is never held whole in memory, and nothing is written to the Nextcloud data folder. The SHA-256 of
 * the accepted bytes is computed on the way in.
 */
final class BoundedSink implements StreamInterface {
	/** Bytes the temporary stream keeps in memory before it moves to a temporary file. */
	public const MEMORY_BYTES = 256 * 1024;

	/** @var resource|null */
	private $stream;
	private \HashContext $hash;
	private int $written = 0;
	private bool $exceeded = false;

	/** @param int $limit the most bytes this sink accepts */
	public function __construct(private int $limit) {
		$stream = fopen('php://temp/maxmemory:' . self::MEMORY_BYTES, 'w+b');
		if (!is_resource($stream)) {
			throw new RuntimeException('Temporary stream unavailable');
		}
		$this->stream = $stream;
		$this->hash = hash_init('sha256');
	}

	/** @return bool whether a chunk was refused because it would have passed the limit */
	public function exceeded(): bool {
		return $this->exceeded;
	}

	/** @return int bytes accepted */
	public function written(): int {
		return $this->written;
	}

	/** @return string SHA-256 of the bytes accepted, in hexadecimal; call once, after the transfer */
	public function sha256(): string {
		return hash_final($this->hash);
	}

	/**
	 * Hands the temporary stream over, rewound; the sink no longer owns it and the caller closes it.
	 *
	 * @return resource the bytes accepted
	 * @throws RuntimeException when the stream was already handed over or closed
	 */
	public function release() {
		$stream = $this->detach();
		if (!is_resource($stream) || !rewind($stream)) {
			throw new RuntimeException('Temporary stream unavailable');
		}
		return $stream;
	}

	/** {@inheritDoc} */
	public function write(string $string): int {
		if ($this->stream === null || $this->exceeded) {
			return 0;
		}
		$length = strlen($string);
		if ($length > $this->limit - $this->written) {
			$this->exceeded = true;
			return 0;
		}
		$done = fwrite($this->stream, $string);
		if ($done !== $length) {
			// A short write to the temporary file (a full disk) stops the transfer like the limit does.
			$this->exceeded = true;
			return 0;
		}
		hash_update($this->hash, $string);
		$this->written += $length;
		return $length;
	}

	/** @return string never the content: the sink is not read as text */
	public function __toString(): string {
		return '';
	}

	/** {@inheritDoc} */
	public function close(): void {
		$stream = $this->detach();
		if (is_resource($stream)) {
			fclose($stream);
		}
	}

	/** {@inheritDoc} */
	public function detach() {
		$stream = $this->stream;
		$this->stream = null;
		return $stream;
	}

	/** {@inheritDoc} */
	public function getSize(): ?int {
		return $this->written;
	}

	/** {@inheritDoc} */
	public function tell(): int {
		$position = $this->stream === null ? false : ftell($this->stream);
		if ($position === false) {
			throw new RuntimeException('Temporary stream unavailable');
		}
		return $position;
	}

	/** {@inheritDoc} */
	public function eof(): bool {
		return $this->stream === null || feof($this->stream);
	}

	/** {@inheritDoc} */
	public function isSeekable(): bool {
		return $this->stream !== null;
	}

	/** {@inheritDoc} */
	public function seek(int $offset, int $whence = SEEK_SET): void {
		if ($this->stream === null || fseek($this->stream, $offset, $whence) !== 0) {
			throw new RuntimeException('Temporary stream unavailable');
		}
	}

	/** {@inheritDoc} */
	public function rewind(): void {
		$this->seek(0);
	}

	/** {@inheritDoc} */
	public function isWritable(): bool {
		return $this->stream !== null && !$this->exceeded;
	}

	/** {@inheritDoc} */
	public function isReadable(): bool {
		return false;
	}

	/**
	 * @param int $length bytes asked for
	 * @return string never: the bytes leave the sink only through {@see self::release()}
	 * @throws RuntimeException always
	 */
	public function read(int $length): string {
		throw new RuntimeException('The attachment sink is not readable');
	}

	/**
	 * @return string never: the bytes leave the sink only through {@see self::release()}
	 * @throws RuntimeException always
	 */
	public function getContents(): string {
		throw new RuntimeException('The attachment sink is not readable');
	}

	/** {@inheritDoc} */
	public function getMetadata(?string $key = null) {
		return $key === null ? [] : null;
	}
}
