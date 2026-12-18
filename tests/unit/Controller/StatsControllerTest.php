<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\Controller;

use OCA\Wrapped\Controller\StatsController;
use OCA\Wrapped\Service\StatsService;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatsControllerTest extends TestCase {
	public static function years(): array {
		$current = (int)date('Y');
		return [[1999, 400], [2000, 200], [$current, 200], [$current + 1, 400]];
	}

	#[DataProvider('years')]
	public function testRejectsYearsOutOfRange(int $year, int $status): void {
		$service = $this->createMock(StatsService::class);
		$service->expects($status === 200 ? $this->once() : $this->never())
			->method('get')
			->with('alice', $year, true)
			->willReturn(['year' => $year]);

		$controller = new StatsController($this->createMock(IRequest::class), $service, 'alice');

		$this->assertSame($status, $controller->refresh($year)->getStatus());
	}
}
