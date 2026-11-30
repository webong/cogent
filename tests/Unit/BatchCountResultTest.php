<?php

declare(strict_types=1);

use Webong\Cogent\Contracts\ParentCounts;
use Webong\Cogent\Support\BatchCountResult;
use Illuminate\Support\Collection;

it('returns counts and truncated flags by integer or string key', function (): void {
    $result = new BatchCountResult(
        counts: new Collection(['abc' => 4, 15 => 2]),
        truncated: new Collection(['abc' => true, 15 => false]),
    );

    expect($result->countFor('abc'))->toBe(4)
        ->and($result->countFor(15))->toBe(2)
        ->and($result->countFor('missing'))->toBe(0)
        ->and($result->isTruncated('abc'))->toBeTrue()
        ->and($result->isTruncated(15))->toBeFalse()
        ->and($result->isTruncated('missing'))->toBeFalse();
});

it('implements the ParentCounts contract', function (): void {
    $result = new BatchCountResult(
        counts: new Collection(['abc' => 4, 15 => 2]),
        truncated: new Collection(['abc' => true, 15 => false]),
    );

    expect($result)->toBeInstanceOf(ParentCounts::class)
        ->and($result->get('abc'))->toBe(4)
        ->and($result->get(15))->toBe(2)
        ->and($result->get('missing'))->toBe(0)
        ->and($result->isTruncated('abc'))->toBeTrue()
        ->and($result->isTruncated(15))->toBeFalse()
        ->and($result->isTruncated('missing'))->toBeFalse();
});

it('keeps countFor() as an alias of get()', function (): void {
    $result = new BatchCountResult(
        counts: new Collection(['abc' => 4]),
        truncated: new Collection(['abc' => true]),
    );

    expect($result->countFor('abc'))->toBe($result->get('abc'));
});
