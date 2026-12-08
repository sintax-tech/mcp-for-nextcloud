<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use OCP\ITempManager;
use ZipArchive;

/**
 * Opens OOXML packages from bytes and writes a package back with only the changed parts replaced.
 *
 * The bytes are the ones the native node gave; they only pass through a temporary file of the server's own temp
 * manager, removed when the package closes. An OLE compound file (the container of an encrypted or password-protected
 * Office document) is refused before ZipArchive sees it.
 */
final class OfficePackages {
	/** Signature of an OLE compound file: what Office writes for an encrypted or password-protected document. */
	private const CFB = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

	/** @param ITempManager $temp the server's temporary files */
	public function __construct(private ITempManager $temp) {
	}

	/**
	 * @param string $bytes the whole file, within the read ceiling
	 * @return OfficePackage the open package; the caller closes it
	 * @throws OfficeRefusal when the file is encrypted, not a zip, or past a ceiling
	 */
	public function open(string $bytes): OfficePackage {
		if (str_starts_with($bytes, self::CFB)) {
			throw new OfficeRefusal(OfficeRefusal::ENCRYPTED);
		}
		$path = $this->file($bytes);
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			@unlink($path);
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'zip');
		}
		try {
			return new OfficePackage($zip, $path, static function () use ($path): void {
				@unlink($path);
			});
		} catch (\Throwable $error) {
			@$zip->close();
			@unlink($path);
			throw $error;
		}
	}

	/**
	 * A new package with the changed parts replaced and every other part kept: same names, same order, same content
	 * byte for byte, same compression method and modification time. Nothing is written to Files here.
	 *
	 * @param OfficePackage $package the original, open
	 * @param array<string,string> $changes new content per existing part name
	 * @return string the bytes of the new package
	 * @throws OfficeRefusal when a change names a part the package does not hold
	 * @throws \RuntimeException when the archive cannot be written
	 */
	public function rewrite(OfficePackage $package, array $changes): string {
		$names = array_column($package->entries(), 'name');
		foreach (array_keys($changes) as $name) {
			if (!in_array($name, $names, true)) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'unknown part ' . $name);
			}
		}
		$path = $this->file('');
		@unlink($path);
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
			throw new \RuntimeException('cannot create package');
		}
		try {
			foreach ($package->entries() as $index => $entry) {
				$content = $changes[$entry['name']] ?? $package->part($entry['name']);
				if (!$zip->addFromString($entry['name'], $content)
					|| !$zip->setCompressionIndex($index, $entry['method'] === ZipArchive::CM_STORE ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE)
					|| !$zip->setMtimeIndex($index, $entry['mtime'])) {
					throw new \RuntimeException('cannot add part');
				}
			}
			if (!$zip->close()) {
				throw new \RuntimeException('cannot write package');
			}
			$bytes = file_get_contents($path);
			if (!is_string($bytes)) {
				throw new \RuntimeException('cannot read package');
			}
			return $bytes;
		} finally {
			@unlink($path);
		}
	}

	/**
	 * @param string $bytes content of the temporary file
	 * @return string its path
	 * @throws \RuntimeException when the server gives no temporary file
	 */
	private function file(string $bytes): string {
		$path = $this->temp->getTemporaryFile('.zip');
		if ($path === false || file_put_contents($path, $bytes) === false) {
			throw new \RuntimeException('no temp file');
		}
		return $path;
	}
}
