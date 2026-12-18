<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Controller;

use OCA\Wrapped\AppInfo\Application;
use OCA\Wrapped\Service\StatsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

class StatsController extends Controller {
	private const FIRST_YEAR = 2000;

	public function __construct(
		IRequest $request,
		private StatsService $stats,
		private string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/stats/{year}', requirements: ['year' => '\d{4}'])]
	public function show(int $year): JSONResponse {
		return $this->respond($year, false);
	}

	/**
	 * Recomputing scans the user's tables again, so it is limited.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 5, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/stats/{year}/refresh', requirements: ['year' => '\d{4}'])]
	public function refresh(int $year): JSONResponse {
		return $this->respond($year, true);
	}

	private function respond(int $year, bool $refresh): JSONResponse {
		if ($year < self::FIRST_YEAR || $year > (int)date('Y')) {
			return new JSONResponse(['error' => 'year out of range'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse($this->stats->get($this->userId, $year, $refresh));
	}
}
