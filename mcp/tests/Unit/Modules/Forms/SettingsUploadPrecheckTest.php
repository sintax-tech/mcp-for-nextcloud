<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Creation\UploadFolderPrecheck;
use OCA\Mcp\Modules\Forms\Presentation\SettingsMessages;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;

/** Verifies that the adapted title precheck never calls a native move on ambiguous upload paths. */
final class SettingsUploadPrecheckTest extends TestCase {
	public function testOneExistingFolderIsBoundToTheNormalizedDestination(): void {
		$folder = $this->createStub(Folder::class);
		$folder->method('getId')->willReturn(71);
		$folder->method('getName')->willReturn('8 - Original');
		$folder->method('getEtag')->willReturn('unchanged');
		self::assertSame(['id' => 71, 'name' => '8 - Original', 'destination' => '8 - Updated', 'etag' => 'unchanged'],
			(new UploadFolderPrecheck())->existing($this->paths([$folder]), $this->form(), 'Updated'));
	}

	public function testMultipleFoldersAndAnOccupiedDestinationAreRefused(): void {
		$folder = $this->createStub(Folder::class);
		$folder->method('getName')->willReturn('8 - Original');
		$occupied = $this->createStub(Folder::class);
		$occupied->method('nodeExists')->willReturn(true);
		foreach ([$this->paths([$folder, $folder]), $this->paths([$folder], $occupied)] as $paths) {
			try {
				(new UploadFolderPrecheck())->existing($paths, $this->form(), 'Updated');
				self::fail('An ambiguous upload folder was admitted');
			} catch (ToolFailure $error) {
				self::assertSame(SettingsMessages::uploads(), $error->getMessage());
			}
		}
	}

	private function form(): object {
		return new class {
			public string $title = 'Original';
			public function getId(): int { return 8; }
			public function getOwnerId(): string { return 'alice'; }
			public function setTitle(string $title): void { $this->title = $title; }
		};
	}

	private function paths(array $folders, ?Folder $parent = null): object {
		return new class($folders, $parent ?? $this->createStub(Folder::class)) {
			public function __construct(private array $folders, private Folder $parent) {}
			public function getAllFormFoldersById(int $formId, string $owner): array { return $this->folders; }
			public function getFormUploadedFilesFolderPath(object $form): string { return 'Forms/8 - ' . $form->title; }
			public function getFormsFolder(string $owner): Folder { return $this->parent; }
		};
	}
}
