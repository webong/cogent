<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Webong\Cogent\Support\BatchCountResult;
use Webong\Cogent\Support\EloquentBatchCounter;
use Webong\Cogent\Tests\Fixtures\Models\Comment;
use Webong\Cogent\Tests\Fixtures\Models\Post;
use Webong\Cogent\Tests\Fixtures\Models\User;

it('returns an empty result without querying when there are no parent ids', function (): void {
    $queries = $this->countQueries();

    $result = app(EloquentBatchCounter::class)->count(
        query: Comment::query(),
        groupBy: 'post_id',
        parentIds: [],
    );

    expect($result)->toBeInstanceOf(BatchCountResult::class)
        ->and($queries())->toBe(0)
        ->and($result->countFor(1))->toBe(0)
        ->and($result->isTruncated(1))->toBeFalse();
});

it('resolves counts grouped by the requested column', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 2);

    createComments($posts->first(), 3);

    $result = app(EloquentBatchCounter::class)->count(
        query: Comment::query(),
        groupBy: (new Comment)->qualifyColumn('post_id'),
        parentIds: $posts->modelKeys(),
        cap: null,
    );

    expect($result->countFor($posts->first()->id))->toBe(3)
        ->and($result->countFor($posts->last()->id))->toBe(0)
        ->and($result->counts()->all())->toHaveCount(1);
});

it('accepts a constraint closure that returns nothing', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 1);

    createComments($posts->first(), 2);

    $result = app(EloquentBatchCounter::class)->count(
        query: Comment::query(),
        groupBy: (new Comment)->qualifyColumn('post_id'),
        parentIds: $posts->modelKeys(),
        cap: null,
        constraints: static function (Builder $query): void {
            $query->where('body', 'Nothing like this');
        },
    );

    expect($result->countFor($posts->first()->id))->toBe(0)
        ->and($result->counts()->all())->toBeEmpty();
});

it('never mutates the query it is given', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 1);

    $query = Post::query();

    app(EloquentBatchCounter::class)->count(
        query: $query,
        groupBy: (new Post)->qualifyColumn('id'),
        parentIds: $posts->modelKeys(),
        cap: null,
    );

    expect($query->toBase()->wheres)->toBeEmpty()
        ->and($query->toBase()->groups)->toBeEmpty();
});

it('refuses a negative cap', function (): void {
    expect(fn () => app(EloquentBatchCounter::class)->count(
        query: Comment::query(),
        groupBy: 'post_id',
        parentIds: [1],
        cap: -1,
    ))->toThrow(InvalidArgumentException::class, '$countCap must be null or a non-negative integer.');
});

it('countUpTo() returns the actual count when below the cap', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $post = createPosts($author, 1)->first();

    createComments($post, 2);

    $count = app(EloquentBatchCounter::class)->countUpTo(
        query: Comment::query()->where('post_id', $post->id),
        cap: 10,
    );

    expect($count)->toBe(2);
});

it('countUpTo() returns the cap when the actual count exceeds it', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $post = createPosts($author, 1)->first();

    createComments($post, 5);

    $count = app(EloquentBatchCounter::class)->countUpTo(
        query: Comment::query()->where('post_id', $post->id),
        cap: 3,
    );

    expect($count)->toBe(3);
});

it('countUpTo() returns zero for a cap of zero', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $post = createPosts($author, 1)->first();

    createComments($post, 5);

    $count = app(EloquentBatchCounter::class)->countUpTo(
        query: Comment::query()->where('post_id', $post->id),
        cap: 0,
    );

    expect($count)->toBe(0);
});

it('countUpTo() refuses a negative cap', function (): void {
    expect(fn () => app(EloquentBatchCounter::class)->countUpTo(
        query: Comment::query(),
        cap: -1,
    ))->toThrow(InvalidArgumentException::class, '$countCap must be null or a non-negative integer.');
});

it('count() with a cap caps counts per parent and marks truncation', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 2);

    createComments($posts->first(), 5);
    createComments($posts->last(), 1);

    $result = app(EloquentBatchCounter::class)->count(
        query: Comment::query(),
        groupBy: (new Comment)->qualifyColumn('post_id'),
        parentIds: $posts->modelKeys(),
        cap: 3,
    );

    expect($result->countFor($posts->first()->id))->toBe(3)
        ->and($result->isTruncated($posts->first()->id))->toBeTrue()
        ->and($result->countFor($posts->last()->id))->toBe(1)
        ->and($result->isTruncated($posts->last()->id))->toBeFalse();
});

it('count() with a cap still returns zero for parents without rows', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 2);

    createComments($posts->first(), 3);

    $result = app(EloquentBatchCounter::class)->count(
        query: Comment::query(),
        groupBy: (new Comment)->qualifyColumn('post_id'),
        parentIds: $posts->modelKeys(),
        cap: 10,
    );

    expect($result->countFor($posts->last()->id))->toBe(0)
        ->and($result->isTruncated($posts->last()->id))->toBeFalse();
});

it('for() fluent API resolves parent keys from rows with casts', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 2);

    createComments($posts->first(), 3);
    createComments($posts->last(), 5);

    $rows = [
        ['conversation_id' => (string) $posts->first()->id],
        ['conversation_id' => (string) $posts->last()->id],
    ];

    $result = app(EloquentBatchCounter::class)
        ->for($rows, 'conversation_id', casts: ['conversation_id' => 'string'])
        ->count(
            query: Comment::query(),
            groupBy: (new Comment)->qualifyColumn('post_id'),
            cap: null,
        );

    expect($result->get((string) $posts->first()->id))->toBe(3)
        ->and($result->get((string) $posts->last()->id))->toBe(5);
});

it('for() fluent API supports partitionBy and passes partition to constraints', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 2);

    createComments($posts->first(), 3);
    createComments($posts->last(), 5);

    $rows = [
        ['conversation_id' => (string) $posts->first()->id, 'kind' => 'a'],
        ['conversation_id' => (string) $posts->last()->id, 'kind' => 'b'],
    ];

    $partitions = [];
    $result = app(EloquentBatchCounter::class)
        ->for($rows, 'conversation_id', partitionBy: fn (array $row): string => $row['kind'])
        ->count(
            query: Comment::query(),
            groupBy: (new Comment)->qualifyColumn('post_id'),
            cap: null,
            constraints: static function (Builder $query, string $parentAlias, string $partition, ?int $scanLimit) use (&$partitions): void {
                $partitions[] = $partition;
                $query->where("{$parentAlias}.kind", '!=', 'nonexistent');
            },
        );

    expect($result->get((string) $posts->first()->id))->toBe(3)
        ->and($result->get((string) $posts->last()->id))->toBe(5)
        ->and($partitions)->toContain('a')
        ->and($partitions)->toContain('b');
});

it('for() exposes each parent row column to constraints through the parent alias', function (?int $cap): void {
    $author = User::query()->create(['name' => 'Ada']);
    $posts = createPosts($author, 3);

    $firstComments = createComments($posts->get(0), 4);
    $secondComments = createComments($posts->get(1), 3);

    // Per-parent read cursors: count only comments after each parent's anchor.
    $rows = [
        ['post_id' => $posts->get(0)->id, 'after_comment_id' => $firstComments->get(0)->id],
        ['post_id' => $posts->get(1)->id, 'after_comment_id' => null],
        ['post_id' => $posts->get(2)->id, 'after_comment_id' => 0],
    ];

    $aliases = [];
    $result = app(EloquentBatchCounter::class)
        ->for(
            $rows,
            'post_id',
            casts: ['post_id' => 'int', 'after_comment_id' => 'bigint'],
            partitionBy: static fn (array $row): string => $row['after_comment_id'] === null ? 'unanchored' : 'anchored',
        )
        ->count(
            query: Comment::query(),
            groupBy: (new Comment)->qualifyColumn('post_id'),
            cap: $cap,
            constraints: static function (Builder $query, string $parentAlias, string $partition) use (&$aliases): void {
                $aliases[] = $parentAlias;

                if ($partition === 'anchored') {
                    $query->whereColumn((new Comment)->qualifyColumn('id'), '>', "{$parentAlias}.after_comment_id");
                }
            },
        );

    expect($aliases)->each->toBe(EloquentBatchCounter::PARENT_ALIAS)
        ->and($result->get($posts->get(0)->id))->toBe(3)
        ->and($result->get($posts->get(1)->id))->toBe(3)
        ->and($result->get($posts->get(2)->id))->toBe(0);
})->with([
    'uncapped' => [null],
    'capped' => [10],
]);

it('for() caps parent-row counts and keeps constraint unions bounded', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $post = createPosts($author, 1)->first();
    $comments = createComments($post, 6);

    $result = app(EloquentBatchCounter::class)
        ->for([['post_id' => $post->id, 'split_id' => $comments->get(2)->id]], 'post_id', casts: ['split_id' => 'bigint'])
        ->count(
            query: Comment::query(),
            groupBy: (new Comment)->qualifyColumn('post_id'),
            cap: 4,
            constraints: static function (Builder $query, string $parentAlias, string $partition, ?int $scanLimit): void {
                $id = (new Comment)->qualifyColumn('id');
                $query->select($id);

                // Disjoint ranges joined by UNION ALL, each correlated to the parent row.
                $before = (clone $query)->whereColumn($id, '<=', "{$parentAlias}.split_id");
                $query->whereColumn($id, '>', "{$parentAlias}.split_id")->unionAll($before->toBase());
            },
        );

    expect($result->get($post->id))->toBe(4)
        ->and($result->isTruncated($post->id))->toBeTrue();
});

it('for() fluent API does not leak state between count() calls', function (): void {
    $author = User::query()->create(['name' => 'Ada']);
    $post = createPosts($author, 1)->first();
    createComments($post, 2);

    // First call with for() state
    app(EloquentBatchCounter::class)
        ->for([['conversation_id' => (string) $post->id]], 'conversation_id')
        ->count(
            query: Comment::query(),
            groupBy: (new Comment)->qualifyColumn('post_id'),
            cap: null,
        );

    // Second call without for() should not use stale state
    $result = app(EloquentBatchCounter::class)->count(
        query: Comment::query(),
        groupBy: (new Comment)->qualifyColumn('post_id'),
        parentIds: [],
        cap: null,
    );

    expect($result->counts())->toBeEmpty();
});
