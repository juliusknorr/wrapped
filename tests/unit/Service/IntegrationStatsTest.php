<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\Service;

require_once __DIR__ . '/../../stubs/integration_apps.php';

use OCA\Github\Service\GithubAPIService;
use OCA\Wrapped\Service\IntegrationStats;
use OCA\Zammad\Service\ZammadAPIService;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class IntegrationStatsTest extends TestCase {
	private function stats(?GithubAPIService $github = null, ?ZammadAPIService $zammad = null, string $zammadToken = 'token', bool $impatient = false): IntegrationStats {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $class): object => match ($class) {
			GithubAPIService::class => $github ?? $this->createMock(GithubAPIService::class),
			ZammadAPIService::class => $zammad ?? $this->createMock(ZammadAPIService::class),
		});
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturn($zammadToken);
		$logger = $this->createMock(LoggerInterface::class);
		return $impatient
			? new class($container, $config, $logger) extends IntegrationStats {
				protected const ZAMMAD_BUDGET = 0;
			}
		: new IntegrationStats($container, $config, $logger);
	}

	private function year(): array {
		return [2026, new \DateTimeZone('Europe/Berlin')];
	}

	public function testGithubSumsTheYearAndNamesOnlyPublicRepos(): void {
		$github = $this->createMock(GithubAPIService::class);
		$github->method('isUserConnected')->willReturn(true);
		$github->expects($this->once())->method('request')
			->with('alice', 'graphql', $this->callback(fn (array $params): bool => $params['variables'] === ['from' => '2026-01-01T00:00:00+01:00', 'to' => '2026-12-31T23:59:59+01:00']), 'POST')
			->willReturn(['data' => ['viewer' => ['contributionsCollection' => [
				'totalCommitContributions' => 120,
				'totalPullRequestContributions' => 30,
				'totalPullRequestReviewContributions' => 45,
				'totalIssueContributions' => 5,
				'contributionCalendar' => ['totalContributions' => 200, 'weeks' => [
					['contributionDays' => [['date' => '2026-01-05', 'contributionCount' => 3], ['date' => '2026-01-06', 'contributionCount' => 0]]],
					['contributionDays' => [['date' => '2026-03-02', 'contributionCount' => 7]]],
				]],
				'commitContributionsByRepository' => [
					['repository' => ['nameWithOwner' => 'acme/secret', 'isPrivate' => true], 'contributions' => ['totalCount' => 90]],
					['repository' => ['nameWithOwner' => 'nextcloud/server', 'isPrivate' => false], 'contributions' => ['totalCount' => 10]],
					['repository' => ['nameWithOwner' => 'juliusknorr/wrapped', 'isPrivate' => false], 'contributions' => ['totalCount' => 20]],
				],
			]]]]);

		$this->assertSame([
			'contributions' => 200,
			'commits' => 120,
			'pullRequests' => 30,
			'reviews' => 45,
			'issues' => 5,
			'topRepos' => [['name' => 'juliusknorr/wrapped', 'commits' => 20], ['name' => 'nextcloud/server', 'commits' => 10]],
			'days' => ['2026-01-05' => 3, '2026-03-02' => 7],
		], $this->stats($github)->github('alice', ...$this->year()));
	}

	public function testGithubAsksNothingWithoutAConnection(): void {
		$github = $this->createMock(GithubAPIService::class);
		$github->method('isUserConnected')->willReturn(false);
		$github->expects($this->never())->method('request');
		$this->assertNull($this->stats($github)->github('alice', ...$this->year()));
	}

	public function testGithubErrorsMeanNoSlide(): void {
		$github = $this->createMock(GithubAPIService::class);
		$github->method('isUserConnected')->willReturn(true);
		$github->method('request')->willReturn(['error' => 'Bad credentials']);
		$this->assertNull($this->stats($github)->github('alice', ...$this->year()));
	}

	public function testZammadCountsClosedAndCreatedTickets(): void {
		$zammad = $this->createMock(ZammadAPIService::class);
		$queries = [];
		$zammad->method('request')->willReturnCallback(function (string $userId, string $endPoint, array $params = []) use (&$queries): array {
			if ($endPoint === 'users/me') {
				return ['id' => 7];
			}
			$this->assertSame('true', $params['only_total_count']);
			$queries[] = $params['query'];
			return ['total_count' => str_starts_with($params['query'], 'owner_id') ? 340 : 12];
		});

		$this->assertSame(['closed' => 340, 'created' => 12], $this->stats(zammad: $zammad)->zammad('alice', 2026));
		$this->assertSame([
			'owner_id:7 AND close_at:[2026-01-01 TO 2026-12-31]',
			'created_by_id:7 AND created_at:[2026-01-01 TO 2026-12-31]',
		], $queries);
	}

	public function testThrowingIntegrationsMeanNoSlide(): void {
		$github = $this->createMock(GithubAPIService::class);
		$github->method('isUserConnected')->willReturn(true);
		$github->method('request')->willThrowException(new \RuntimeException('Could not detect any host'));
		$zammad = $this->createMock(ZammadAPIService::class);
		$zammad->method('request')->willThrowException(new \RuntimeException('Could not detect any host'));
		$stats = $this->stats($github, $zammad);
		$this->assertNull($stats->github('alice', ...$this->year()));
		$this->assertNull($stats->zammad('alice', 2026));
	}

	public function testZammadStopsAskingASlowServer(): void {
		$zammad = $this->createMock(ZammadAPIService::class);
		$zammad->expects($this->once())->method('request')->with('alice', 'users/me')->willReturnCallback(function (): array {
			usleep(1000);
			return ['id' => 7];
		});
		$this->assertNull($this->stats(zammad: $zammad, impatient: true)->zammad('alice', 2026));
	}

	public function testZammadAsksNothingWithoutAToken(): void {
		$zammad = $this->createMock(ZammadAPIService::class);
		$zammad->expects($this->never())->method('request');
		$this->assertNull($this->stats(zammad: $zammad, zammadToken: '')->zammad('alice', 2026));
	}

	public function testZammadWithoutSearchResultsMeansNoSlide(): void {
		$zammad = $this->createMock(ZammadAPIService::class);
		$zammad->method('request')->willReturnCallback(fn (string $userId, string $endPoint): array => $endPoint === 'users/me' ? ['id' => 7] : ['tickets' => []]);
		$this->assertNull($this->stats(zammad: $zammad)->zammad('alice', 2026));
	}
}
