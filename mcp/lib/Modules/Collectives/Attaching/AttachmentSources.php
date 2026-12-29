<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\{AttachmentFiles, CommonMessages, NodeAccess};

/** The approved source of an attachment, read once and looked at again right before anything is written because of it. */
final class AttachmentSources {
	/** @param AttachmentFiles $files Files-read gate */
	public function __construct(private AttachmentFiles $files) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $source approved source
	 * @param int $limit byte ceiling of one copy
	 * @return string its content
	 * @throws SourceUnavailable when it can no longer be read as approved
	 */
	public function content(string $uid, array $source, int $limit): string {
		return self::read(fn (): array => $this->files->contents($uid, [$source], $limit))[0];
	}

	/**
	 * The last look, for the caller to run under the page lock: grant, scope, exclusions, download permission and
	 * revision.
	 *
	 * @param string $uid authenticated actor
	 * @param array<string,mixed> $source approved source
	 * @throws SourceUnavailable when it is no longer the approved one
	 */
	public function assertUnchanged(string $uid, array $source): void {
		if (self::read(fn (): array => $this->files->inspect($uid, [$source['path']])) !== [$source]) {
			throw new SourceUnavailable(CommonMessages::notFound());
		}
	}

	/**
	 * @template T
	 * @param \Closure(): T $read one protected read of a source
	 * @return T
	 * @throws SourceUnavailable when the source refuses it
	 */
	private static function read(\Closure $read): mixed {
		try {
			return NodeAccess::run($read);
		} catch (ToolFailure $failure) {
			throw new SourceUnavailable($failure->getMessage());
		}
	}
}
