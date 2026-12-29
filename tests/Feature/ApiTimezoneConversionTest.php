<?php

namespace Tests\Feature;

use App\Http\Middleware\ConvertApiTimezone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTimezoneConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_middleware_converts_nested_utc_timestamps_to_ist(): void
    {
        $this->withoutExceptionHandling();

        Route::get('/api/v1/timezone-conversion-test', fn () => response()->json([
            'timestamp' => '2027-01-06T18:30:00.000000Z',
            'nested' => [
                'timestamp' => '2027-01-06T18:30:00+00:00',
            ],
        ]))->middleware('api');

        $this->getJson('/api/v1/timezone-conversion-test')
            ->assertOk()
            ->assertJsonPath('timestamp', '2027-01-07T00:00:00+05:30')
            ->assertJsonPath('nested.timestamp', '2027-01-07T00:00:00+05:30');
    }

    public function test_middleware_leaves_date_only_naive_and_non_utc_values_unchanged(): void
    {
        $middleware = new ConvertApiTimezone();
        $request = Request::create('/api/v1/test');
        $response = $middleware->handle($request, fn () => new JsonResponse([
            'date' => '2027-01-07',
            'naive' => '2027-01-06T18:30:00',
            'ist' => '2027-01-07T00:00:00+05:30',
            'other_offset' => '2027-01-06T18:30:00+02:00',
        ]));

        $this->assertSame([
            'date' => '2027-01-07',
            'naive' => '2027-01-06T18:30:00',
            'ist' => '2027-01-07T00:00:00+05:30',
            'other_offset' => '2027-01-06T18:30:00+02:00',
        ], $response->getData(true));
    }

    public function test_middleware_does_not_change_non_api_or_non_json_responses(): void
    {
        $middleware = new ConvertApiTimezone();
        $webRequest = Request::create('/web/test');
        $webResponse = $middleware->handle($webRequest, fn () => new JsonResponse([
            'timestamp' => '2027-01-06T18:30:00Z',
        ]));
        $apiRequest = Request::create('/api/v1/test');
        $nonJsonResponse = $middleware->handle($apiRequest, fn () => new Response(
            '2027-01-06T18:30:00Z'
        ));

        $this->assertSame(
            '2027-01-06T18:30:00Z',
            $webResponse->getData(true)['timestamp']
        );
        $this->assertSame('2027-01-06T18:30:00Z', $nonJsonResponse->getContent());
    }
}
