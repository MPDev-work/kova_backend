<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApiPerformanceMiddleware
{
    private const GZIP_MIN_BYTES = 1024;

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return $response;
        }

        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        $isCompressibleType = str_contains($contentType, 'application/json')
            || str_contains($contentType, 'application/xml')
            || str_contains($contentType, 'text/xml');

        if (! $isCompressibleType) {
            return $response;
        }

        $content = (string) $response->getContent();
        $isReadMethod = $request->isMethod('GET') || $request->isMethod('HEAD');

        if ($isReadMethod) {
            $etag = 'W/"'.sha1($content).'"';
            $response->headers->set('ETag', $etag);

            if ($this->isAnonymousPublicCacheable($request)) {
                $response->headers->set('Cache-Control', 'public, max-age=30, stale-while-revalidate=120');
            } else {
                $response->headers->set('Cache-Control', 'private, no-cache');
            }

            $this->appendVary($response, 'Accept-Encoding');
            $this->appendVary($response, 'Authorization');

            $ifNoneMatch = (string) $request->headers->get('If-None-Match', '');
            if ($ifNoneMatch !== '') {
                $candidates = array_filter(array_map('trim', explode(',', $ifNoneMatch)));
                if (in_array($etag, $candidates, true) || in_array('*', $candidates, true)) {
                    return $response->setNotModified();
                }
            }
        }

        if ($this->shouldGzip($request, $response, $content)) {
            $compressed = gzencode($content, 6);
            if ($compressed !== false) {
                $response->setContent($compressed);
                $response->headers->set('Content-Encoding', 'gzip');
                $response->headers->set('Content-Length', (string) strlen($compressed));
                $this->appendVary($response, 'Accept-Encoding');
            }
        }

        return $response;
    }

    protected function isAnonymousPublicCacheable(Request $request): bool
    {
        if ($request->bearerToken() || $request->headers->has('Authorization')) {
            return false;
        }

        return $request->is(
            'api/v1/settings',
            'api/v1/categories*',
            'api/v1/shipping/provinces',
            'api/v1/products*',
            'api/v1/stores*',
            'api/v1/promotions',
            'api/v1/sitemap.xml'
        );
    }

    protected function shouldGzip(Request $request, Response $response, string $content): bool
    {
        if (strlen($content) < self::GZIP_MIN_BYTES) {
            return false;
        }

        if (app()->runningUnitTests() && $request->headers->get('X-Enable-Gzip') !== '1') {
            return false;
        }

        if (! str_contains(strtolower((string) $request->header('Accept-Encoding', '')), 'gzip')) {
            return false;
        }

        if ($response->headers->has('Content-Encoding')) {
            return false;
        }

        if (filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return function_exists('gzencode');
    }

    protected function appendVary(Response $response, string $header): void
    {
        $existing = array_filter(array_map(
            static fn ($item) => trim($item),
            explode(',', (string) $response->headers->get('Vary', ''))
        ));

        foreach ($existing as $item) {
            if (strcasecmp($item, $header) === 0) {
                return;
            }
        }

        $existing[] = $header;
        $response->headers->set('Vary', implode(', ', $existing));
    }
}
