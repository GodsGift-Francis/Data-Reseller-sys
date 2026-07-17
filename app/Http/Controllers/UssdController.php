<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderChannel;
use App\Services\OrderingFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The USSD gateway callback for *415*13*1226#.
 *
 * USSD is unforgiving in two ways that shape this code:
 *
 *   1. Sessions die in about 90 seconds and the gateway holds no state, so the
 *      state must be ours. It goes in the cache, keyed by the gateway's session id,
 *      with a short TTL. The database would be overkill for something that lives
 *      ninety seconds and is abandoned more often than completed.
 *
 *   2. The screen is roughly 160 characters. Anything longer is truncated by the
 *      handset, silently. So replies are trimmed hard, and the bundle menu is
 *      paged rather than dumped.
 *
 * Response shape follows the Nalo/Arkesel convention. If your gateway differs, only
 * this controller changes; the flow does not.
 */
class UssdController extends Controller
{
    private const SESSION_TTL_SECONDS = 180;

    private const SCREEN_LIMIT = 160;

    public function handle(Request $request, OrderingFlow $flow): JsonResponse
    {
        $sessionId = (string) $request->input('sessionID', $request->input('session_id', ''));
        $msisdn = (string) $request->input('msisdn', $request->input('phoneNumber', ''));
        $input = (string) $request->input('userData', $request->input('text', ''));
        $isNew = filter_var($request->input('newSession', false), FILTER_VALIDATE_BOOL);

        if ($sessionId === '' || $msisdn === '') {
            return response()->json(['message' => 'Bad request.', 'continueSession' => false], 400);
        }

        $key = 'ussd:' . $sessionId;

        if ($isNew) {
            Cache::forget($key);

            /* The first screen must not ask for anything the gateway already told us.
               Most callers want their own line loaded, so offer that as option 1. */
            Cache::put($key, ['step' => 'number'], self::SESSION_TTL_SECONDS);

            return $this->respond(
                "Datari\nEnter the number to load, or reply 1 to load this line.",
                continue: true,
            );
        }

        $state = Cache::get($key, ['step' => 'number']);

        /* "1" on the first screen means "my own line". */
        if (($state['step'] ?? '') === 'number' && trim($input) === '1') {
            $input = $msisdn;
        }

        $result = $flow->advance($state, $input, $msisdn, OrderChannel::Ussd);

        if ($result['terminal']) {
            Cache::forget($key);
        } else {
            Cache::put($key, $result['state'], self::SESSION_TTL_SECONDS);
        }

        return $this->respond($result['reply'], continue: ! $result['terminal']);
    }

    /**
     * A truncated USSD screen is worse than a short one: the customer sees half a
     * price. Trim on a line boundary so a bundle is never cut in half.
     */
    private function respond(string $message, bool $continue): JsonResponse
    {
        if (mb_strlen($message) > self::SCREEN_LIMIT) {
            $lines = explode("\n", $message);
            $out = '';

            foreach ($lines as $line) {
                if (mb_strlen($out . $line) + 1 > self::SCREEN_LIMIT) {
                    break;
                }
                $out .= ($out === '' ? '' : "\n") . $line;
            }

            $message = $out;
        }

        return response()->json([
            'message' => $message,
            'continueSession' => $continue,
        ]);
    }
}
