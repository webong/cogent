<?php

declare(strict_types=1);

namespace Webong\Cogent\Http\Migrate;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class VersionMiddleware
{
    public function __construct(private readonly VersionMigrator $migrator)
    {
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $resolver = config('cogent.api_versions.resolver');

        if (is_string($resolver) && class_exists($resolver)) {
            $resolver = app($resolver);
        }

        if ($resolver !== null && ! is_callable($resolver)) {
            throw new InvalidArgumentException('The Cogent API version resolver must be callable.');
        }

        $version = $resolver !== null
            ? $resolver($request)
            : $request->header(config('cogent.api_versions.header', 'X-API-Version'), $this->migrator->currentVersion);

        if (! is_string($version) || $version === '') {
            return $this->unsupportedVersion();
        }

        try {
            $this->migrator->up($request, $version);
        } catch (UnsupportedVersionException) {
            return $this->unsupportedVersion();
        }

        $request->attributes->set('cogent.api_version', $version);
        $response = $next($request);
        $this->migrator->down($response, $version);

        return $response;
    }

    private function unsupportedVersion(): JsonResponse
    {
        return new JsonResponse(['error' => 'Unsupported API version', 'code' => 'INVALID_API_VERSION'], 400);
    }
}
