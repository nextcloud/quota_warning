<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\QuotaWarning\Notification;

use OCA\QuotaWarning\AppInfo\Application;
use OCA\QuotaWarning\CheckQuota;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(
		private readonly CheckQuota $checkQuota,
		private readonly IAppConfig $appConfig,
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserManager $userManager,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Quota warning');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			// Wrong app
			throw new UnknownNotificationException('Unknown app');
		}

		if ($notification->getSubject() === 'admin') {
			return $this->prepareAdmin($notification, $languageCode);
		}

		$usage = $this->checkQuota->getRelativeQuotaUsage($notification->getUser());
		if ($usage < $this->appConfig->getAppValueInt('info_percentage', 85)) {
			// User is not in danger zone anymore
			throw new AlreadyProcessedException();
		}

		$notification->setIcon($this->getIcon($usage));

		$link = $this->appConfig->getAppValueString('plan_management_url');
		if ($link) {
			$notification->setLink($link);
		}

		// Read the language from the notification
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);

		$parameters = $notification->getSubjectParameters();
		$usage = (int)round((float)$parameters['usage']);
		$usage = min(100, $usage);
		$notification->setParsedSubject(
			$l->t('You are using more than %d%% of your storage quota', [$usage])
		);
		return $notification;
	}

	/**
	 * Prepares the notification informing an administrator about the usage of another user,
	 * the affected user is the object of the notification
	 */
	protected function prepareAdmin(INotification $notification, string $languageCode): INotification {
		$userId = $notification->getObjectId();
		$displayName = $this->userManager->getDisplayName($userId);
		if ($displayName === null) {
			// User was deleted
			throw new AlreadyProcessedException();
		}

		$parameters = $notification->getSubjectParameters();
		$usage = (float)$parameters['usage'];
		$notification->setIcon($this->getIcon((float)($parameters['level'] ?? $usage)));

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$notification->setRichSubject(
			$l->t('{user} is using more than %d%% of their storage quota', [min(100, (int)round($usage))]),
			[
				'user' => [
					'type' => 'user',
					'id' => $userId,
					'name' => $displayName,
				],
			]
		);
		return $notification;
	}

	protected function getIcon(float $usage): string {
		if ($usage > $this->appConfig->getAppValueInt('alert_percentage', 95)) {
			$imagePath = $this->urlGenerator->imagePath(Application::APP_ID, 'app-alert.svg');
		} elseif ($usage > $this->appConfig->getAppValueInt('warning_percentage', 90)) {
			$imagePath = $this->urlGenerator->imagePath(Application::APP_ID, 'app-warning.svg');
		} else {
			$imagePath = $this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg');
		}

		return $this->urlGenerator->getAbsoluteURL($imagePath);
	}
}
