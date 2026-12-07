<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Webong\Cogent\Cache\CacheEvents;
use Webong\Cogent\Cogent;
use Webong\Cogent\Events\CacheSkipped;
use Webong\Cogent\Http\Middleware\RememberResponseMiddleware;
use Webong\Cogent\Resources\ResourcePlan;
use Webong\Cogent\Tests\Fixtures\Events\PostPublished;
use Webong\Cogent\Tests\Fixtures\Events\PostRetitled;
use Webong\Cogent\Tests\Fixtures\Http\OrderController;
use Webong\Cogent\Tests\Fixtures\Models\Post;
use Webong\Cogent\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    ResourcePlan::flush();
    OrderController::$calls = 0;
    OrderController::$status = 200;

    config([
        'cogent.domains' => ['posts'],
        'cogent.registry' => ['posts' => ['list', 'detail']],
        'cogent.surfaces' => [
            'list' => ['enabled' => true, 'ttl' => 60],
            'detail' => ['enabled' => true, 'ttl' => 60],
        ],
    ]);

    $cached = [SubstituteBindings::class, 'remember.response'];

    Route::get('/posts', [OrderController::class, 'index'])->middleware($cached)->name('posts.index');
    Route::get('/posts/mine', [OrderController::class, 'mine'])->middleware($cached)->name('posts.mine');
    Route::get('/posts/{post}', [OrderController::class, 'show'])->middleware($cached)->name('posts.show');
    Route::getRoutes()->refreshNameLookups();

    $this->post = Post::query()->create([
        'user_id' => User::query()->create(['name' => 'Ada'])->id,
        'title' => 'First post',
    ]);
});

afterEach(function (): void {
    Cogent::flush();
    CacheEvents::flush();
});

// --- #[RememberResponse] on a real route --------------------------------------

it('caches a routed response and replays its status and headers', function (): void {
    OrderController::$status = 201;

    $this->getJson('/posts/'.$this->post->id)->assertStatus(201)->assertJson(['call' => 1]);

    $this->getJson('/posts/'.$this->post->id)
        ->assertStatus(201)
        ->assertHeader('x-order', 'yes')
        ->assertJson(['call' => 1]);

    expect(OrderController::$calls)->toBe(1);
});

it('does not cache error responses', function (): void {
    Event::fake([CacheSkipped::class]);
    OrderController::$status = 500;

    $this->getJson('/posts/'.$this->post->id)->assertStatus(500);
    OrderController::$status = 200;
    $this->getJson('/posts/'.$this->post->id)->assertOk()->assertJson(['call' => 2]);

    expect(OrderController::$calls)->toBe(2);
    Event::assertDispatched(CacheSkipped::class);
});

it('stores the entry only after the response is sent with afterResponse', function (): void {
    $route = Route::getRoutes()->getByName('posts.index');
    $request = Request::create('/posts');
    $request->setRouteResolver(fn () => $route->bind($request));

    $response = app(RememberResponseMiddleware::class)->handle($request, fn () => new JsonResponse(['call' => 1]));

    // The response is ready, the write is still pending.
    expect($response->getContent())->toBe('{"call":1}')
        ->and(app(DeferredCallbackCollection::class))->toHaveCount(1);

    $this->getJson('/posts')->assertJson(['call' => 1]); // a real request misses meanwhile
    expect(OrderController::$calls)->toBe(1);

    $this->getJson('/posts')->assertJson(['call' => 1]); // stored once its response was sent
    expect(OrderController::$calls)->toBe(1);
});

it('reads the after_response default from the surface config', function (): void {
    config(['cogent.surfaces.detail.after_response' => true]);

    $this->withoutDefer();
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 1]);
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 1]);

    expect(OrderController::$calls)->toBe(1);
});

// --- #[ForgetsCache] -----------------------------------------------------------

it('forgets the domain entry for the model the event carries', function (): void {
    $this->getJson('/posts/'.$this->post->id);

    event(new PostPublished($this->post, public: false)); // when: isPublic() returns false: keeps the entry
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 1]);

    event(new PostRetitled($this->post));
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 2]);
});

it('forgets a whole surface', function (): void {
    $this->withoutDefer();
    $this->getJson('/posts');
    $this->getJson('/posts/'.$this->post->id);

    event(new PostPublished($this->post, public: false));

    $this->getJson('/posts')->assertJson(['call' => 3]);                     // list forgotten
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 2]);   // detail kept
});

it('skips raw tags whose placeholders the event cannot fill', function (): void {
    $this->getJson('/posts/'.$this->post->id);

    // {team} is null: only cogent:posts:{id} is forgotten, never "cogent:team:".
    event(new PostRetitled($this->post, team: null));

    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 2]);
});

it('forgets through a closure that inspects the payload', function (): void {
    Cogent::forgetOn(PostRetitled::class, fn (PostRetitled $event) => $event->team === 'blue'
        ? ['cogent:surface:detail']
        : []);

    $other = Post::query()->create(['user_id' => $this->post->user_id, 'title' => 'Other']);
    $this->getJson('/posts/'.$other->id);

    event(new PostRetitled($this->post, team: 'red'));
    $this->getJson('/posts/'.$other->id)->assertJson(['call' => 1]);

    event(new PostRetitled($this->post, team: 'blue'));
    $this->getJson('/posts/'.$other->id)->assertJson(['call' => 2]);
});

it('throws when a condition names a method the event does not have', function (): void {
    $event = new #[\Webong\Cogent\Attributes\ForgetsCache(surfaces: ['list'], when: 'nope')] class {};

    event($event);
})->throws(InvalidArgumentException::class, 'The cache condition [nope] is not a method');

// --- #[WarmsCache] / Cogent::warmOn() ------------------------------------------

it('re-renders the route when the event fires so the next request is a hit', function (): void {
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 1]);

    event(new PostPublished($this->post));

    // The event re-rendered the route (warming overwrites even a fresh entry)...
    expect(OrderController::$calls)->toBe(2);

    // ...so the next real request is a hit on the warmed entry.
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 2]);
    expect(OrderController::$calls)->toBe(2);
});

it('forgets a cached response when a model it rendered is saved', function (): void {
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 1]);

    $this->post->update(['title' => 'Renamed']);

    $this->getJson('/posts/'.$this->post->id)->assertJson(['title' => 'Renamed', 'call' => 2]);
});

it('does not warm when the condition returns false', function (): void {
    event(new PostPublished($this->post, public: false));

    expect(OrderController::$calls)->toBe(0);
});

it('warms per-user entries as the user the closure picks', function (): void {
    $grace = User::query()->create(['name' => 'Grace']);

    Cogent::warmOn(
        PostRetitled::class,
        fn (PostRetitled $event) => $event->team === 'blue' ? route('posts.mine') : null,
        as: fn () => $grace,
        afterResponse: false,
    );

    event(new PostRetitled($this->post, team: 'red'));
    expect(OrderController::$calls)->toBe(0);

    event(new PostRetitled($this->post, team: 'blue'));
    expect(OrderController::$calls)->toBe(1)
        ->and(auth()->guard()->hasUser())->toBeFalse();

    $this->actingAs($grace)->getJson('/posts/mine')->assertJson(['user' => $grace->id, 'call' => 1]);
    expect(OrderController::$calls)->toBe(1);
});

it('warms after the response when the event fires during a request', function (): void {
    Route::get('/publish/{post}', function (Post $post) {
        event(new PostRetitled($post, team: 'blue'));

        return ['published' => true];
    })->middleware(SubstituteBindings::class);

    Cogent::warmOn(PostRetitled::class, fn (PostRetitled $event) => route('posts.show', $event->post));

    $this->getJson('/publish/'.$this->post->id)->assertJson(['published' => true]);

    expect(OrderController::$calls)->toBe(1);
    $this->getJson('/posts/'.$this->post->id)->assertJson(['call' => 1]);
});
