<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\Dashboard;

use OCA\Wrapped\Dashboard\WrappedWidget;
use OCA\Wrapped\Service\StatsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class WrappedWidgetTest extends TestCase {
	private function widget(?array $cached): WrappedWidget {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $params = []): string => vsprintf($text, $params));
		$l->method('n')->willReturnCallback(fn (string $one, string $many, int $count): string => str_replace('%n', (string)$count, $count === 1 ? $one : $many));
		$stats = $this->createMock(StatsService::class);
		$stats->expects($this->once())->method('cached')->with('alice', 2026, true)->willReturn($cached);
		$stats->expects($this->never())->method('get');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-18'));
		return new WrappedWidget($l, $this->createMock(IURLGenerator::class), $stats, $time);
	}

	public function testNeverComputesAndInvitesToOpenWithoutCache(): void {
		$items = $this->widget(null)->getItemsV2('alice');
		$this->assertSame([], $items->getItems());
		$this->assertSame('Open Wrapped to see your 2026', $items->getEmptyContentMessage());
	}

	public function testShowsTheNumbersThatHappened(): void {
		$items = $this->widget([
			'activity' => ['activeDays' => 28, 'edited' => 1],
			'sharing' => ['created' => 0],
			'calendar' => ['total' => 64],
			'photos' => ['total' => 9],
		])->getItemsV2('alice');
		$this->assertSame(['28 active days', '1 edit saved', '64 events', '9 photos'], array_map(fn ($item) => $item->getTitle(), $items->getItems()));
	}
}
