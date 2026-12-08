<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tools;

use OCA\Mcp\Mcp\Tools\{WriteTool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailSchema;
use OCA\Mcp\Modules\Mail\Replying\ReplyMessageHandler;
use OCA\Mcp\Modules\Mail\Replying\ReplyMessagePreview;

/** Publishes `mail_reply_message`: the default-denied reply, which exists only with the Mail reply capability. */
final class ReplyMessage implements WriteTool {
	/**
	 * @param ReplyMessageHandler $work confirmed effect
	 * @param ReplyMessagePreview $plans effect-free preview
	 */
	public function __construct(private ReplyMessageHandler $work, private ReplyMessagePreview $plans) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return MailSchema::definition('mail_reply_message', 'reply', MailReplyMessages::TOOL, [
			'message_id' => MailSchema::id('Id of the message to answer, from a listing, a search or a thread.'),
			'reply_all' => MailSchema::boolean('Also answer the other recipients of the message (its To and Cc, never its Bcc). Default false: only the Reply-To, or the sender.'),
			'cc' => MailSchema::recipients('Copy recipients added to the reply: plain addresses such as name@example.com, without display names; omit for none.'),
			'bcc' => MailSchema::recipients('Blind copy recipients added to the reply, given to the SMTP server only: plain addresses such as name@example.com, without display names; omit for none.'),
			'subject' => MailSchema::subject(),
			'body' => MailSchema::body('Text of the reply, plain text. The original message is not quoted.'),
			'plan_state' => MailSchema::planState(),
			'attachments' => MailSchema::attachmentPaths(),
		], ['message_id', 'body'], null, ['mail.reply']);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->work->handle($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($arguments, $context->userId);
	}
}
