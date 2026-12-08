<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Database\Eloquent\BroadcastableModelEventOccurred;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\AssertionFailedError;
use Webong\Cogent\Cogent;
use Webong\Cogent\Exceptions\BroadcastTooLargeException;
use Webong\Cogent\Exceptions\UserReadWhileBroadcastingException;
use Webong\Cogent\Resources\ResourcePlan;
use Webong\Cogent\Tests\Fixtures\Broadcasting\CapturingBroadcaster;
use Webong\Cogent\Tests\Fixtures\Events\PostChanged;
use Webong\Cogent\Tests\Fixtures\Events\PostRestored;
use Webong\Cogent\Tests\Fixtures\Events\PostViewed;
use Webong\Cogent\Tests\Fixtures\Events\PostViewedAsGuest;
use Webong\Cogent\Tests\Fixtures\Events\PostViewedByOwner;
use Webong\Cogent\Tests\Fixtures\Models\BroadcastingPost;
use Webong\Cogent\Tests\Fixtures\Models\Post;
use Webong\Cogent\Tests\Fixtures\Models\SlimBroadcastingPost;
use Webong\Cogent\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    ResourcePlan::flush();

    new CapturingBroadcaster;
    Broadcast::extend('capture', fn (): CapturingBroadcaster => CapturingBroadcaster::$last);
    config(['broadcasting.default' => 'capture', 'broadcasting.connections.capture' => ['driver' => 'capture']]);

    BroadcastingPost::withoutBroadcasting(function (): void {
        createComments(createPosts(User::query()->create(['name' => 'Ada']))->first(), 2);
    });
});

afterEach(function (): void {
    Cogent::flush();
});

/**
 * Queue an event, change the post, then restore the event the way a worker would.
 */
function throughTheQueue(object $event): object
{
    $job = serialize(new BroadcastEvent($event));

    Post::query()->whereKey(1)->update(['title' => 'Changed later']);
    app()->forgetScopedInstances();

    return unserialize($job)->event;
}

// --- #[Snapshot] on BroadcastsResources + SerializesPreparedModels -------------

it('renders a #[Snapshot] event at dispatch and broadcasts it from the worker without a query', function (): void {
    $event = new PostChanged(Post::query()->firstOrFail(), 'typo');
    $restored = throughTheQueue($event);
    $queries = $this->countQueries();

    expect($restored->broadcastWith())->toMatchArray([
        'post' => [
            'id' => 1,
            'title' => 'First post',
            'author' => ['id' => 1, 'name' => 'Ada', 'tags' => [], 'posts_count' => 1],
            'comments_count' => 2,
        ],
        'reason' => 'typo',
    ])
        ->and(array_map(strval(...), $restored->broadcastOn()))->toBe(['private-posts.1'])
        ->and($queries())->toBe(0);
});

it('renders in the worker without #[Snapshot]', function (): void {
    $restored = throughTheQueue(new PostRestored(Post::query()->firstOrFail()));

    expect($restored->broadcastWith()['post'])->toMatchArray(['id' => 1, 'title' => 'Changed later']);
});

it('works alongside Laravel\'s SerializesModels', function (): void {
    $restored = unserialize(serialize(new PostViewed(Post::query()->firstOrFail())));

    expect($restored->broadcastWith()['post'])->toMatchArray(['id' => 1, 'title' => 'First post']);
});

// --- #[BroadcastFallback] --------------------------------------------------------

it('sends the fallback payload when the full one is over the limit', function (): void {
    Cogent::limitBroadcasts(60);

    expect((new PostChanged(Post::query()->firstOrFail(), 'typo'))->broadcastWith())
        ->toBe(['post' => ['id' => 1], 'reason' => 'typo', 'truncated' => true]);
});

it('still reports a fallback that is over the limit', function (): void {
    Cogent::limitBroadcasts(10);

    (new PostChanged(Post::query()->firstOrFail(), 'typo'))->broadcastWith();
})->throws(BroadcastTooLargeException::class);

it('falls back for model broadcasts too', function (): void {
    Cogent::limitBroadcasts(60);

    SlimBroadcastingPost::query()->firstOrFail()->update(['title' => 'Renamed']);

    expect(CapturingBroadcaster::$last->broadcasts[0]['payload'])
        ->toMatchArray(['id' => 1, 'title' => 'Renamed'])
        ->not->toHaveKeys(['author', 'comments_count']);
});

it('keeps the full payload when it fits', function (): void {
    expect((new PostChanged(Post::query()->firstOrFail(), 'typo'))->broadcastWith())
        ->not->toHaveKey('truncated');
});

// --- #[RenderAs] -------------------------------------------------------------------

it('renders as a guest, not as whoever dispatched the event', function (): void {
    $this->actingAs(User::query()->firstOrFail());

    expect((new PostViewed(Post::query()->firstOrFail()))->broadcastWith()['post']['viewer'])->toBeNull()
        ->and(request()->user())->not->toBeNull();
});

it('renders as the user #[RenderAs] names', function (): void {
    $grace = User::query()->create(['name' => 'Grace']);
    $this->actingAs($grace);

    expect((new PostViewedByOwner(Post::query()->firstOrFail()))->broadcastWith()['post']['viewer'])->toBe(1)
        ->and(request()->user()->getAuthIdentifier())->toBe($grace->id);
});

it('throws on a user read in a broadcast without #[RenderAs] while the guard is on', function (): void {
    Cogent::guardResources();

    (new PostViewed(Post::query()->firstOrFail()))->broadcastWith();
})->throws(UserReadWhileBroadcastingException::class, PostViewed::class);

it('lets an explicit guest read the user while the guard is on', function (): void {
    Cogent::guardResources();

    expect((new PostViewedAsGuest(Post::query()->firstOrFail()))->broadcastWith()['post']['viewer'])->toBeNull();
});

// --- Cogent::assertBroadcastPayload() ----------------------------------------------

it('asserts a rendered broadcast payload', function (): void {
    Event::fake();

    event(new PostChanged(Post::query()->firstOrFail(), 'typo'));

    Cogent::assertBroadcastPayload(PostChanged::class, fn (array $payload) => $payload['post']['title'] === 'First post');
    Cogent::assertBroadcastPayload(PostChanged::class);
});

it('fails when no payload matches', function (): void {
    Event::fake();

    event(new PostChanged(Post::query()->firstOrFail(), 'typo'));

    Cogent::assertBroadcastPayload(PostChanged::class, fn (array $payload) => $payload['reason'] === 'other');
})->throws(AssertionFailedError::class, 'had a payload matching');

it('fails when the event was not dispatched', function (): void {
    Event::fake();

    Cogent::assertBroadcastPayload(PostChanged::class);
})->throws(AssertionFailedError::class, 'was dispatched');

it('fails when a resource reads the user without #[RenderAs]', function (): void {
    Event::fake();

    event(new PostViewed(Post::query()->firstOrFail()));

    Cogent::assertBroadcastPayload(PostViewed::class);
})->throws(UserReadWhileBroadcastingException::class);

it('asserts model broadcasts by the model class', function (): void {
    // Model events must still run, so only the broadcast itself is faked.
    Event::fake([BroadcastableModelEventOccurred::class]);

    BroadcastingPost::query()->firstOrFail()->update(['title' => 'Renamed']);

    Cogent::assertBroadcastPayload(BroadcastingPost::class, fn (array $payload) => $payload['title'] === 'Renamed');
});

// --- Cogent::coalesceBroadcasts() --------------------------------------------------

it('sends one broadcast per model event, with the latest state, when the request ends', function (): void {
    Cogent::coalesceBroadcasts();

    $post = BroadcastingPost::query()->firstOrFail();
    $post->update(['title' => 'One']);
    $post->update(['title' => 'Two']);
    BroadcastingPost::query()->firstOrFail()->update(['title' => 'Three']);

    expect(CapturingBroadcaster::$last->broadcasts)->toBe([]);

    app()->terminate();

    expect(CapturingBroadcaster::$last->broadcasts)->toHaveCount(1)
        ->and(CapturingBroadcaster::$last->broadcasts[0]['payload']['title'])->toBe('Three');
});

it('broadcasts right away when not coalescing', function (): void {
    $post = BroadcastingPost::query()->firstOrFail();
    $post->update(['title' => 'One']);
    $post->update(['title' => 'Two']);

    expect(CapturingBroadcaster::$last->broadcasts)->toHaveCount(2);
});
