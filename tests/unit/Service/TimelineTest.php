<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\Service;

use OCA\Wrapped\Service\Timeline;
use PHPUnit\Framework\TestCase;

class TimelineTest extends TestCase {
	public function testBucketsInTheUsersTimezone(): void {
		$timeline = new Timeline(new \DateTimeZone('Europe/Berlin'));
		// 2026-03-31 23:30 UTC is already 1 April 01:30 in Berlin (summer time)
		$month = $timeline->add((new \DateTimeImmutable('2026-03-31 23:30:00 UTC'))->getTimestamp());

		$stats = $timeline->toArray();
		$this->assertSame(3, $month);
		$this->assertSame(['2026-04-01' => 1], $stats['days']);
		$this->assertSame(1, $stats['hours'][1]);
		$this->assertSame(1, $stats['weekdays'][2], 'Wednesday');
	}

	public function testPicksTheEarliestBusiestDayAndPeaks(): void {
		$utc = new \DateTimeZone('UTC');
		$timeline = new Timeline($utc);
		foreach (['2026-07-02 10:00', '2026-07-02 10:30', '2026-02-01 22:00', '2026-02-01 22:10', '2026-05-05 10:15'] as $time) {
			$timeline->add((new \DateTimeImmutable($time, $utc))->getTimestamp());
		}

		$stats = $timeline->toArray();
		$this->assertSame(5, $stats['total']);
		$this->assertSame(3, $stats['activeDays']);
		$this->assertSame(['date' => '2026-02-01', 'count' => 2], $stats['busiestDay']);
		$this->assertSame(['2026-02-01', '2026-05-05', '2026-07-02'], array_keys($stats['days']));
		$this->assertSame(10, $stats['peakHour']);
	}

	public function testEmptyTimelineHasNoPeaks(): void {
		$stats = (new Timeline(new \DateTimeZone('UTC')))->toArray();

		$this->assertSame(0, $stats['total']);
		$this->assertNull($stats['busiestDay']);
		$this->assertNull($stats['busiestMonth']);
		$this->assertNull($stats['peakHour']);
	}

	public function testFindsTheEarliestLongestStreakAcrossMonths(): void {
		$utc = new \DateTimeZone('UTC');
		$timeline = new Timeline($utc);
		foreach (['2026-01-30', '2026-01-31', '2026-02-01', '2026-02-03', '2026-06-01', '2026-06-02', '2026-06-03', '2026-06-03'] as $day) {
			$timeline->add((new \DateTimeImmutable("$day 12:00", $utc))->getTimestamp());
		}

		$this->assertSame(['days' => 3, 'start' => '2026-01-30', 'end' => '2026-02-01'], $timeline->toArray()['longestStreak']);
		$this->assertNull((new Timeline($utc))->toArray()['longestStreak']);
	}
}
