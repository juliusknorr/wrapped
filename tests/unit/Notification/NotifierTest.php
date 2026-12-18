<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\Notification;

use OCA\Wrapped\Notification\Notifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

class NotifierTest extends TestCase {
	private function notifier(): Notifier {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $params = []): string => vsprintf($text, $params));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(fn (string $route, array $params = []): string => 'https://cloud.example/apps/wrapped/?' . http_build_query($params));
		$urls->method('imagePath')->willReturn('/apps/wrapped/img/app.svg');
		$urls->method('getAbsoluteURL')->willReturnCallback(fn (string $path): string => 'https://cloud.example' . $path);
		return new Notifier($factory, $urls);
	}

	private function notification(string $app, string $subject): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn($app);
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn(['year' => 2026]);
		return $notification;
	}

	public function testTellsTheYearIsReady(): void {
		$notification = $this->notification('wrapped', 'ready');
		$notification->expects($this->once())->method('setParsedSubject')->with('Your 2026 is wrapped')->willReturnSelf();
		$notification->expects($this->once())->method('setParsedMessage')->willReturnSelf();
		$notification->expects($this->once())->method('setLink')->with('https://cloud.example/apps/wrapped/?year=2026')->willReturnSelf();
		$notification->expects($this->once())->method('setIcon')->with('https://cloud.example/apps/wrapped/img/app.svg')->willReturnSelf();

		$this->notifier()->prepare($notification, 'en');
	}

	public function testLeavesOtherNotificationsAlone(): void {
		$this->expectException(UnknownNotificationException::class);
		$this->notifier()->prepare($this->notification('files', 'ready'), 'en');
	}
}
