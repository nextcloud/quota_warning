<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\QuotaWarning\Tests;

use OCA\QuotaWarning\AppInfo\Application;
use OCA\QuotaWarning\CheckQuota;
use OCA\QuotaWarning\Job\User;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\FileInfo;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class CheckQuotaTest extends \Test\TestCase {
	protected IAppConfig&MockObject $appConfig;
	protected IUserConfig&MockObject $userConfig;
	protected ISetupManager&MockObject $setupManager;
	protected LoggerInterface&MockObject $logger;
	protected IMailer&MockObject $mailer;
	protected IFactory&MockObject $l10nFactory;
	protected IUserManager&MockObject $userManager;
	protected IJobList&MockObject $jobList;
	protected IManager&MockObject $notificationManager;
	protected IGroupManager&MockObject $groupManager;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->setupManager = $this->createMock(ISetupManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mailer = $this->createMock(IMailer::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->notificationManager = $this->createMock(IManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
	}

	/**
	 * @param list<non-empty-string> $methods
	 */
	protected function getCheckQuota(array $methods = ['getRelativeQuotaUsage']): CheckQuota&MockObject {
		return $this->getMockBuilder(CheckQuota::class)
			->setConstructorArgs([
				$this->appConfig,
				$this->logger,
				$this->mailer,
				$this->l10nFactory,
				$this->userManager,
				$this->jobList,
				$this->notificationManager,
				$this->userConfig,
				$this->setupManager,
				$this->groupManager,
			])
			->onlyMethods($methods)
			->getMock();
	}

	protected function getNotificationMock(): INotification&MockObject {
		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();
		return $notification;
	}

	public function testCheckRemovesJobOfDeletedUser(): void {
		$checkQuota = $this->getCheckQuota();

		$this->userManager->expects($this->once())
			->method('userExists')
			->with('deleted')
			->willReturn(false);

		$this->jobList->expects($this->once())
			->method('remove')
			->with(User::class, ['uid' => 'deleted']);

		$checkQuota->expects($this->never())
			->method('getRelativeQuotaUsage');
		$this->notificationManager->expects($this->never())
			->method('notify');
		$this->mailer->expects($this->never())
			->method('send');

		$checkQuota->check('deleted');
	}

	public function testCheckClearsWarningWhenBelowThreshold(): void {
		$checkQuota = $this->getCheckQuota();

		$this->userManager->expects($this->once())
			->method('userExists')
			->with('user')
			->willReturn(true);

		$checkQuota->expects($this->once())
			->method('getRelativeQuotaUsage')
			->with('user')
			->willReturn(42.0);

		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnArgument(1);

		$this->notificationManager->expects($this->once())
			->method('createNotification')
			->willReturn($this->getNotificationMock());
		$this->notificationManager->expects($this->once())
			->method('markProcessed');
		$this->notificationManager->expects($this->never())
			->method('notify');
		$this->mailer->expects($this->never())
			->method('send');

		$checkQuota->check('user');
	}

	public function testCheckWarnsUser(): void {
		$checkQuota = $this->getCheckQuota();

		$this->userManager->expects($this->once())
			->method('userExists')
			->with('user')
			->willReturn(true);
		$this->userManager->expects($this->never())
			->method('get');

		$checkQuota->expects($this->once())
			->method('getRelativeQuotaUsage')
			->with('user')
			->willReturn(97.0);

		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnArgument(1);
		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->willReturn(false);
		$this->userConfig->expects($this->any())
			->method('getValueString')
			->willReturn('');

		$this->notificationManager->expects($this->exactly(2))
			->method('createNotification')
			->willReturn($this->getNotificationMock());
		$this->notificationManager->expects($this->once())
			->method('notify');
		$this->mailer->expects($this->never())
			->method('send');

		$checkQuota->check('user');
	}

	public function testCheckKeepsLastWarningDateWhenNotWarningAgain(): void {
		$checkQuota = $this->getCheckQuota();

		$this->userManager->expects($this->once())
			->method('userExists')
			->with('user')
			->willReturn(true);

		$checkQuota->expects($this->once())
			->method('getRelativeQuotaUsage')
			->with('user')
			->willReturn(97.0);

		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnArgument(1);
		$this->userConfig->expects($this->any())
			->method('getValueString')
			->willReturn((new \DateTime('-1 day'))->format(\DateTimeInterface::ATOM));

		$this->notificationManager->expects($this->never())
			->method('notify');
		$this->userConfig->expects($this->never())
			->method('setValueString');

		$checkQuota->check('user');
	}

	public function testCheckNotifiesGroups(): void {
		$checkQuota = $this->getCheckQuota();

		$this->userManager->method('userExists')
			->willReturn(true);
		$checkQuota->method('getRelativeQuotaUsage')
			->willReturn(97.0);

		$this->appConfig->method('getAppValueInt')
			->willReturnArgument(1);
		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['alert_email', false, false],
				['alert_admin', false, true],
			]);
		$this->userConfig->method('getValueString')
			->willReturn('');

		$this->appConfig->method('getAppValueArray')
			->with('admin_groups', ['admin'])
			->willReturn(['admin', 'support', 'deleted-group']);

		// The affected user only gets their own warning,
		// members of multiple groups are only notified once
		$groups = [];
		foreach (['admin' => ['admin1', 'user'], 'support' => ['admin1', 'support1']] as $gid => $uids) {
			$members = [];
			foreach ($uids as $uid) {
				$member = $this->createMock(IUser::class);
				$member->method('getUID')->willReturn($uid);
				$members[] = $member;
			}
			$group = $this->createMock(IGroup::class);
			$group->method('getUsers')->willReturn($members);
			$groups[] = [$gid, $group];
		}
		$groups[] = ['deleted-group', null];
		$this->groupManager->method('get')
			->willReturnMap($groups);

		$adminNotification = $this->getNotificationMock();
		$adminNotification->expects($this->once())
			->method('setSubject')
			->with('admin', ['usage' => 97.0, 'level' => 97.0]);
		$notified = [];
		$adminNotification->method('setUser')
			->willReturnCallback(static function (string $uid) use (&$notified, $adminNotification) {
				$notified[] = $uid;
				return $adminNotification;
			});

		$this->notificationManager->expects($this->exactly(3))
			->method('createNotification')
			->willReturnOnConsecutiveCalls(
				$this->getNotificationMock(),
				$this->getNotificationMock(),
				$adminNotification,
			);
		$this->notificationManager->expects($this->exactly(3))
			->method('notify');

		$checkQuota->check('user');

		$this->assertSame(['admin1', 'support1'], $notified);
	}

	public function testCheckSendsNoEmailToDisabledUser(): void {
		$checkQuota = $this->getCheckQuota();

		$user = $this->createMock(IUser::class);
		$user->expects($this->once())
			->method('isEnabled')
			->willReturn(false);
		$user->expects($this->never())
			->method('getEMailAddress');

		$this->userManager->expects($this->once())
			->method('userExists')
			->with('user')
			->willReturn(true);
		$this->userManager->expects($this->once())
			->method('get')
			->with('user')
			->willReturn($user);

		$checkQuota->expects($this->once())
			->method('getRelativeQuotaUsage')
			->with('user')
			->willReturn(97.0);

		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnArgument(1);
		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->willReturnCallback(static fn (string $key): bool => $key === 'alert_email');
		$this->userConfig->expects($this->any())
			->method('getValueString')
			->willReturn('');

		// The notification is still issued, so it is cleared again
		// once the usage drops while the user is disabled
		$this->notificationManager->expects($this->exactly(2))
			->method('createNotification')
			->willReturn($this->getNotificationMock());
		$this->notificationManager->expects($this->once())
			->method('notify');

		$this->mailer->expects($this->never())
			->method('createEMailTemplate');
		$this->mailer->expects($this->never())
			->method('send');

		$checkQuota->check('user');
	}

	public function testCheckSendsEmailToEnabledUser(): void {
		$checkQuota = $this->getCheckQuota();

		$user = $this->createMock(IUser::class);
		$user->expects($this->once())
			->method('isEnabled')
			->willReturn(true);
		$user->expects($this->any())
			->method('getEMailAddress')
			->willReturn('user@example.com');
		$user->expects($this->any())
			->method('getUID')
			->willReturn('user');
		$user->expects($this->any())
			->method('getDisplayName')
			->willReturn('User Name');

		$this->userManager->expects($this->once())
			->method('userExists')
			->with('user')
			->willReturn(true);
		$this->userManager->expects($this->once())
			->method('get')
			->with('user')
			->willReturn($user);

		$checkQuota->expects($this->once())
			->method('getRelativeQuotaUsage')
			->with('user')
			->willReturn(97.0);

		$this->appConfig->expects($this->any())
			->method('getAppValueInt')
			->willReturnArgument(1);
		$this->appConfig->expects($this->any())
			->method('getAppValueBool')
			->willReturnCallback(static fn (string $key): bool => $key === 'alert_email');
		$this->appConfig->expects($this->any())
			->method('getAppValueString')
			->willReturn('');
		$this->userConfig->expects($this->any())
			->method('getValueString')
			->willReturn('');

		$l = $this->createMock(IL10N::class);
		$l->expects($this->any())
			->method('t')
			->willReturnCallback(static function (string $string, array $args = []): string {
				return vsprintf($string, $args);
			});
		$this->l10nFactory->expects($this->any())
			->method('get')
			->willReturn($l);

		$this->notificationManager->expects($this->exactly(2))
			->method('createNotification')
			->willReturn($this->getNotificationMock());
		$this->notificationManager->expects($this->once())
			->method('notify');

		$emailTemplate = $this->createMock(IEMailTemplate::class);
		$bodyTexts = [];
		$emailTemplate->expects($this->exactly(2))
			->method('addBodyText')
			->willReturnCallback(static function (string $text) use (&$bodyTexts): void {
				$bodyTexts[] = $text;
			});
		$this->mailer->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($emailTemplate);

		$message = $this->createMock(IMessage::class);
		$message->expects($this->once())
			->method('setTo')
			->with(['user@example.com' => 'user'])
			->willReturnSelf();
		$this->mailer->expects($this->once())
			->method('createMessage')
			->willReturn($message);
		$this->mailer->expects($this->once())
			->method('send')
			->with($message);

		$checkQuota->check('user');

		$this->assertSame('Account: User Name (user)', $bodyTexts[0]);
	}

	public static function dataGetRelativeQuotaUsage(): array {
		return [
			'unlimited quota' => [
				['quota' => FileInfo::SPACE_UNLIMITED, 'used' => 123 * 1024 ** 2, 'relative' => 12.3],
				true,
				0.0,
			],
			'quota below 5 MB' => [
				['quota' => 1024 ** 2, 'used' => 512 * 1024, 'relative' => 50.0],
				true,
				0.0,
			],
			'normal usage' => [
				['quota' => 100 * 1024 ** 2, 'used' => 87 * 1024 ** 2, 'relative' => 87.0],
				true,
				87.0,
			],
			// Server reports 100% for all users when the disk is full,
			// because the total space is capped by the free space
			'full disk but barely used quota' => [
				['quota' => 10 * 1024 ** 3, 'used' => 100 * 1024 ** 2, 'relative' => 100.0],
				true,
				0.98,
			],
			'full disk but barely used quota, free disk space not ignored' => [
				['quota' => 10 * 1024 ** 3, 'used' => 100 * 1024 ** 2, 'relative' => 100.0],
				false,
				100.0,
			],
			'over quota' => [
				['quota' => 1024 ** 3, 'used' => 1280 * 1024 ** 2, 'relative' => 100.0],
				true,
				125.0,
			],
		];
	}

	#[DataProvider('dataGetRelativeQuotaUsage')]
	public function testGetRelativeQuotaUsage(array $storageInfo, bool $ignoreFreeDiskSpace, float $expected): void {
		$checkQuota = $this->getCheckQuota(['getStorageInfo']);

		$checkQuota->expects($this->once())
			->method('getStorageInfo')
			->with('user')
			->willReturn($storageInfo);

		$this->appConfig->method('getAppValueBool')
			->with('ignore_free_disk_space', true)
			->willReturn($ignoreFreeDiskSpace);

		$this->assertSame($expected, $checkQuota->getRelativeQuotaUsage('user'));
	}

	public static function dataGetRelativeQuotaUsageWithCap(): array {
		$gb = 1024.0 ** 3;
		return [
			'quota below the cap' => [
				['quota' => 2.0 * $gb, 'used' => 1.7 * $gb, 'free' => 0.3 * $gb, 'relative' => 85.0],
				true, true, 85.0,
			],
			'plenty of free space' => [
				['quota' => 400.0 * $gb, 'used' => 320.0 * $gb, 'free' => 80.0 * $gb, 'relative' => 80.0],
				true, true, 0.0,
			],
			'1.5 GB free' => [
				['quota' => 400.0 * $gb, 'used' => 398.5 * $gb, 'free' => 1.5 * $gb, 'relative' => 99.63],
				true, true, 85.0,
			],
			'1.5 GB free, without the cap' => [
				['quota' => 400.0 * $gb, 'used' => 398.5 * $gb, 'free' => 1.5 * $gb, 'relative' => 99.63],
				true, false, 99.63,
			],
			'over quota' => [
				['quota' => 400.0 * $gb, 'used' => 401.0 * $gb, 'free' => 0, 'relative' => 100.0],
				true, true, 110.0,
			],
			'disk has less free space than the quota' => [
				['quota' => 400.0 * $gb, 'used' => 100.0 * $gb, 'free' => 0.5 * $gb, 'relative' => 99.5],
				false, true, 95.0,
			],
		];
	}

	#[DataProvider('dataGetRelativeQuotaUsageWithCap')]
	public function testGetRelativeQuotaUsageWithCap(array $storageInfo, bool $ignoreFreeDiskSpace, bool $applyCap, float $expected): void {
		$checkQuota = $this->getCheckQuota(['getStorageInfo']);

		$checkQuota->method('getStorageInfo')
			->willReturn($storageInfo);

		$this->appConfig->method('getAppValueBool')
			->with('ignore_free_disk_space', true)
			->willReturn($ignoreFreeDiskSpace);
		$this->appConfig->method('getAppValueInt')
			->with('quota_cap')
			->willReturn(10);

		$this->assertSame($expected, $checkQuota->getRelativeQuotaUsage('user', $applyCap));
	}

	public function testCheckShowsActualUsageWithCap(): void {
		$checkQuota = $this->getCheckQuota();

		$this->userManager->method('userExists')
			->willReturn(true);
		$checkQuota->method('getRelativeQuotaUsage')
			->willReturnMap([
				['user', true, 86.0],
				['user', false, 99.6],
			]);

		$this->appConfig->method('getAppValueInt')
			->willReturnMap([
				['alert_percentage', 95, 95],
				['warning_percentage', 90, 90],
				['info_percentage', 85, 85],
				['quota_cap', 0, 10],
			]);
		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['info_email', false, false],
				['info_admin', false, true],
			]);
		$this->appConfig->method('getAppValueArray')
			->willReturn(['admin']);
		$this->userConfig->method('getValueString')
			->willReturn('');

		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin1');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$admin]);
		$this->groupManager->method('get')
			->willReturn($group);

		$userNotification = $this->getNotificationMock();
		$userNotification->expects($this->once())
			->method('setSubject')
			->with(Application::APP_ID, ['usage' => 99.6]);
		$adminNotification = $this->getNotificationMock();
		$adminNotification->expects($this->once())
			->method('setSubject')
			->with('admin', ['usage' => 99.6, 'level' => 86.0]);

		$this->notificationManager->method('createNotification')
			->willReturnOnConsecutiveCalls(
				$this->getNotificationMock(),
				$userNotification,
				$adminNotification,
			);

		// Only the info level is reached, although the actual usage is above the alert level
		$this->userConfig->expects($this->once())
			->method('setValueString')
			->with('user', Application::APP_ID, 'warning-info');

		$checkQuota->check('user');
	}

	public function testGetRelativeQuotaUsageWithoutStorage(): void {
		$checkQuota = $this->getCheckQuota(['getStorageInfo']);

		$checkQuota->expects($this->once())
			->method('getStorageInfo')
			->with('user')
			->willThrowException(new NotFoundException());

		$this->assertSame(0.0, $checkQuota->getRelativeQuotaUsage('user'));
	}

	public function testShouldIssueWarningWithUnparsableLastWarning(): void {
		$checkQuota = $this->getCheckQuota();

		$this->appConfig->method('getAppValueInt')
			->willReturnArgument(1);
		$this->userConfig->method('getValueString')
			->willReturn('not-a-date');

		$this->assertTrue(self::invokePrivate($checkQuota, 'shouldIssueWarning', ['user', 'info']));
	}

	public function testGetRelativeQuotaUsageOfUnknownUser(): void {
		$checkQuota = $this->getCheckQuota([]);

		$this->userManager->expects($this->once())
			->method('get')
			->with('user')
			->willReturn(null);
		$this->setupManager->expects($this->never())
			->method('setupForUser');

		$this->assertSame(0.0, $checkQuota->getRelativeQuotaUsage('user'));
	}
}
