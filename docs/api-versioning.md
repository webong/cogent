# API version migrations

Cogent can keep one current Laravel API contract while serving clients pinned to older versions. Add `version.migrate` to the routes that use this feature. Requests are upgraded before your controller runs, and responses are downgraded on the way out.

## Configure versions

Publish Cogent's config and set `api_versions` in `config/cogent.php`:

```php
'api_versions' => [
    'current' => '2024-02-01',
    'versions' => [
        '2024-01-01' => [App\Api\Migrations\SplitName::class],
    ],
    'header' => 'X-API-Version',
    'resolver' => null,
],
```

List older versions from oldest to newest. A migration listed under an older version translates between that version and the next one. For a client on `2024-01-01`, request migrations run toward the current version, and response migrations run back toward `2024-01-01`. A missing version header selects the current version. An unsupported version returns HTTP 400 with `INVALID_API_VERSION`.

## Write a migration

```php
use Webong\Cogent\Http\Migrate\Migration;
use Webong\Cogent\Http\Migrate\Payload;

final class SplitName extends Migration
{
    public function up(Payload $payload): void
    {
        $payload->split(
            'name',
            into: ['first_name', 'last_name'],
            using: fn (string $name): array => array_pad(explode(' ', $name, 2), 2, ''),
        );
    }

    public function down(Payload $payload): void
    {
        $payload->combine(
            ['first_name', 'last_name'],
            into: 'name',
            using: fn (string $first, string $last): string => $last === '' ? $first : "{$first} {$last}",
        );
    }
}
```

Cogent reads and writes the request, JSON response, or array payload around these methods. `rename($from, $to)` handles a simple field rename. `map(fn (array $fields): array => ...)` handles changes to nested or unusual shapes. The field operations skip payloads that lack their source fields. For changes to headers or status codes, `request()` and `response()` expose the underlying HTTP objects when present.

## Apply it to routes

```php
Route::middleware('version.migrate')->group(function () {
    Route::post('/users', [UserController::class, 'store']);
});
```

Put `version.migrate` before `remember.response` when both are on a route. The cache then stores the current response, and each request receives the version it selected. The resolved version is available as `$request->attributes->get('cogent.api_version')`.

To resolve a version from an account or another source, set `resolver` to an invokable class that accepts `Request` and returns a version string. A class name works with Laravel's config cache.

## Version a webhook payload

```php
use Webong\Cogent\Http\Migrate\VersionMigrator;

$payload = $currentPayload;
app(VersionMigrator::class)->down($payload, $endpoint->api_version);
```

The data migrator applies the same `down()` steps in the same order as HTTP responses.
