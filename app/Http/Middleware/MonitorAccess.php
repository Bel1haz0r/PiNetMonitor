<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Who may talk to the monitor.
 *
 *  - From the home network (private addresses) the dashboard stays open, as an
 *    appliance on a LAN usually is — unless MONITOR_PASSWORD is set, which then
 *    applies to everyone.
 *  - From anywhere else a request needs HTTPS and a credential: an access
 *    token (the phone app) or the password (a browser). A forwarded port is
 *    scanned by strangers within hours, so nothing is served without both.
 *  - Wrong credentials are counted per address and cut off after a few tries.
 *
 * The client address is the socket's: forwarding headers are not trusted, so
 * a remote caller cannot claim to be local.
 */
class MonitorAccess
{
    private const LOCAL_RANGES = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '::1/128', 'fc00::/7', 'fe80::/10'];

    private const MAX_FAILURES = 10;

    private const LOCKOUT_SECONDS = 600;

    public function handle(Request $request, Closure $next)
    {
        $ip = (string) $request->ip();
        $local = self::isLocal($ip);
        $limiter = 'monitor-auth:'.$ip;

        if (RateLimiter::tooManyAttempts($limiter, self::MAX_FAILURES)) {
            return $this->deny($request, 429, 'Too many failed attempts. Try again later.', ['Retry-After' => RateLimiter::availableIn($limiter)]);
        }

        if (! $local && ! $request->isSecure() && ! config('monitor.allow_remote_http')) {
            return $this->deny($request, 403, 'Remote access is only available over HTTPS.');
        }

        $bearer = $request->bearerToken();
        if ($bearer !== null) {
            if ($token = ApiToken::findByPlain($bearer)) {
                $token->markUsed();
                $request->attributes->set('api_token', $token);

                return $next($request);
            }
            RateLimiter::hit($limiter, self::LOCKOUT_SECONDS);

            return $this->deny($request, 401, 'Invalid access token.');
        }

        $password = (string) config('monitor.password');
        if ($password !== '') {
            $given = $request->getPassword();
            if ($given !== null && hash_equals($password, $given)) {
                return $next($request);
            }
            if ($given !== null) {
                RateLimiter::hit($limiter, self::LOCKOUT_SECONDS);
            }

            return $this->deny($request, 401, 'Authentication required.', ['WWW-Authenticate' => 'Basic realm="PiNetMonitor"']);
        }

        if ($local) {
            return $next($request);
        }

        return $this->deny($request, 401, 'An access token is required from outside the home network.');
    }

    public static function isLocal(string $ip): bool
    {
        return $ip !== '' && IpUtils::checkIp($ip, self::LOCAL_RANGES);
    }

    private function deny(Request $request, int $status, string $message, array $headers = [])
    {
        return $request->is('api/*') || $request->expectsJson()
            ? response()->json(['message' => $message], $status, $headers)
            : response($message, $status, $headers);
    }
}
