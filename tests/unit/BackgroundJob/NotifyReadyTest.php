<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\BackgroundJob;

use OCA\Wrapped\BackgroundJob\NotifyReady;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

class NotifyReadyTest extends TestCase {
	/** @var list<string> */
	private array $notified = [];
	/** @var array<string, int|string> */
	private array $config = [];
	/** @var array<string, int> */
	private array $userNotifiedYear = [];
	/** @var list<string> */
	private array $cleared = [];

	private function runAt(string $now, array $config = [], ?array $userNotifiedYear = null): void {
		$this->notified = [];
		$this->config = $config;
		$this->userNotifiedYear = $userNotifiedYear ?? $this->userNotifiedYear;
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime($now, new \DateTimeZone('UTC')));

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key): int => (int)($this->config[$key] ?? 0));
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default): string => (string)($this->config[$key] ?? $default));
		$appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->config[$key] = $value;
			return true;
		});

		$user = function (string $uid, string $lastLogin, bool $enabled = true): IUser {
			$mock = $this->createMock(IUser::class);
			$mock->method('getUID')->willReturn($uid);
			$mock->method('isEnabled')->willReturn($enabled);
			$mock->method('getLastLogin')->willReturn((new \DateTimeImmutable($lastLogin, new \DateTimeZone('UTC')))->getTimestamp());
			return $mock;
		};
		$users = $this->createMock(IUserManager::class);
		$users->method('callForSeenUsers')->willReturnCallback(function (\Closure $callback) use ($user): void {
			$callback($user('active', '2026-11-01'));
			$callback($user('gone', '2025-06-01'));
			$callback($user('disabled', '2026-11-01', false));
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);

		$notifications = $this->createMock(IManager::class);
		$notifications->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			foreach (['setApp', 'setDateTime', 'setObject', 'setSubject'] as $setter) {
				$notification->method($setter)->willReturnSelf();
			}
			$notification->method('setUser')->willReturnCallback(function (string $uid) use ($notification): INotification {
				$this->notified[] = $uid;
				return $notification;
			});
			return $notification;
		});

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueInt')->willReturnCallback(fn (string $uid): int => $this->userNotifiedYear[$uid] ?? 0);
		$userConfig->method('setValueInt')->willReturnCallback(function (string $uid, string $app, string $key, int $value): bool {
			$this->userNotifiedYear[$uid] = $value;
			return true;
		});

		$userConfig->method('clearCache')->willReturnCallback(function (string $uid): void {
			$this->cleared[] = $uid;
		});

		$job = new NotifyReady($time, $appConfig, $users, $apps, $notifications, $userConfig);
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}

	public function testWaitsForMidDecember(): void {
		$this->runAt('2026-12-14 23:00');
		$this->assertSame([], $this->notified);
	}

	public function testNotifiesThisYearsActiveUsersOnce(): void {
		$this->runAt('2026-12-15 08:00');
		$this->assertSame(['active'], $this->notified);
		$this->assertSame(['active', 'gone', 'disabled'], $this->cleared, 'no user settings stay cached during the run');
		$this->assertSame(2026, $this->config['notified_year']);

		$this->runAt('2026-12-16 08:00', $this->config);
		$this->assertSame([], $this->notified, 'already notified this year');
	}

	public function testARunThatDiedHalfwayResumesWithoutDuplicates(): void {
		$this->runAt('2026-12-15 08:00');
		// Crashed before the app-wide flag was written
		$this->runAt('2026-12-16 08:00', []);
		$this->assertSame([], $this->notified);
	}

	public function testAdminsCanTurnItOff(): void {
		$this->runAt('2026-12-20 08:00', ['notify' => 'no']);
		$this->assertSame([], $this->notified);
	}

	public function testNotifiesAgainNextYear(): void {
		$this->runAt('2027-12-15 08:00', ['notified_year' => 2026]);
		$this->assertSame([], $this->notified, 'nobody logged in during 2027 in this fixture');
		$this->assertSame(2027, $this->config['notified_year']);
	}
}
