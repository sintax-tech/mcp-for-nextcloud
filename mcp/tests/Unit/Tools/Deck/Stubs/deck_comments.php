<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Deck\AppInfo {
	/** Deck's native comments collection name. */
	class Application {
		public const COMMENT_ENTITY_TYPE = 'deckCard';
	}
}

namespace OCA\Deck {
	/** Deck returns this when the requested comment is missing or belongs to a different card. */
	class NotFoundException extends \RuntimeException {}
}

namespace OCA\Deck\Service {
	use OCP\AppFramework\Http\DataResponse;

	/** Native signature double for the NC34/35 Deck service. */
	class CommentService {
		/** @param int $cardId Native card. @param string $message Text to create. @param int $replyTo Parent or 0.
		 * @return DataResponse Created comment. */
		public function create(int $cardId, string $message, int $replyTo = 0): DataResponse {
			throw new \LogicException('Stub: expected a PHPUnit mock.');
		}

		/** @param int $cardId Native card. @param int $commentId Comment identity. @param string $message New text.
		 * @return DataResponse Updated comment. */
		public function update(int $cardId, int $commentId, string $message): DataResponse {
			throw new \LogicException('Stub: expected a PHPUnit mock.');
		}

		/** @param int $cardId Native card. @param int $commentId Comment identity. @return DataResponse Empty result. */
		public function delete(int $cardId, int $commentId): DataResponse {
			throw new \LogicException('Stub: expected a PHPUnit mock.');
		}

		/** @param int $cardId Native card. @param int $commentId Comment identity. @return array Formatted native row. */
		public function getFormatted(int $cardId, int $commentId): array {
			throw new \LogicException('Stub: expected a PHPUnit mock.');
		}
	}
}
