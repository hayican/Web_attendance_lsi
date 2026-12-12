/**
 * Laravel Boost's /_boost/browser-logs is unauthenticated and CSRF-exempt; limit it to local
 * development, same-origin callers and small payloads so it cannot be used to forge or flood logs.
 */
    private const int MAX_BODY_BYTES = 65536;

        if (! $request->is('_boost/*')) {
            return $next($request);
        }

        abort_unless(app()->isLocal(), 404);

        $origin = $request->headers->get('Origin');
        abort_if($origin !== null && parse_url($origin, PHP_URL_HOST) !== $request->getHost(), 403);
        abort_if(strlen($request->getContent()) > self::MAX_BODY_BYTES, 413);
