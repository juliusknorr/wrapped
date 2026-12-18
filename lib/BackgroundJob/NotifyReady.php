<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\BackgroundJob;

use OCA\Wrapped\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;

/**
 * From 15 December, tells everyone who used Nextcloud this year that their story is ready.
 * Runs daily but notifies once per year: afterwards it only reads one app setting.
 * Each user is marked as notified, so a run that dies halfway resumes without duplicates.
 * Admins turn it off with `occ config:app:set wrapped notify --value=no`.
 */
class NotifyReady extends TimedJob {
	public const FROM = '12-15';

	public function __construct(
		ITimeFactory $time,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private IAppManager $appManager,
		private IManager $notificationManager,
		private IUserConfig $userConfig,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	/** @param mixed $argument */
	protected function run($argument): void {
		$now = $this->time->getDateTime();
		$year = (int)$now->format('Y');
		if ($now->format('m-d') < self::FROM
			|| $this->appConfig->getValueInt(Application::APP_ID, 'notified_year') >= $year
			|| $this->appConfig->getValueString(Application::APP_ID, 'notify', 'yes') === 'no') {
			return;
		}

		$yearStart = (new \DateTimeImmutable("$year-01-01 00:00:00", new \DateTimeZone('UTC')))->getTimestamp();
		// ponytail: one pass over all seen users, once a year; batch over several runs if that gets too slow
		$deferred = $this->notificationManager->defer();
		$this->userManager->callForSeenUsers(function (IUser $user) use ($year, $yearStart, $now): void {
			$this->notify($user, $year, $yearStart, $now);
			// Settings of every visited user would otherwise stay cached for the whole run
			$this->userConfig->clearCache($user->getUID());
		});
		if ($deferred) {
			$this->notificationManager->flush();
		}
		$this->appConfig->setValueInt(Application::APP_ID, 'notified_year', $year);
	}

	private function notify(IUser $user, int $year, int $yearStart, \DateTime $now): void {
		if (!$user->isEnabled() || $user->getLastLogin() < $yearStart || !$this->appManager->isEnabledForUser(Application::APP_ID, $user)
			|| $this->userConfig->getValueInt($user->getUID(), Application::APP_ID, 'notified_year') >= $year) {
			return;
		}
		$notification = $this->notificationManager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($user->getUID())
			->setDateTime($now)
			->setObject('year', (string)$year)
			->setSubject('ready', ['year' => $year]);
		$this->notificationManager->notify($notification);
		$this->userConfig->setValueInt($user->getUID(), Application::APP_ID, 'notified_year', $year);
	}
}
