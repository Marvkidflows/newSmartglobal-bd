<?php
// LOCATION: app/Support/FrontendRedirect.php   (NEW FILE — STAGE 1 close-out)
//
// ONE place that decides where a legacy backend URL (GET /register..., GET /login) sends a visitor in the React app.
//   * The target comes ONLY from configuration (config('app.frontend_url')) — never from the request — so it cannot be an open redirect.
//   * Only an allow-listed set of query parameters is forwarded, each validated by the caller-supplied pattern.
//   * STAGING GUARD: outside production, FRONTEND_URL must be set EXPLICITLY in the environment. The code default is the production website,
//     so a staging backend that forgot to set it would silently send its visitors to production. In that case this returns null (-> 404)
//     and logs a warning instead.
//   * Returns null (-> 404, never a junk redirect or a redirect loop) when the URL is not a plain absolute http(s) URL (no query, fragment or
//     credentials), or is the SAME origin as this backend with no path prefix.

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class FrontendRedirect
{
    /**
     * @param  string                $path       e.g. '/register' or '/login' (appended to the frontend base URL)
     * @param  array<string,string>  $allowQuery request query parameter name => regex its value must fully match to be forwarded
     */
    public static function target(Request $request, string $path, array $allowQuery = []): ?string
    {
        if (! app()->environment('production') && ! config('app.frontend_url_explicit')) {
            Log::warning('FRONTEND_URL is not explicitly set in a non-production environment; refusing to redirect to the default (production) frontend.', ['path' => $path]);
            return null;
        }

        $base  = rtrim(trim((string) config('app.frontend_url')), '/');
        $parts = parse_url($base);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        // Same origin as this backend and no path prefix: the path would redirect to itself.
        $origin = strtolower($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        if ($origin === strtolower($request->getSchemeAndHttpHost()) && rtrim($parts['path'] ?? '', '/') === '') {
            return null;
        }

        $url   = $base . '/' . ltrim($path, '/');
        $query = [];
        foreach ($allowQuery as $name => $pattern) {
            $value = $request->query($name);
            if (is_string($value) && preg_match($pattern, $value) === 1) {
                $query[$name] = $value;
            }
        }

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }
}
