<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use OCP\Files\IAppData;
use OCP\Files\{NotFoundException, NotPermittedException};
use OCP\Files\SimpleFS\{ISimpleFile, ISimpleFolder};

/** App data of the Tables app with its one folder "import", both in this object. */
final class MemoryAppData implements IAppData, ISimpleFolder {
	/** @var array<string, array{content:string, time:int}> files by name */
	public array $files = [];
	/** @var list<string> names of every file made */
	public array $made = [];
	/** The folder is there; it is made otherwise. */
	public bool $exists = false;
	/** The server cannot write. */
	public bool $full = false;
	/** Files cannot be removed. */
	public bool $stuck = false;
	/** @var string|null what the storage keeps instead of the bytes it is given */
	public ?string $keeps = null;

	/** {@inheritDoc} */
	public function getFolder(string $name): ISimpleFolder {
		return $name === 'import' && $this->exists ? $this : throw new NotFoundException($name);
	}

	/** {@inheritDoc} */
	public function newFolder(string $path): ISimpleFolder {
		$this->exists = true;
		return $this->getFolder($path);
	}

	/** {@inheritDoc} */
	public function getDirectoryListing(): array {
		return array_map($this->getFile(...), array_keys($this->files));
	}

	/** {@inheritDoc} */
	public function fileExists(string $name): bool {
		return isset($this->files[$name]);
	}

	/** {@inheritDoc} */
	public function getFile(string $name): ISimpleFile {
		return isset($this->files[$name]) ? $this->file($name) : throw new NotFoundException($name);
	}

	/** {@inheritDoc} */
	public function newFile(string $name, $content = null): ISimpleFile {
		$this->made[] = $name;
		$this->files[$name] = ['content' => (string)$content, 'time' => time()];
		return $this->file($name);
	}

	/** {@inheritDoc} */
	public function getName(): string {
		return 'import';
	}

	/** {@inheritDoc} */
	public function delete(): void {
		throw new \LogicException('the folder is not to be removed');
	}

	/** @param string $name file @return ISimpleFile it */
	private function file(string $name): ISimpleFile {
		return new class($this, $name) implements ISimpleFile {
			/** @param MemoryAppData $data folder @param string $name name */
			public function __construct(private MemoryAppData $data, private string $name) {
			}

			/** {@inheritDoc} */
			public function getName(): string {
				return $this->name;
			}

			/** {@inheritDoc} */
			public function getSize(): int|float {
				return strlen($this->getContent());
			}

			/** {@inheritDoc} */
			public function getETag(): string {
				return md5($this->getContent());
			}

			/** {@inheritDoc} */
			public function getMTime(): int {
				return $this->data->files[$this->name]['time'];
			}

			/** {@inheritDoc} */
			public function getContent(): string {
				return $this->data->files[$this->name]['content'];
			}

			/** {@inheritDoc} */
			public function putContent($data): void {
				$this->data->files[$this->name]['content'] = $this->data->full ? throw new \RuntimeException('no space left') : $this->data->keeps ?? (string)$data;
			}

			/** {@inheritDoc} */
			public function delete(): void {
				if ($this->data->stuck) {
					throw new NotPermittedException($this->name);
				}
				unset($this->data->files[$this->name]);
			}

			/** {@inheritDoc} */
			public function getMimeType(): string {
				return 'application/octet-stream';
			}

			/** {@inheritDoc} */
			public function getExtension(): string {
				return pathinfo($this->name, PATHINFO_EXTENSION);
			}

			/** {@inheritDoc} */
			public function read() {
				return false;
			}

			/** {@inheritDoc} */
			public function write() {
				return false;
			}
		};
	}
}
