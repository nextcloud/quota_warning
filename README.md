<!--
  - SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# ❗💾 Quota warning

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/quota_warning)](https://api.reuse.software/info/github.com/nextcloud/quota_warning)

This app sends notifications to users when they reached 85, 90 and 95% of their quota (checked once a day).
In addition, an email can be sent to the users. The three percentages can be changed in the admin settings.
Large quotas can be treated as a smaller one, so those accounts are notified based on their free space instead (e.g. below 1.5 GB instead of below 60 GB).
Administrators or other selected groups can be notified as well when a user reaches one of the thresholds.
It is also possible to have a link in the email and the notification for upsell options.

### Notification

> ![Notification](docs/notification.png)

### Email

> ![Email](docs/email.png)

### Admin settings

> ![Settings](docs/admin-settings.png)
