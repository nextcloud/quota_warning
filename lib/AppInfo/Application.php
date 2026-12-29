<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\QuotaWarning\AppInfo;

use OCA\QuotaWarning\Listener\UserLoggedInListener;
use OCA\QuotaWarning\Notification\Notifier;
use OCA\QuotaWarning\SettingsForm;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\User\Events\UserLoggedInEvent;

class Application extends App implements IBootstrap {
	public const string APP_ID = 'quota_warning';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerDeclarativeSettings(SettingsForm::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerEventListener(UserLoggedInEvent::class, UserLoggedInListener::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
