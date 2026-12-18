<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\Controller;

use OCA\Wrapped\Controller\PageController;
use OCP\IRequest;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

class PageControllerTest extends TestCase {
	public function testOpeningClearsTheNotificationOfAnyYear(): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects($this->once())->method('setApp')->with('wrapped')->willReturnSelf();
		$notification->expects($this->once())->method('setUser')->with('alice')->willReturnSelf();
		// An object would pin it to one year: opened in January, December's notification would stay
		$notification->expects($this->never())->method('setObject');
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->expects($this->once())->method('markProcessed')->with($notification);

		(new PageController($this->createMock(IRequest::class), $manager, 'alice'))->index();
	}

	public function testGuestsHaveNoNotification(): void {
		$manager = $this->createMock(IManager::class);
		$manager->expects($this->never())->method('markProcessed');
		(new PageController($this->createMock(IRequest::class), $manager, null))->index();
	}
}
