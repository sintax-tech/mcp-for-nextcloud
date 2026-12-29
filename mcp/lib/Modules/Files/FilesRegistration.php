<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files;

use OCA\Mcp\Mcp\Resources\FileTextResource;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Platform\Dav\MetadataServer;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/** Registers the protected file creation, replacement and overwrite ports, the lazy Files resource text port, the embedded DAV server for comments and system tags, the Files protection DAV listener and the attachment import probe. */
final class FilesRegistration implements ModuleRegistration {
	/** @param IRegistrationContext $context app registration context @return void */
	public function register(IRegistrationContext $context): void {
		$context->registerService(\OCA\Mcp\Mcp\Confirmation\PrivateCreationBoundary::class, static fn (ContainerInterface $c): \OCA\Mcp\Mcp\Confirmation\PrivateCreationBoundary => $c->get(Integration\PrivateFileCreation::class));
		$context->registerService(\OCA\Mcp\Platform\FileAccess\AttachmentFiles::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\FileAccess\AttachmentFiles => $c->get(Reading\FilesAttachmentSource::class));
		$context->registerService(\OCA\Mcp\Platform\FileAccess\FileHold::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\FileAccess\FileHold => $c->get(Reading\HeldFile::class));
		$context->registerService(\OCA\Mcp\Platform\FileAccess\NewFileDestination::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\FileAccess\NewFileDestination => $c->get(Creation\ProtectedFileDestination::class));
		$context->registerService(\OCA\Mcp\Platform\FileAccess\FileReplacement::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\FileAccess\FileReplacement => $c->get(Editing\ProtectedFileReplacement::class));
		$context->registerService(\OCA\Mcp\Platform\FileAccess\ContentOverwrite::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\FileAccess\ContentOverwrite => $c->get(Writing\UncopiedOverwrite::class));
		$context->registerService(FileTextResource::class, static fn (ContainerInterface $c): FileTextResource => $c->get(Extraction\ExtractedFileText::class));
		$context->registerService(MetadataServer::class, static fn (): MetadataServer => new Integration\EmbeddedMetadataDavServer());
		Integration\ProtectionDavListener::register($context);
		$context->registerService(\OCA\Mcp\Platform\Meetings\MeetingFileRead::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\Meetings\MeetingFileRead => new Reading\FilesMeetingRead(
			$c->get(\OCA\Mcp\Mcp\Tools\Discovery\ToolAccess::class),
			$c->get(Reading\ReadFileHandler::class),
			$c->get(Reading\MeetingFileLocator::class),
		));
	}
	/** @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> checks for the server and the requesting attachment client */
	public function probes(): array { return [Integration\AttachmentImportProbe::class]; }
}
