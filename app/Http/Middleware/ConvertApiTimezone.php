<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ConvertApiTimezone
{
    private const UTC_ISO_TIMESTAMP = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|\+00(?::?00)?|-00(?::?00)?)$/';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->is('api/*') || ! $response instanceof JsonResponse) {
            return $response;
        }

        $data = $response->getData(true);

        if (is_array($data)) {
            array_walk_recursive($data, function (&$value): void {
                $value = $this->convertUtcTimestamp($value);
            });
        } else {
            $data = $this->convertUtcTimestamp($data);
        }

        $response->setData($data);

        return $response;
    }

    private function convertUtcTimestamp(mixed $value): mixed
    {
        if (! is_string($value) || ! preg_match(self::UTC_ISO_TIMESTAMP, $value)) {
            return $value;
        }

        try {
            return Carbon::parse($value)
                ->setTimezone('Asia/Kolkata')
                ->format('Y-m-d\TH:i:sP');
        } catch (\Exception $e) {
            Log::warning('Unable to convert UTC ISO timestamp in API response.', [
                'exception' => $e->getMessage(),
            ]);

            return $value;
        }
    }
}
