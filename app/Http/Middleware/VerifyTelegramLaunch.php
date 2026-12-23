<?php

namespace App\Http\Middleware;

use App\Enums\Feature;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyTelegramLaunch
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = config('telegraph.mini_app_token');
        abort_unless(filled($token), 503);

        $fields = [];
        foreach (explode('&', $request->bearerToken() ?? '') as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, null);
            abort_if($value === null || ! preg_match('/^[a-z_]+$/D', $key) || isset($fields[$key]), 401);
            $fields[$key] = urldecode($value);
        }

        $hash = $fields['hash'] ?? '';
        unset($fields['hash']);
        ksort($fields);
        $lines = [];
        foreach ($fields as $key => $value) {
            $lines[] = $key.'='.$value;
        }

        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        abort_unless(hash_equals(hash_hmac('sha256', implode("\n", $lines), $secret), $hash), 401);
        $age = now()->timestamp - (int) ($fields['auth_date'] ?? 0);
        abort_if($age < -30 || $age > 900, 401);

        $id = json_decode($fields['user'] ?? '', true)['id'] ?? null;
        abort_unless(is_int($id) && $id > 0, 401);
        $user = User::where('telegram_chat_id', (string) $id)->first();
        abort_unless($user && $user->hasVerifiedEmail() && ! $user->vaultIsArmed() && $user->hasFeature(Feature::TelegramBot), 403);

        $request->setUserResolver(fn (): User => $user);

        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
