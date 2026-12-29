<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\QuotaWarning;

use OCP\AppFramework\Services\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\Settings\DeclarativeSettingsTypes;
use OCP\Settings\IDeclarativeSettingsFormWithHandlers;

class SettingsForm implements IDeclarativeSettingsFormWithHandlers {
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IL10N $l,
		private readonly IGroupManager $groupManager,
	) {
	}

	#[\Override]
	public function getSchema(): array {
		return [
			'id' => 'quota_warning',
			'priority' => 50,
			'section_type' => DeclarativeSettingsTypes::SECTION_TYPE_ADMIN,
			'section_id' => 'additional',
			'storage_type' => DeclarativeSettingsTypes::STORAGE_TYPE_EXTERNAL,
			'title' => $this->l->t('Quota warning'),
			'fields' => [
				[
					'id' => 'info_percentage',
					'title' => $this->l->t('First notification'),
					'type' => DeclarativeSettingsTypes::NUMBER,
					'default' => 85,
				],
				[
					'id' => 'info_email',
					'title' => $this->l->t('Send an email'),
					'type' => DeclarativeSettingsTypes::CHECKBOX,
					'default' => false,
				],
				[
					'id' => 'info_admin',
					'title' => $this->l->t('Notify user support groups'),
					'type' => DeclarativeSettingsTypes::CHECKBOX,
					'default' => false,
				],
				[
					'id' => 'warning_percentage',
					'title' => $this->l->t('Second notification'),
					'type' => DeclarativeSettingsTypes::NUMBER,
					'default' => 90,
				],
				[
					'id' => 'warning_email',
					'title' => $this->l->t('Send an email'),
					'type' => DeclarativeSettingsTypes::CHECKBOX,
					'default' => false,
				],
				[
					'id' => 'warning_admin',
					'title' => $this->l->t('Notify user support groups'),
					'type' => DeclarativeSettingsTypes::CHECKBOX,
					'default' => false,
				],
				[
					'id' => 'alert_percentage',
					'title' => $this->l->t('Final notification'),
					'type' => DeclarativeSettingsTypes::NUMBER,
					'default' => 95,
				],
				[
					'id' => 'alert_email',
					'title' => $this->l->t('Send an email'),
					'type' => DeclarativeSettingsTypes::CHECKBOX,
					'default' => false,
				],
				[
					'id' => 'alert_admin',
					'title' => $this->l->t('Notify user support groups'),
					'type' => DeclarativeSettingsTypes::CHECKBOX,
					'default' => false,
				],
				[
					'id' => 'repeat_warning',
					'title' => $this->l->t('Resend notifications after … days'),
					'description' => $this->l->t('Set to 0 if the user should only receive one notification.'),
					'type' => DeclarativeSettingsTypes::NUMBER,
					'default' => 95,
				],
				[
					'id' => 'ignore_free_disk_space',
					'title' => $this->l->t('Only compare usage against the quota'),
					'description' => $this->l->t('When disabled, users are also warned when the free disk space of the server runs low.'),
					'type' => DeclarativeSettingsTypes::CHECKBOX,
					'default' => true,
				],
				[
					'id' => 'quota_cap',
					'title' => $this->l->t('Treat larger quotas as … GB'),
					'description' => $this->l->t('The percentages are applied to this size for accounts with a larger quota, so they are notified based on their free space. For example with 10 GB and a notification at 85%%, these accounts are notified when less than 1.5 GB are free. Set to 0 to always use the full quota.'),
					'type' => DeclarativeSettingsTypes::NUMBER,
					'default' => 0,
				],
				[
					'id' => 'admin_groups',
					'title' => $this->l->t('User support groups'),
					'type' => DeclarativeSettingsTypes::MULTI_SELECT,
					// ponytail: lists all group ids without search, needs a real group picker in the declarative settings for huge directories
					'options' => array_map(static fn (IGroup $group): string => $group->getGID(), $this->groupManager->search('')),
					'default' => ['admin'],
				],
				[
					'id' => 'plan_management_url',
					'title' => $this->l->t('Link to quota management'),
					'type' => DeclarativeSettingsTypes::URL,
					'default' => '',
					'placeholder' => 'https://…'
				],
			]
		];
	}

	#[\Override]
	public function getValue(string $fieldId, IUser $user): mixed {
		if ($fieldId === 'info_percentage') {
			return $this->appConfig->getAppValueInt($fieldId, 85);
		}
		if ($fieldId === 'warning_percentage') {
			return $this->appConfig->getAppValueInt($fieldId, 90);
		}
		if ($fieldId === 'alert_percentage') {
			return $this->appConfig->getAppValueInt($fieldId, 95);
		}
		if ($fieldId === 'repeat_warning') {
			return $this->appConfig->getAppValueInt($fieldId, 7);
		}
		if (in_array($fieldId, [
			'info_email',
			'warning_email',
			'alert_email',
			'info_admin',
			'warning_admin',
			'alert_admin',
		], true)) {
			return $this->appConfig->getAppValueBool($fieldId);
		}
		if ($fieldId === 'quota_cap') {
			return $this->appConfig->getAppValueInt($fieldId);
		}
		if ($fieldId === 'ignore_free_disk_space') {
			return $this->appConfig->getAppValueBool($fieldId, true);
		}
		if ($fieldId === 'admin_groups') {
			return json_encode($this->appConfig->getAppValueArray($fieldId, ['admin']));
		}
		if ($fieldId === 'plan_management_url') {
			return $this->appConfig->getAppValueString($fieldId);
		}
		return null;
	}

	#[\Override]
	public function setValue(string $fieldId, mixed $value, IUser $user): void {
		if (in_array($fieldId, [
			'info_percentage',
			'warning_percentage',
			'alert_percentage',
			'repeat_warning',
			'quota_cap',
		], true)) {
			if ($value >= 0 && ($value <= 100 || !str_ends_with($fieldId, '_percentage'))) {
				$this->appConfig->setAppValueInt($fieldId, (int)$value);
			}
		} elseif (in_array($fieldId, [
			'info_email',
			'warning_email',
			'alert_email',
			'info_admin',
			'warning_admin',
			'alert_admin',
			'ignore_free_disk_space',
		], true)) {
			$this->appConfig->setAppValueBool($fieldId, (bool)$value);
		} elseif ($fieldId === 'admin_groups') {
			$groups = is_string($value) ? json_decode($value, true) : $value;
			$this->appConfig->setAppValueArray($fieldId, array_values(array_filter(
				is_array($groups) ? $groups : [],
				fn (mixed $gid): bool => is_string($gid) && $this->groupManager->groupExists($gid),
			)));
		} elseif ($fieldId === 'plan_management_url') {
			$this->appConfig->setAppValueString($fieldId, (string)$value);
		}

	}

}
