<?php

namespace Tests\Feature;

use App\Http\Middleware\LogRequestTraffic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SystemIntegrityTrafficRecorderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_recorder_counts_method_groups_and_status_classes_per_minute(): void
    {
        $middleware = new LogRequestTraffic();
        $nowMinute = (int) floor(microtime(true) / 60);
        $nowHour = (int) floor(microtime(true) / 3600);
        $cases = [
            ['GET', 200, 'GET', '2xx'],
            ['POST', 302, 'POST', '3xx'],
            ['PUT', 404, 'PUT', '4xx'],
            ['PATCH', 503, 'PATCH', '5xx'],
            ['DELETE', 201, 'DELETE', '2xx'],
            ['OPTIONS', 204, 'OTHER', '2xx'],
            ['HEAD', 200, 'OTHER', '2xx'],
        ];

        foreach ($cases as [$method, $status, $bucketMethod, $bucketClass]) {
            $request = Request::create('/resource', $method, server: ['REMOTE_ADDR' => '192.0.2.10']);
            $response = $middleware->handle($request, fn () => new Response('', $status));
            $this->assertSame($status, $response->getStatusCode());
        }

        foreach (['GET' => 1, 'POST' => 1, 'PUT' => 1, 'PATCH' => 1, 'DELETE' => 1, 'OTHER' => 2] as $method => $count) {
            $this->assertSame(
                $count,
                Cache::get("system-integrity:traffic:{$nowMinute}:method:{$method}")
            );
        }
        foreach (['2xx' => 4, '3xx' => 1, '4xx' => 1, '5xx' => 1] as $class => $count) {
            $this->assertSame(
                $count,
                Cache::get("system-integrity:traffic:{$nowMinute}:status:{$class}")
            );
        }

        $this->assertSame(7, Cache::get("system-integrity:traffic:{$nowMinute}:total"));
        $this->assertNotNull(Cache::get('system-integrity:traffic:since'));
        $this->assertNotNull(Cache::get('system-integrity:traffic:hourly-since'));
        foreach (['GET' => 1, 'POST' => 1, 'PUT' => 1, 'PATCH' => 1, 'DELETE' => 1, 'OTHER' => 2] as $method => $count) {
            $this->assertSame($count, Cache::get("system-integrity:traffic:hour:{$nowHour}:method:{$method}"));
        }
        foreach (['2xx' => 4, '3xx' => 1, '4xx' => 1, '5xx' => 1] as $class => $count) {
            $this->assertSame($count, Cache::get("system-integrity:traffic:hour:{$nowHour}:status:{$class}"));
        }
    }

    public function test_recorder_skips_health_and_dashboard_requests(): void
    {
        $middleware = new LogRequestTraffic();
        $requests = [
            Request::create('/up', 'GET', server: ['REMOTE_ADDR' => '192.0.2.10']),
            Request::create('/dashboard?refresh=1', 'GET', server: ['REMOTE_ADDR' => '192.0.2.10']),
            Request::create('/index.php', 'HEAD', server: ['REMOTE_ADDR' => '192.0.2.10']),
            Request::create('/anything', 'GET', server: ['REMOTE_ADDR' => '127.0.0.1']),
        ];

        foreach ($requests as $request) {
            $middleware->handle($request, fn () => new Response('', 200));
        }

        $this->assertNull(Cache::get('system-integrity:traffic:since'));
    }

    public function test_web_requests_increment_integrity_traffic_counters(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->get('/login');

        $minute = (int) floor(microtime(true) / 60);
        $this->assertNotNull(Cache::get('system-integrity:traffic:since'));
        $this->assertGreaterThan(
            0,
            Cache::get("system-integrity:traffic:{$minute}:method:GET", 0)
        );
    }

    public function test_cache_failure_never_breaks_the_response(): void
    {
        Cache::shouldReceive('add')->andThrow(new RuntimeException('Cache error must not escape.'));

        $response = (new LogRequestTraffic())->handle(
            Request::create('/resource', 'GET', server: ['REMOTE_ADDR' => '192.0.2.10']),
            fn () => new Response('response survived', 202)
        );

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('response survived', $response->getContent());
    }
}
