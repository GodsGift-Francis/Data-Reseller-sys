<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderChannel;
use App\Services\OrderingFlow;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Multi-gateway USSD callback for *415*13*1226#.
 *
 * Supports Ghana's three standard USSD aggregator protocols out of the box:
 *   - Arkesel / Nalo (default JSON: sessionID, msisdn, userData, newSession)
 *   - Hubtel         (JSON: SessionId, Mobile, Message, Type=Initiation|Response|Release)
 *   - Africa's Talking (form/JSON: sessionId, phoneNumber, text cumulative with *, CON/END reply)
 *
 * Sessions live in Cache (180s TTL). Replies are trimmed on line boundaries to 160 chars
 * so a handset never truncates a GHS price in half.
 */
class UssdController extends Controller
{
    private const SESSION_TTL_SECONDS = 180;

    private const SCREEN_LIMIT = 160;

    public function handle(Request $request, OrderingFlow $flow, SettingsService $settings): SymfonyResponse
    {
        $gateway = $this->detectGateway($request, $settings);

        if (! $this->isAuthorized($request, $settings)) {
            return $this->respond($gateway, 'Unauthorized USSD request.', false, '', '', 401);
        }

        $parsed = $this->parseRequest($request, $gateway);
        $sessionId = $parsed['session_id'];
        $msisdn = $parsed['msisdn'];
        $input = $parsed['input'];
        $isNew = $parsed['is_new'];
        $userId = $parsed['user_id'];

        if ($sessionId === '' || $msisdn === '') {
            return $this->respond($gateway, 'Bad request.', false, $sessionId, $msisdn, 400, $userId);
        }

        if (! (bool) $settings->get('ussd.enabled', true)) {
            return $this->respond($gateway, 'USSD ordering is temporarily unavailable. Try again shortly.', false, $sessionId, $msisdn, 200, $userId);
        }

        $key = 'ussd:' . $sessionId;
        $brand = (string) $settings->get('business.name', 'Datari');

        if ($isNew) {
            Cache::forget($key);
            Cache::put($key, ['step' => 'menu'], self::SESSION_TTL_SECONDS);

            return $this->respond(
                $gateway,
                "{$brand}\n1. Buy for my line\n2. Buy for another line\n3. Track order",
                true,
                $sessionId,
                $msisdn,
                200,
                $userId,
            );
        }

        $state = Cache::get($key, ['step' => 'menu']);
        $result = $flow->advance($state, $input, $msisdn, OrderChannel::Ussd);

        if ($result['terminal']) {
            Cache::forget($key);
        } else {
            Cache::put($key, $result['state'], self::SESSION_TTL_SECONDS);
        }

        return $this->respond($gateway, $result['reply'], ! $result['terminal'], $sessionId, $msisdn, 200, $userId);
    }

    private function detectGateway(Request $request, SettingsService $settings): string
    {
        $configured = strtolower((string) $settings->get('ussd.gateway', 'auto'));
        if (in_array($configured, ['arkesel', 'nalo', 'hubtel', 'africastalking'], true)) {
            return $configured;
        }

        if ($request->has('SessionId') || $request->has('Mobile') || $request->has('Type')) {
            return 'hubtel';
        }

        if ($request->has('phoneNumber') || $request->has('serviceCode') || ($request->has('sessionId') && $request->has('text'))) {
            return 'africastalking';
        }

        return 'arkesel';
    }

    /**
     * @return array{session_id: string, msisdn: string, input: string, is_new: bool, user_id: string}
     */
    private function parseRequest(Request $request, string $gateway): array
    {
        if ($gateway === 'hubtel') {
            $type = strtolower((string) $request->input('Type', 'Initiation'));

            return [
                'session_id' => (string) $request->input('SessionId', ''),
                'msisdn' => (string) $request->input('Mobile', ''),
                'input' => (string) $request->input('Message', ''),
                'is_new' => $type === 'initiation',
                'user_id' => (string) $request->input('ClientState', ''),
            ];
        }

        if ($gateway === 'africastalking') {
            $rawText = (string) $request->input('text', '');
            $parts = $rawText === '' ? [] : explode('*', $rawText);
            $lastSegment = $parts === [] ? '' : (string) end($parts);

            return [
                'session_id' => (string) $request->input('sessionId', ''),
                'msisdn' => (string) $request->input('phoneNumber', ''),
                'input' => $lastSegment,
                'is_new' => $rawText === '',
                'user_id' => '',
            ];
        }

        // Arkesel / Nalo convention
        return [
            'session_id' => (string) $request->input('sessionID', $request->input('session_id', '')),
            'msisdn' => (string) $request->input('msisdn', $request->input('phoneNumber', '')),
            'input' => (string) $request->input('userData', $request->input('text', '')),
            'is_new' => filter_var($request->input('newSession', false), FILTER_VALIDATE_BOOL),
            'user_id' => (string) $request->input('userID', ''),
        ];
    }

    private function isAuthorized(Request $request, SettingsService $settings): bool
    {
        $secret = (string) ($settings->get('ussd.webhook_secret') ?: '');
        if ($secret === '') {
            return true;
        }

        $provided = (string) (
            $request->header('X-USSD-Secret')
            ?: $request->bearerToken()
            ?: $request->query('token', '')
        );

        return $provided !== '' && hash_equals($secret, $provided);
    }

    /**
     * A truncated USSD screen is worse than a short one: the customer sees half a
     * price. Trim on a line boundary so a bundle is never cut in half.
     */
    private function respond(
        string $gateway,
        string $message,
        bool $continue,
        string $sessionId,
        string $msisdn,
        int $status = 200,
        string $userId = '',
    ): SymfonyResponse {
        $message = $this->trimToScreenLimit($message);

        if ($gateway === 'africastalking') {
            $prefix = $continue ? 'CON ' : 'END ';

            return new Response($prefix . $message, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        if ($gateway === 'hubtel') {
            return response()->json([
                'ResponseCode' => $status >= 400 ? '0001' : '0000',
                'Type' => $continue ? 'Response' : 'Release',
                'Message' => $message,
                'SessionId' => $sessionId,
                'Mobile' => $msisdn,
                'ClientState' => $userId,
            ], $status);
        }

        // Arkesel / Nalo
        $payload = [
            'message' => $message,
            'continueSession' => $continue,
        ];

        if ($userId !== '') {
            $payload['userID'] = $userId;
        }
        if ($sessionId !== '') {
            $payload['sessionID'] = $sessionId;
        }
        if ($msisdn !== '') {
            $payload['msisdn'] = $msisdn;
        }

        return response()->json($payload, $status);
    }

    private function trimToScreenLimit(string $message): string
    {
        if (mb_strlen($message) <= self::SCREEN_LIMIT) {
            return $message;
        }

        $lines = explode("\n", $message);
        $out = '';

        foreach ($lines as $line) {
            if (mb_strlen($out . $line) + 1 > self::SCREEN_LIMIT) {
                break;
            }
            $out .= ($out === '' ? '' : "\n") . $line;
        }

        return $out;
    }
}
