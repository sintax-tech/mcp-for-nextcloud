<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files;

/** Files tools in their existing discovery order. */
final class FilesToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> ordered public tools */
	public const TOOLS = [
		Tools\ListFiles::class,
		Tools\SearchFiles::class,
		Tools\TreeFiles::class,
		Tools\Mkdir::class,
		Tools\CopyFile::class,
		Tools\MoveFile::class,
		Tools\MoveBatch::class,
		Tools\UndoBatch::class,
		Tools\ReadFile::class,
		Tools\EditFile::class,
		Tools\ReplaceFile::class,
		Tools\CheckoutFile::class,
		Tools\ListVersions::class,
		Tools\ReadVersion::class,
		Tools\RestoreVersion::class,
		Tools\ViewImage::class,
		Tools\ViewImages::class,
		Tools\SearchImages::class,
		Tools\ListShares::class,
		Tools\ShareFile::class,
		Tools\UnshareFile::class,
		Tools\UploadFile::class,
		Tools\CreateFile::class,
		Tools\DeleteFile::class,
		Tools\ListTags::class,
		Tools\ReadComments::class,
		Tools\SetTag::class,
		Tools\AddComment::class,
		Tools\ListVisibleTags::class,
		Tools\SearchByTag::class,
		Tools\ListFavorites::class,
		Tools\SetFavorite::class,
		Tools\HashFile::class,
		Tools\OfficeDocxReplace::class,
		Tools\ReplacePptxText::class,
		Tools\SetXlsxCells::class,
		Tools\ImportAttachment::class,
		Tools\ReplaceWithAttachment::class,
		Tools\UploadBase64::class,
		Tools\ReplaceBase64::class,
		Tools\DownloadFile::class,
	];
	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'files_mkdir' => false,
		'files_copy' => [['kind' => 'file', 'id' => 'idAfter']],
		'files_move' => [['kind' => 'file', 'id' => 'idAfter']],
		'files_move_batch' => false,
		'files_undo_batch' => false,
		'files_edit' => [['kind' => 'file', 'id' => 'fileId']],
		'files_replace' => [['kind' => 'file', 'id' => 'fileId']],
		'files_checkout' => false,
		'files_version_restore' => [['kind' => 'file', 'id' => 'fileId']],
		'files_share' => false,
		'files_unshare' => false,
		'files_upload' => false,
		'files_create' => [['kind' => 'file', 'id' => 'fileId']],
		'files_delete' => false,
		'files_set_tag' => false,
		'files_add_comment' => false,
		'files_set_favorite' => false,
		'files_office_docx_replace' => [['kind' => 'file', 'id' => 'fileId']],
		'files_office_pptx_replace' => [['kind' => 'file', 'id' => 'fileId']],
		'files_office_xlsx_set_cells' => [['kind' => 'file', 'id' => 'fileId']],
		'files_import_attachment' => [['kind' => 'file', 'id' => 'fileId']],
		'files_replace_with_attachment' => [['kind' => 'file', 'id' => 'fileId']],
		'files_upload_base64' => [['kind' => 'file', 'id' => 'fileId']],
		'files_replace_base64' => [['kind' => 'file', 'id' => 'fileId']],
	];

	/** Static catalog only. */
	private function __construct() {
	}
}
