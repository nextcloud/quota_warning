<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\QuotaWarning;

use OCA\QuotaWarning\AppInfo\Application;
use OCA\QuotaWarning\Job\User;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\FileInfo;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

class CheckQuota {
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly IMailer $mailer,
		private readonly IFactory $l10nFactory,
		private readonly IUserManager $userManager,
		private readonly IJobList $jobList,
		private readonly IManager $notificationManager,
		private readonly IUserConfig $userConfig,
		private readonly ISetupManager $setupManager,
		private readonly IGroupManager $groupManager,
	) {
	}

	/**
	 * Checks the quota of a given user and issues the warning if necessary
	 *
	 * @param string $userId
	 */
	public function check(string $userId): void {
		if (!$this->userManager->userExists($userId)) {
			$this->jobList->remove(User::class, ['uid' => $userId]);
			return;
		}

		$usage = $this->getRelativeQuotaUsage($userId);

		if ($usage > $this->appConfig->getAppValueInt('alert_percentage', 95)) {
			$this->warn($userId, 'alert', $usage);
		} elseif ($usage > $this->appConfig->getAppValueInt('warning_percentage', 90)) {
			$this->warn($userId, 'warning', $usage);
			$this->removeLastWarning($userId, 'alert');
		} elseif ($usage > $this->appConfig->getAppValueInt('info_percentage', 85)) {
			$this->warn($userId, 'info', $usage);
			$this->removeLastWarning($userId, 'warning');
		} else {
			$this->removeWarning($userId);
			$this->removeLastWarning($userId, 'info');
		}
	}

	/**
	 * Issues the notifications and the email of the given level, unless the user was warned recently
	 *
	 * @param float $usage Usage the level is based on, see getRelativeQuotaUsage()
	 */
	protected function warn(string $userId, string $level, float $usage): void {
		if (!$this->shouldIssueWarning($userId, $level)) {
			return;
		}

		// The messages show the usage of the full quota
		$actualUsage = $this->appConfig->getAppValueInt('quota_cap') > 0
			? $this->getRelativeQuotaUsage($userId, false)
			: $usage;

		$this->issueWarning($userId, $actualUsage);
		if ($this->appConfig->getAppValueBool($level . '_email')) {
			$this->sendEmail($userId, $actualUsage);
		}
		if ($this->appConfig->getAppValueBool($level . '_admin')) {
			$this->notifyAdmins($userId, $actualUsage, $usage);
		}
		$this->updateLastWarning($userId, $level);
	}

	/**
	 * @param string $userId
	 * @param bool $applyCap Whether quotas larger than the configured cap are treated as being
	 *                       of the size of the cap, so the same amount of free space results in a lower usage
	 * @return float
	 */
	public function getRelativeQuotaUsage(string $userId, bool $applyCap = true): float {
		try {
			$storage = $this->getStorageInfo($userId);
		} catch (NotFoundException) {
			return 0.0;
		}

		if ($storage['quota'] === FileInfo::SPACE_UNLIMITED || $storage['quota'] < 5 * 1024 ** 2) {
			// No warnings for unlimited storage and for less than 5 MB
			return 0.0;
		}

		$ignoreFreeDiskSpace = $this->appConfig->getAppValueBool('ignore_free_disk_space', true);

		$cap = $applyCap ? $this->appConfig->getAppValueInt('quota_cap') * 1024 ** 3 : 0;
		if ($cap > 0 && $storage['quota'] > $cap) {
			$free = $ignoreFreeDiskSpace ? $storage['quota'] - $storage['used'] : $storage['free'];
			return max(0.0, round((1 - $free / $cap) * 10000) / 100.0);
		}

		if (!$ignoreFreeDiskSpace) {
			// Relative usage is capped by the free disk space
			return $storage['relative'];
		}

		return round($storage['used'] / $storage['quota'] * 10000) / 100.0;
	}

	/**
	 * Issues the warning by creating a notification
	 *
	 * @param string $userId
	 * @param float $percentage
	 */
	protected function issueWarning(string $userId, float $percentage): void {
		$this->removeWarning($userId);
		$notification = $this->notificationManager->createNotification();

		try {
			$notification->setApp(Application::APP_ID)
				->setObject('quota', $userId)
				->setUser($userId)
				->setDateTime(new \DateTime())
				->setSubject(Application::APP_ID, ['usage' => $percentage]);
			$this->notificationManager->notify($notification);
		} catch (\InvalidArgumentException $e) {
			$this->logger->critical($e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	/**
	 * Notifies the members of the configured groups about the quota usage of the user
	 *
	 * @param string $userId
	 * @param float $percentage
	 * @param float $level Usage the notification level is based on
	 */
	protected function notifyAdmins(string $userId, float $percentage, float $level): void {
		$notification = $this->notificationManager->createNotification();

		try {
			$notification->setApp(Application::APP_ID)
				->setObject('quota', $userId)
				->setDateTime(new \DateTime())
				->setSubject('admin', ['usage' => $percentage, 'level' => $level]);

			$notified = [$userId => true];
			foreach ($this->appConfig->getAppValueArray('admin_groups', ['admin']) as $gid) {
				foreach ($this->groupManager->get($gid)?->getUsers() ?? [] as $admin) {
					if (isset($notified[$admin->getUID()])) {
						continue;
					}
					$notified[$admin->getUID()] = true;
					$notification->setUser($admin->getUID());
					$this->notificationManager->notify($notification);
				}
			}
		} catch (\InvalidArgumentException $e) {
			$this->logger->critical($e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	/**
	 * Send an email to the user
	 *
	 * @param string $userId
	 * @param float $percentage
	 */
	protected function sendEmail(string $userId, float $percentage): void {
		$user = $this->userManager->get($userId);
		if (!$user instanceof IUser) {
			return;
		}

		if (!$user->isEnabled()) {
			// Don't notify disabled users
			return;
		}

		$email = $user->getEMailAddress();
		if ($email === null || $email === '') {
			return;
		}

		$lang = $this->userConfig->getValueString($userId, 'core', 'lang');
		$l = $this->l10nFactory->get('quota_warning', $lang);
		$emailTemplate = $this->mailer->createEMailTemplate('quota_warning.Notification', [
			'quota' => $percentage,
			'userId' => $user->getUID()
		]);

		$emailTemplate->addHeader();
		$emailTemplate->addHeading($l->t('Nearing your storage quota'), false);

		$account = $user->getDisplayName();
		if ($account !== $user->getUID()) {
			$account .= ' (' . $user->getUID() . ')';
		}
		$emailTemplate->addBodyText($l->t('Account: %s', [$account]));

		$link = $this->appConfig->getAppValueString('plan_management_url');

		$help = $l->t('You are using more than %d%% of your storage quota. Try to free up some space by deleting old files you don\'t need anymore.', [$percentage]);
		if ($link !== '') {
			$emailTemplate->addBodyText(
				htmlspecialchars($help . ' ' . $l->t('Or click the following button for options to change your data plan.')),
				$help . ' ' . $l->t('Or click the following link for options to change your data plan.')
			);

			$emailTemplate->addBodyButton(
				htmlspecialchars($l->t('Data plan options')),
				$link,
				false
			);
		} else {
			$emailTemplate->addBodyText($help);
		}

		$emailTemplate->addFooter();

		try {
			$message = $this->mailer->createMessage();
			$message->setTo([$email => $user->getUID()]);
			$message->setSubject($l->t('Nearing your storage quota'));
			$message->setPlainBody($emailTemplate->renderText());
			$message->setHtmlBody($emailTemplate->renderHtml());
			$this->mailer->send($message);
		} catch (\Exception $e) {
			$this->logger->critical($e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	/**
	 * Removes any existing warning of the user and of the notified groups
	 *
	 * @param string $userId
	 */
	protected function removeWarning(string $userId): void {
		$notification = $this->notificationManager->createNotification();

		try {
			$notification->setApp(Application::APP_ID)
				->setObject('quota', $userId);
			$this->notificationManager->markProcessed($notification);
		} catch (\InvalidArgumentException $e) {
			$this->logger->critical($e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	/**
	 * The user should be warned, when they were not warned in the last 7 days
	 *
	 * @param string $userId
	 * @param string $level
	 * @return bool
	 */
	protected function shouldIssueWarning(string $userId, string $level): bool {
		$lastWarning = $this->userConfig->getValueString($userId, Application::APP_ID, 'warning-' . $level, '');
		if ($lastWarning === '') {
			return true;
		}

		$days = $this->appConfig->getAppValueInt('repeat_warning', 7);

		if ($days <= 0) {
			return false;
		}

		$dateLastWarning = \DateTime::createFromFormat(\DateTimeInterface::ATOM, $lastWarning);
		if ($dateLastWarning === false) {
			return true;
		}
		$dateLastWarning->add(new \DateInterval('P' . $days . 'D'));
		$now = new \DateTime();
		return $dateLastWarning < $now;
	}

	/**
	 * Updates the "last date" for all <= the given alert level
	 *
	 * @param string $userId
	 * @param string $level
	 */
	protected function updateLastWarning(string $userId, string $level): void {
		$now = new \DateTime();
		$dateTimeString = $now->format(\DateTimeInterface::ATOM);
		switch ($level) {
			case 'alert':
				$this->userConfig->setValueString($userId, Application::APP_ID, 'warning-alert', $dateTimeString);
				// no break
			case 'warning':
				$this->userConfig->setValueString($userId, Application::APP_ID, 'warning-warning', $dateTimeString);
				// no break
			case 'info':
				$this->userConfig->setValueString($userId, Application::APP_ID, 'warning-info', $dateTimeString);
		}
	}

	/**
	 * Removes the warnings when the user is below the level again
	 *
	 * @param string $userId
	 * @param string $level
	 */
	protected function removeLastWarning(string $userId, string $level): void {
		switch ($level) {
			case 'info':
				$this->userConfig->deleteUserConfig($userId, Application::APP_ID, 'warning-info');
				// no break
			case 'warning':
				$this->userConfig->deleteUserConfig($userId, Application::APP_ID, 'warning-warning');
				// no break
			case 'alert':
				$this->userConfig->deleteUserConfig($userId, Application::APP_ID, 'warning-alert');
		}
	}

	/**
	 * @param string $userId
	 * @return array
	 */
	protected function getStorageInfo(string $userId): array {
		$user = $this->userManager->get($userId);
		if (!$user instanceof IUser) {
			throw new NotFoundException('User not found');
		}

		$this->setupManager->tearDown();
		$this->setupManager->setupForUser($user);
		return \OC_Helper::getStorageInfo('/');
	}
}
