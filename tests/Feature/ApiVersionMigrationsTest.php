<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webong\Cogent\Http\Middleware\RememberResponseMiddleware;
use Webong\Cogent\Http\Migrate\Migration;
use Webong\Cogent\Http\Migrate\Payload;
use Webong\Cogent\Http\Migrate\VersionMigrator;
use Webong\Cogent\Http\Migrate\VersionMiddleware;

class CombinedNameMigration extends Migration
{
    public function up(Payload $payload): void
    {
        $payload->rename('name', 'full_name');
    }

    public function down(Payload $payload): void
    {
        $payload->rename('full_name', 'name');
    }
}

class SplitNameMigration extends Migration
{
    public function up(Payload $payload): void
    {
        $payload->split(
            'full_name',
            into: ['first_name', 'last_name'],
            using: fn (string $name): array => array_pad(explode(' ', $name, 2), 2, ''),
        );
    }

    public function down(Payload $payload): void
    {
        $payload->combine(
            ['first_name', 'last_name'],
            into: 'full_name',
            using: fn (string $first, string $last): string => $last === '' ? $first : "{$first} {$last}",
        );
    }
}

class FixedVersionResolver
{
    public function __invoke(Request $request): string
    {
        return '2024-02-01';
    }
}

beforeEach(function (): void {
    config(['cogent.api_versions' => [
        'current' => '2024-03-01',
        'versions' => [
            '2024-01-01' => [CombinedNameMigration::class],
            '2024-02-01' => [SplitNameMigration::class],
        ],
        'header' => 'X-API-Version',
        'resolver' => null,
    ]]);

    app()->forgetScopedInstances();

    Route::middleware('version.migrate')->post('/versioned-user', function (Request $request) {
        return response()->json([
            'first_name' => $request->input('first_name'),
            'last_name' => $request->input('last_name'),
            'version' => $request->attributes->get('cogent.api_version'),
        ]);
    });
});

it('upgrades old requests and downgrades their responses through every version', function (): void {
    $response = $this->postJson('/versioned-user', ['name' => 'Ada Lovelace'], ['X-API-Version' => '2024-01-01']);

    $response->assertOk()->assertExactJson(['name' => 'Ada Lovelace', 'version' => '2024-01-01']);
});

it('applies only the steps needed by an intermediate version', function (): void {
    $response = $this->postJson('/versioned-user', ['full_name' => 'Ada Lovelace'], ['X-API-Version' => '2024-02-01']);

    $response->assertOk()->assertExactJson(['full_name' => 'Ada Lovelace', 'version' => '2024-02-01']);
});

it('handles a single-word name in the migration example', function (): void {
    $this->postJson('/versioned-user', ['name' => 'Ada'], ['X-API-Version' => '2024-01-01'])
        ->assertOk()
        ->assertJsonPath('name', 'Ada');
});

it('uses the current contract when no version is supplied', function (): void {
    $response = $this->postJson('/versioned-user', ['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    $response->assertOk()->assertExactJson(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'version' => '2024-03-01']);
});

it('rejects unsupported versions before the controller runs', function (): void {
    $this->postJson('/versioned-user', ['name' => 'Ada Lovelace'], ['X-API-Version' => '2023-01-01'])
        ->assertStatus(400)
        ->assertJsonPath('code', 'INVALID_API_VERSION');
});

it('uses the same downgrade steps for webhook data', function (): void {
    $data = ['first_name' => 'Ada', 'last_name' => 'Lovelace'];
    app(VersionMigrator::class)->down($data, '2024-01-01');

    expect($data)->toBe(['name' => 'Ada Lovelace']);
});

it('accepts a custom version resolver', function (): void {
    config(['cogent.api_versions.resolver' => FixedVersionResolver::class]);

    $this->postJson('/versioned-user', ['full_name' => 'Ada Lovelace'])
        ->assertOk()
        ->assertJsonPath('full_name', 'Ada Lovelace');
});

it('runs API migration before response caching even when route middleware is declared in reverse order', function (): void {
    app(HttpKernel::class);

    $router = app('router');
    $route = $router->get('/versioned-with-cache', fn () => 'ok')
        ->middleware(['remember.response', 'version.migrate']);

    $middleware = $router->gatherRouteMiddleware($route);

    expect(array_search(VersionMiddleware::class, $middleware, true))
        ->toBeLessThan(array_search(RememberResponseMiddleware::class, $middleware, true));
});

it('applies field changes to query input without changing the request body', function (): void {
    $request = Request::create('/users', 'GET', ['name' => 'Ada']);
    $payload = Payload::forRequest($request);

    $payload->rename('name', 'full_name')->apply();

    expect($request->query->all())->toBe(['full_name' => 'Ada'])
        ->and($request->request->all())->toBe([]);
});

it('applies field changes to form input without changing query parameters', function (): void {
    $request = Request::create('/users?page=2', 'POST', ['name' => 'Ada']);
    $payload = Payload::forRequest($request);

    $payload->rename('name', 'full_name')->apply();

    expect($request->request->all())->toBe(['full_name' => 'Ada'])
        ->and($request->query->all())->toBe(['page' => '2']);
});

it('updates ordinary JSON responses and clears stale content length', function (): void {
    $response = new Response('{"name":"Ada"}', 200, [
        'Content-Type' => 'application/json',
        'Content-Length' => '14',
    ]);

    Payload::forResponse($response)->rename('name', 'full_name')->apply();

    expect(json_decode($response->getContent(), true))->toBe(['full_name' => 'Ada'])
        ->and($response->headers->has('Content-Length'))->toBeFalse();
});

it('leaves non-JSON responses alone when applying field operations', function (): void {
    $response = new Response('Hello', 200, ['Content-Type' => 'text/plain']);

    Payload::forResponse($response)->rename('name', 'full_name')->apply();

    expect($response->getContent())->toBe('Hello');
});

it('leaves streamed JSON responses available for custom response changes', function (): void {
    $response = new StreamedResponse(static function (): void {
    }, 200, ['Content-Type' => 'application/json']);
    $payload = Payload::forResponse($response);

    $payload->rename('name', 'full_name')->apply();

    expect($payload->response())->toBe($response);
});

it('skips missing fields and supports custom nested changes', function (): void {
    $payload = Payload::forData(['data' => ['attributes' => ['name' => 'Ada']]]);

    $payload->rename('missing', 'other')
        ->map(function (array $fields): array {
            $fields['data']['attributes']['full_name'] = $fields['data']['attributes']['name'];
            unset($fields['data']['attributes']['name']);

            return $fields;
        });

    expect($payload->data())->toBe(['data' => ['attributes' => ['full_name' => 'Ada']]]);
});
