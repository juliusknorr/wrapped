<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Stand-ins for the integration apps' API services, with the methods Wrapped calls

namespace OCA\Github\Service {
	if (!class_exists(GithubAPIService::class)) {
		class GithubAPIService {
			public function isUserConnected(string $userId): bool {
				return false;
			}

			public function request(?string $userId, string $endPoint, array $params = [], string $method = 'GET', bool $endpointUsesDefaultToken = false, int $timeout = 30, string $defaultToken = ''): array {
				return [];
			}
		}
	}
}

namespace OCA\Zammad\Service {
	if (!class_exists(ZammadAPIService::class)) {
		class ZammadAPIService {
			public function request(string $userId, string $endPoint, array $params = [], string $method = 'GET', bool $jsonResponse = true): array {
				return [];
			}
		}
	}
}
