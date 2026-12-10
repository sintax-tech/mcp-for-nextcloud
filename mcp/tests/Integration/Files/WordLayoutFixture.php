<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;
/** Word layout markup shared by the native HTTP integration and the DOCX regression tests. */
final class WordLayoutFixture {
	private const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" mc:Ignorable="w14"';
	/** @return string Main Word story with paragraph tabs and anchored drawing text. */
	public static function document(): string {
		return '<w:document ' . self::NS . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:body>'
			. '<w:p w14:paraId="01ABCDEF"><w:pPr><w:tabs><w:tab w:val="left" w:pos="720"/></w:tabs></w:pPr>'
			. '<w:r><w:rPr><w:b/></w:rPr><w:t>Jaworski</w:t></w:r><w:proofErr w:type="spellEnd"/>'
			. '<w:r><w:t xml:space="preserve"> Ltda</w:t></w:r>'
			. '<w:r><w:drawing><wp:inline><wp:extent cx="914400" cy="457200"/><wp:docPr id="1" name="Shape"/><a:graphic><a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><a:p><a:r><a:t>Shape caption</a:t></a:r></a:p></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>'
			. '</w:p><w:sectPr><w:footerReference w:type="default" r:id="rFooter"/></w:sectPr></w:body></w:document>';
	}
	/** @return string Footer with two tab stops and real tab characters between runs. */
	public static function footer(): string {
		return '<w:ftr ' . self::NS . '><w:p><w:pPr><w:tabs><w:tab w:val="center" w:pos="4320"/>'
			. '<w:tab w:val="right" w:pos="8640"/></w:tabs></w:pPr>'
			. '<w:r><w:t>Confidential</w:t><w:tab/><w:t>Page</w:t><w:tab/><w:t>1</w:t></w:r></w:p></w:ftr>';
	}
}
