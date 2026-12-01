<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Mail;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\MailCards\{MailAttachmentSave, MailCardSource};
use OCA\Mcp\Platform\Meetings\MeetingMailRead;
use OCP\Server;

/** Observes real registered workflow ports in the existing disposable Mail actor, without replacing their readers. */
final class MailScopeActions {
	/**
	 * @param string $uid disposable actor authenticated by mail-actor.php
	 * @param array{messageId:int,path:string,effects?:bool} $in attachment source and disposable destination
	 * @return array<string,mixed> native admin candidates and results/refusals of actual workflow ports
	 */
	public static function run(string $uid, array $in): array {
		$meeting = Server::get(MeetingMailRead::class);
		$cards = Server::get(MailCardSource::class);
		$save = Server::get(MailAttachmentSave::class);
		$out = [
			'admin' => Server::get(NativeResourceEnumerator::class)->candidates($uid, 'mail', '', 1),
			'folders' => self::operation($uid, fn (): array => $meeting->folders($uid)),
			'search' => self::operation($uid, fn (): array => $meeting->search($uid, [])),
			'card' => self::operation($uid, fn (): array => $cards->read($uid, $in['messageId'], '2', 100)),
			'savePlan' => self::operation($uid, fn (): array => $save->planSave($uid, $in['messageId'], '2', $in['path'], false)),
		];
		if (($in['effects'] ?? false) === true) {
			$out['saveStep'] = self::operation($uid, fn (): object => $save->save($uid, $in['messageId'], '2', $in['path'], false));
		}
		return $out;
	}

	/** @param string $uid disposable actor @param Closure $call real port call @return mixed result, or the public refusal only */
	private static function operation(string $uid, Closure $call): mixed {
		try { return Server::get(GrantPolicy::class)->within($uid, $call); }
		catch (ToolFailure $e) { return ['refused' => $e->getMessage()]; }
	}
}
