<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Service;

/**
 * Buckets timestamps by day, month, weekday and hour in the user's timezone.
 * Done in PHP instead of SQL because date functions differ per database and
 * the buckets must follow the user's timezone, not the server's.
 */
class Timeline {
	private int $total = 0;
	/** @var array<string, int> */
	private array $days = [];
	/** @var non-empty-array<int, int> */
	private array $months;
	/** @var non-empty-array<int, int> */
	private array $weekdays;
	/** @var non-empty-array<int, int> */
	private array $hours;

	public function __construct(
		private \DateTimeZone $timezone,
	) {
		$this->months = array_fill(0, 12, 0);
		$this->weekdays = array_fill(0, 7, 0);
		$this->hours = array_fill(0, 24, 0);
	}

	/**
	 * @return int the month index (0-11) the timestamp fell into
	 */
	public function add(int $timestamp): int {
		$date = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->timezone);
		$day = $date->format('Y-m-d');
		$this->days[$day] = ($this->days[$day] ?? 0) + 1;
		$month = (int)$date->format('n') - 1;
		$this->months[$month]++;
		$this->weekdays[(int)$date->format('N') - 1]++;
		$this->hours[(int)$date->format('G')]++;
		$this->total++;
		return $month;
	}

	/**
	 * @return array{total: int, activeDays: int, days: array<string, int>, months: array<int, int>, weekdays: array<int, int>, hours: array<int, int>, busiestDay: ?array{date: string, count: int}, longestStreak: ?array{days: int, start: string, end: string}, busiestMonth: ?int, peakHour: ?int}
	 */
	public function toArray(): array {
		ksort($this->days);
		$busiestDay = null;
		if ($this->days !== []) {
			$max = max($this->days);
			$busiestDay = ['date' => (string)array_search($max, $this->days, true), 'count' => $max];
		}

		return [
			'total' => $this->total,
			'activeDays' => count($this->days),
			'days' => $this->days,
			'months' => $this->months,
			'weekdays' => $this->weekdays,
			'hours' => $this->hours,
			'busiestDay' => $busiestDay,
			'longestStreak' => $this->longestStreak(),
			'busiestMonth' => $this->total > 0 ? self::argmax($this->months) : null,
			'peakHour' => $this->total > 0 ? self::argmax($this->hours) : null,
		];
	}

	/**
	 * The earliest longest run of consecutive active days, days sorted ascending
	 *
	 * @return ?array{days: int, start: string, end: string}
	 */
	private function longestStreak(): ?array {
		$best = null;
		$start = null;
		$previous = null;
		foreach (array_keys($this->days) as $day) {
			if ($previous === null || (new \DateTimeImmutable($previous))->modify('+1 day')->format('Y-m-d') !== $day) {
				$start = $day;
			}
			$length = (new \DateTimeImmutable((string)$start))->diff(new \DateTimeImmutable($day))->days + 1;
			if ($best === null || $length > $best['days']) {
				$best = ['days' => $length, 'start' => (string)$start, 'end' => $day];
			}
			$previous = $day;
		}
		return $best;
	}

	/**
	 * @param non-empty-array<int, int> $values
	 */
	private static function argmax(array $values): int {
		return (int)array_search(max($values), $values, true);
	}
}
