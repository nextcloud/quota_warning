<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\QuotaWarning\Tests;

use OCA\QuotaWarning\SettingsForm;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class SettingsFormTest extends \Test\TestCase {
	protected IAppConfig&MockObject $appConfig;
	protected IGroupManager&MockObject $groupManager;
	protected SettingsForm $form;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->form = new SettingsForm(
			$this->appConfig,
			$this->createMock(IL10N::class),
			$this->groupManager,
		);
	}

	public static function dataSetAdminGroups(): array {
		return [
			'JSON list from the settings page' => ['["admin","support"]', ['admin', 'support']],
			'unknown groups are dropped' => ['["unknown","support"]', ['support']],
			'empty selection' => ['[]', []],
			'invalid values' => ['[1,["admin"],"admin"]', ['admin']],
			'not a list' => ['admin', []],
		];
	}

	#[DataProvider('dataSetAdminGroups')]
	public function testSetAdminGroups(mixed $value, array $expected): void {
		$this->groupManager->method('groupExists')
			->willReturnCallback(static fn (string $gid): bool => $gid !== 'unknown');

		$this->appConfig->expects($this->once())
			->method('setAppValueArray')
			->with('admin_groups', $expected);

		$this->form->setValue('admin_groups', $value, $this->createMock(IUser::class));
	}

	public static function dataSetNumber(): array {
		return [
			['quota_cap', 500, true],
			['quota_cap', -1, false],
			['info_percentage', 85, true],
			['info_percentage', 101, false],
		];
	}

	#[DataProvider('dataSetNumber')]
	public function testSetNumber(string $fieldId, int $value, bool $stored): void {
		$this->appConfig->expects($stored ? $this->once() : $this->never())
			->method('setAppValueInt')
			->with($fieldId, $value);

		$this->form->setValue($fieldId, $value, $this->createMock(IUser::class));
	}

	public function testGetAdminGroupsDefaultsToAdmins(): void {
		$this->appConfig->method('getAppValueArray')
			->willReturnArgument(1);

		$this->assertSame('["admin"]', $this->form->getValue('admin_groups', $this->createMock(IUser::class)));
	}
}
