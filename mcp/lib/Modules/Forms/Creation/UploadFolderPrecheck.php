<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Creation;

use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use OCA\Mcp\Modules\Forms\Presentation\CreateFormMessages;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Reads exactly the native title helper's universe, without projecting Files data or creating directories. */
class UploadFolderPrecheck {
	/** Refuses detected coincidences or unavailable safety reads after S0; does not close the accepted race.
	 * @param CreateFormContext $context Native graph and exact pin.
	 * @param int $id Newly observed form identity.
	 * @param string $uid Actor, already verified to own this new form.
	 * @return void
	 * @throws ToolFailure Generic partial refusal without filenames, counts or folder identifiers.
	 */
	public function assertClear(CreateFormContext $context, int $id, string $uid): void {
		if (!(FormsVersionProfiles::get($context->version)['titleFolderSync'] ?? false)) { return; }
		try {
			if ($context->paths->getAllFormFoldersById($id, $uid) !== []) { throw new \RuntimeException('Title stage not admitted'); }
		} catch (\Throwable $error) { throw new ToolFailure(CreateFormMessages::precheck(), 0, $error); }
	}
	/**
	 * Checks the same native folder universe as the creation precheck, allowing one safe existing upload folder.
	 * @return array{id:?int,name:?string,destination:string,etag:?string} Technical evidence bound to the plan, never projected.
	 */
	public function existing(object $paths, object $form, string $title): array {
		try {
			$owner = $form->getOwnerId();
			$folders = $paths->getAllFormFoldersById($form->getId(), $owner);
			if (count($folders) > 1) {
				throw new \UnexpectedValueException();
			}
			$copy = clone $form;
			$copy->setTitle($title);
			$parts = explode('/', $paths->getFormUploadedFilesFolderPath($copy));
			$destination = end($parts);
			$source = reset($folders) ?: null;
			if ($source !== null) {
				$parent = $paths->getFormsFolder($owner);
				if ($parent === null || $source->isMounted() || $source->isShared()
					|| ($source->getName() !== $destination && $parent->nodeExists($destination))) {
					throw new \UnexpectedValueException();
				}
			}
			return ['id' => $source?->getId(), 'name' => $source?->getName(), 'destination' => $destination, 'etag' => $source?->getEtag()];
		} catch (\Throwable $error) {
			throw new ToolFailure(\OCA\Mcp\Modules\Forms\Presentation\SettingsMessages::uploads(), 0, $error);
		}
	}
}
