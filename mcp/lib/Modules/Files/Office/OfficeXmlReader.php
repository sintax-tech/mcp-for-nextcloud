<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use XMLReader;

/**
 * The streaming reader {@see OfficeXml::stream()} hands to its callback: an ordinary XMLReader that refuses a document
 * type node the moment it reaches one, so a DTD the byte checks missed never gets to declare or expand an entity.
 */
final class OfficeXmlReader extends XMLReader {
	/**
	 * @return bool whether a node was read
	 * @throws OfficeRefusal ({@see OfficeRefusal::DTD}) on a document type node
	 */
	public function read(): bool {
		return $this->refuseDocumentType(parent::read());
	}

	/**
	 * @param string|null $name local name of the next sibling to move to
	 * @return bool whether one was reached
	 * @throws OfficeRefusal ({@see OfficeRefusal::DTD}) on a document type node
	 */
	public function next(?string $name = null): bool {
		return $this->refuseDocumentType(parent::next($name));
	}

	/**
	 * @param bool $moved what the move answered
	 * @return bool the same answer
	 * @throws OfficeRefusal when the reader now stands on a document type node
	 */
	private function refuseDocumentType(bool $moved): bool {
		if ($moved && $this->nodeType === self::DOC_TYPE) {
			throw new OfficeRefusal(OfficeRefusal::DTD);
		}
		return $moved;
	}
}
