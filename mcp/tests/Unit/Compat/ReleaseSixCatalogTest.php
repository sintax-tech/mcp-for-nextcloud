<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Compat;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Files\Tools\HashFile;
use OCA\Mcp\Modules\Files\Tools\OfficeDocxReplace;
use OCA\Mcp\Modules\Files\Tools\SetXlsxCells;
use OCA\Mcp\Modules\Files\Tools\{ImportAttachment, ReplaceWithAttachment};
use OCA\Mcp\Modules\Tasks\Tools\{CreateTask, EditTask};
use OCA\Mcp\Modules\Notifications\Tools\SendNotification;
use OCA\Mcp\Modules\Deck\Tools\{CloneCard, CreateCard, EditCard};
use OCA\Mcp\Modules\Calendar\Tools\{CreateEvent, UpdateEvent};
use OCA\Mcp\Modules\Mail\Tools\{ListTags, ReplyMessage, SetTags, SearchMessages, SendDraft};
use PHPUnit\Framework\TestCase;

/** Every integrated 1.6.0 tool/argument is accounted for without broadening the legacy grant allowance. */
final class ReleaseSixCatalogTest extends TestCase {
	/** @return void Mail tag reads reuse read; tag writes need their denied opt-in as well. */
	public function testMailTagsUseReadAndTheDeniedTagsOptIn(): void {
		self::assertSame('read', ListTags::definition()->operation);
		self::assertArrayHasKey('tag', (array)SearchMessages::definition()->inputSchema['properties']);
		self::assertSame('tags', SetTags::definition()->operation);
		self::assertSame(['message_id' => 'read'], SetTags::definition()->argumentGrants);
		self::assertFalse(GrantPolicy::defaultGranted('mail', 'tags'));
	}

	/** @return void Tools that reuse grants must not introduce fictitious cells into the upgrade matrix. */
	public function testHashTaskAlarmsAndDeckCloneUseOnlyExistingOperations(): void {
		$hash = HashFile::definition();
		self::assertSame(['files_hash', 'files', 'read'], [$hash->name, $hash->module, $hash->operation]);
		self::assertSame([], $hash->argumentGrants);
		foreach ([CreateTask::class => 'create', EditTask::class => 'edit'] as $class => $operation) {
			$tool = $class::definition();
			self::assertSame(['tasks', $operation], [$tool->module, $tool->operation]);
			self::assertSame('array', ((array)$tool->inputSchema['properties'])['alarms']['type']);
			self::assertNotContains('alarms', $tool->inputSchema['required']);
			self::assertSame([], $tool->argumentGrants);
		}
		$clone = CloneCard::definition();
		self::assertSame(['deck_clone_card', 'deck', 'create'], [$clone->name, $clone->module, $clone->operation]);
		self::assertSame(['cardId', 'stackId', 'confirm_shared'], array_keys((array)$clone->inputSchema['properties']));
		self::assertStringContainsString('color', $clone->description);
		// DC-64 copies the source color; it introduced no color argument on existing card writes.
		foreach ([CreateCard::class, EditCard::class] as $class) { self::assertArrayNotHasKey('color', (array)$class::definition()->inputSchema['properties']); }
		self::assertTrue(GrantPolicy::inCatalog('deck', 'labels'));
		self::assertTrue(GrantPolicy::inCatalog('deck', 'edit'));
	}

	/** @return void Exactly the new notification operation and external-guests argument grant are denied opt-ins. */
	public function testNotificationAndExternalGuestsDeclareTheirDeniedOptIns(): void {
		$send = SendNotification::definition();
		self::assertSame(['notifications_send', 'notifications', 'send'], [$send->name, $send->module, $send->operation]);
		self::assertFalse($send->requiresConfirmation);
		self::assertFalse(GrantPolicy::defaultGranted('notifications', 'send'));
		foreach ([CreateEvent::class => 'create', UpdateEvent::class => 'edit'] as $class => $operation) {
			$tool = $class::definition();
			self::assertSame(['calendar', $operation], [$tool->module, $tool->operation]);
			self::assertSame('array', ((array)$tool->inputSchema['properties'])['external_guests']['type']);
			self::assertNotContains('external_guests', $tool->inputSchema['required']);
			self::assertSame('external_guests', $tool->argumentGrants['external_guests']);
		}
		self::assertFalse(GrantPolicy::defaultGranted('calendar', 'external_guests'));
	}

	/** @return void OF-0 adds files.office_edit, last in the files list and denied by default; the Office editors use it. */
	public function testOfficeEditIsTheLastFilesOperationAndDeniedByDefault(): void {
		self::assertSame(['office_edit', 'import_url'], array_slice(GrantCatalog::CATALOG['files'], -2));
		self::assertTrue(GrantPolicy::inCatalog('files', 'office_edit'));
		self::assertFalse(GrantPolicy::defaultGranted('files', 'office_edit'));
		$tool = \OCA\Mcp\Modules\Files\Tools\ReplacePptxText::definition();
		self::assertSame(['files_office_pptx_replace', 'files', 'office_edit'], [$tool->name, $tool->module, $tool->operation]);
		self::assertSame(['path', 'find', 'replace'], $tool->inputSchema['required']);
		self::assertSame(16384, ((array)$tool->inputSchema['properties'])['find']['maxLength']);
		self::assertSame(65536, ((array)$tool->inputSchema['properties'])['replace']['maxLength']);
	}
	/** @return void OF-1 publishes one DOCX write under the denied Office grant. */
	public function testDocxReplaceUsesOfficeEdit(): void {
		$tool = OfficeDocxReplace::definition();
		self::assertSame(['files_office_docx_replace', 'files', 'office_edit'], [$tool->name, $tool->module, $tool->operation]);
		self::assertSame(['path', 'find', 'replace'], $tool->inputSchema['required']);
		self::assertArrayHasKey('plan_state', $tool->inputSchema['properties']);
		self::assertSame('integer', $tool->inputSchema['properties']['occurrence']['type']);
	}

	/** @return void OF-2: files_office_xlsx_set_cells is admitted by files.office_edit alone in the registry, adds no argument grant, and checks files.edit itself. */
	public function testXlsxCellEditorIsAdmittedByOfficeEdit(): void {
		$tool = SetXlsxCells::definition();
		self::assertSame(['files_office_xlsx_set_cells', 'files', 'office_edit'], [$tool->name, $tool->module, $tool->operation]);
		self::assertSame([], $tool->argumentGrants);
		self::assertSame(['path', 'sheet', 'cells', 'etag', 'confirm_shared'], array_keys((array)$tool->inputSchema['properties']));
		self::assertSame(['path', 'sheet', 'cells'], $tool->inputSchema['required']);
		self::assertTrue(GrantPolicy::inCatalog('files', 'edit'));
	}

	/** @return void PM-76 uses one grant for every send and preserves reply in the catalog. */
	public function testSendDraftAndReplyUseSend(): void {
		$tool = SendDraft::definition();
		self::assertSame(['mail_send_draft', 'mail', 'send'], [$tool->name, $tool->module, $tool->operation]);
		self::assertSame(['draft_id'], $tool->inputSchema['required']);
		self::assertSame(['draft_id' => 'read'], $tool->argumentGrants);
		self::assertSame('send', ReplyMessage::definition()->operation);
	}

	/** @return void UP-65b adds files.import_url after office_edit, last in the files list and denied by default. */
	public function testImportUrlIsTheLastFilesOperationAndDeniedByDefault(): void {
		self::assertSame('import_url', GrantCatalog::CATALOG['files'][array_key_last(GrantCatalog::CATALOG['files'])]);
		self::assertTrue(GrantPolicy::inCatalog('files', 'import_url'));
		self::assertFalse(GrantPolicy::defaultGranted('files', 'import_url'));
	}

	/**
	 * @return void UP-65b/UP-65e publish two new tools under the denied files.import_url, each with its own second grant,
	 *     behind the attachment capability, announcing the OpenAI file argument; files_upload keeps its exact contract.
	 */
	public function testAttachmentToolsUseImportUrlWithTheirWriteGrant(): void {
		foreach ([ImportAttachment::class => ['files_import_attachment', 'create'], ReplaceWithAttachment::class => ['files_replace_with_attachment', 'edit']] as $class => [$name, $write]) {
			$tool = $class::definition();
			self::assertSame([$name, 'files', 'import_url', [$write]], [$tool->name, $tool->module, $tool->operation, $tool->grantAllOf]);
			self::assertSame(['files.attachment_import'], $tool->requires);
			self::assertSame(['openai/fileParams' => ['file']], $tool->meta);
			self::assertSame(['file', 'path'], $tool->inputSchema['required']);
			$file = $tool->inputSchema['properties']['file'];
			self::assertSame(['download_url', 'file_id'], $file['required']);
			self::assertSame(['download_url', 'file_id', 'mime_type', 'file_name'], array_keys($file['properties']));
			self::assertFalse($file['additionalProperties']);
			self::assertSame([], $tool->argumentGrants);
		}
		$upload = \OCA\Mcp\Modules\Files\Tools\UploadFile::definition();
		self::assertSame(['files_upload', 'create', [], [], []], [$upload->name, $upload->operation, $upload->grantAllOf, $upload->meta, $upload->requires]);
		self::assertSame(['path', 'size', 'confirm_shared'], array_keys($upload->inputSchema['properties']));
	}
}
