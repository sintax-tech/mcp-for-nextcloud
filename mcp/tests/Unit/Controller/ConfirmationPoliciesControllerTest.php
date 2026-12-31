<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Access\Policy\MembershipReader;
use OCA\Mcp\Controller\ConfirmationPoliciesController;
use OCA\Mcp\Mcp\Confirmation\ConfirmationPolicies;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** Admin endpoints expose invalid rows for removal and accept only supported policies. */
final class ConfirmationPoliciesControllerTest extends TestCase {
	/** @return void corrupt policy data remains visible and revocable */
	public function testInvalidPersistedPolicyCanBeListedAndRevoked(): void {
		$id = 'p0123456789abcdef';
		$key = ConfirmationPolicies::PREFIX . $id;
		$config = $this->createMock(IAppConfig::class);
		$config->method('getKeys')->with('mcp')->willReturn([$key, 'unrelated']);
		$config->method('getValueArray')->with('mcp', $key)->willThrowException(new AppConfigTypeConflictException());
		$config->expects(self::once())->method('deleteKey')->with('mcp', $key);
		$controller = $this->controller($config);
		self::assertSame([$id => null], (array)$controller->index()->getData()['policies']);
		self::assertSame(['revoked' => true], $controller->revoke($id)->getData());
	}

	/** @return void malformed IDs can be revoked without escaping the policy key namespace */
	public function testMalformedPolicyIdsCanBeRevoked(): void {
		$id = '../other-setting';
		$key = ConfirmationPolicies::PREFIX . $id;
		$config = $this->createMock(IAppConfig::class);
		$config->method('getKeys')->willReturn([$key, 'other-setting']);
		$config->expects(self::never())->method('getValueArray');
		$config->expects(self::once())->method('deleteKey')->with('mcp', $key);
		$controller = $this->controller($config, ['id' => $id]);
		self::assertSame([$id => null], (array)$controller->index()->getData()['policies']);
		self::assertSame(['revoked' => true], $controller->revokeById()->getData());
	}

	/** @return void payload must contain an actual string ID */
	public function testRevocationWithoutStringIdIsRejected(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::never())->method('deleteKey');
		self::assertSame(400, $this->controller($config, ['id' => []])->revokeById()->getStatus());
	}

	/** @return void protected operations cannot be configured */
	public function testUnsupportedOperationIsRejected(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::never())->method('setValueArray');
		self::assertSame(400, $this->controller($config, ['operation' => 'files_edit', 'users' => ['alice']])->create()->getStatus());
	}

	/** @return void successful create stores canonical input and returns the new ID and policy */
	public function testCreatesSupportedPolicy(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::once())->method('setValueArray')->with('mcp', self::stringStartsWith(ConfirmationPolicies::PREFIX),
			['operation' => 'notifications_send', 'users' => ['alice'], 'groups' => [], 'folder' => '', 'maxBytes' => 0, 'extensions' => []])->willReturn(true);
		$response = $this->controller($config, ['operation' => 'notifications_send', 'users' => ['alice']])->create();
		self::assertSame(201, $response->getStatus());
		self::assertMatchesRegularExpression('/\Ap[0-9a-f]{16}\z/', $response->getData()['id']);
		self::assertSame('notifications_send', $response->getData()['policy']->operation);
	}

	/** @param array<string,mixed> $params request body */
	private function controller(IAppConfig $config, array $params = []): ConfirmationPoliciesController {
		$request = $this->createStub(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(static fn (string $key) => $params[$key] ?? null);
		return new ConfirmationPoliciesController('mcp', $request,
			new ConfirmationPolicies($config, $this->createStub(IUserManager::class), $this->createStub(MembershipReader::class)));
	}
}
