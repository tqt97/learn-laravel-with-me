<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureIdempotency
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if (! $key) {
            return $next($request);
        }

        $owner = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
        $keyHash = hash('sha256', $key);
        $fingerprint = hash('sha256', serialize([
            $request->method(),
            $request->path(),
            $request->except('Idempotency-Key'),
        ]));

        return DB::transaction(function () use (
            $owner,
            $keyHash,
            $fingerprint,
            $next,
            $request
        ): Response {
            $inserted = IdempotencyKey::query()->insertOrIgnore([
                'owner' => $owner,
                'key_hash' => $keyHash,
                'fingerprint' => $fingerprint,
                'status' => 'processing',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                $record = IdempotencyKey::query()
                    ->where('owner', $owner)
                    ->where('key_hash', $keyHash)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($record->fingerprint !== $fingerprint) {
                    return response()->json([
                        'message' => 'Idempotency-Key đã được dùng cho payload khác.',
                    ], 409);
                }

                if ($record->status === 'completed') {
                    return response()->json(
                        json_decode((string) $record->response_body, true),
                        (int) $record->response_status
                    )->header('X-Idempotent-Replayed', 'true');
                }

                return response()->json([
                    'message' => 'Yêu cầu đang được xử lý, vui lòng không gửi trùng lặp.',
                ], 409);
            }

            $response = $next($request);

            if ($response->isSuccessful()) {
                IdempotencyKey::query()
                    ->where('owner', $owner)
                    ->where('key_hash', $keyHash)
                    ->update([
                        'status' => 'completed',
                        'response_status' => $response->getStatusCode(),
                        'response_body' => $response->getContent(),
                        'completed_at' => now(),
                    ]);
            } else {
                IdempotencyKey::query()
                    ->where('owner', $owner)
                    ->where('key_hash', $keyHash)
                    ->delete();
            }

            return $response;
        });
    }
}
