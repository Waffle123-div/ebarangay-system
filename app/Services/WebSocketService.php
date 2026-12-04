<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebSocketService
{
    /**
     * Derive the shared secret used for signing WebSocket client tokens and authenticating /publish calls.
     */
    public static function sharedSecret(): string
    {
        $configured = (string) config('services.websocket.secret', '');
        if ($configured !== '') {
            return $configured;
        }

        $appKey = (string) config('app.key', '');
        return hash_hmac('sha256', 'ebarangay-ws-secret', $appKey);
    }

    /**
     * Issue a short-lived HMAC-signed authentication token for a browser WebSocket client.
     */
    public static function issueClientToken(?User $user, int $ttlSeconds = 3600): ?string
    {
        if (!$user) {
            return null;
        }

        $payload = [
            'uid'  => (int) $user->id,
            'role' => trim(strtolower((string) $user->role)) === 'admin' ? 'admin' : 'resident',
            'exp'  => time() + $ttlSeconds,
        ];

        $encoded = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, static::sharedSecret());

        return $encoded . '.' . $sig;
    }

    /**
     * Broadcast an event and payload to authenticated WebSocket clients.
     *
     * @param string $event
     * @param array $data
     * @return bool
     */
    public static function broadcast(string $event, array $data = []): bool
    {
        try {
            $publishUrl = (string) config('services.websocket.publish_url', 'http://127.0.0.1:8080/publish');

            $response = Http::timeout(0.8)
                ->withHeaders([
                    'X-WS-Secret' => static::sharedSecret(),
                ])
                ->post($publishUrl, [
                    'event'     => $event,
                    'data'      => $data,
                    'timestamp' => now()->toIso8601String(),
                ]);

            return $response->successful();
        } catch (\Throwable $e) {
            // Fails silently if the WebSocket daemon is offline, app remains fully functional
            Log::debug('WebSocketService broadcast unreachable: ' . $e->getMessage());
            return false;
        }
    }
}
