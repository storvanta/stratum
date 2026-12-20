<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;

test('tier icon map covers every case', function () {
    expect(Tier::EXPLICIT->icon())->toBe('check-badge');
    expect(Tier::CONFIDENT->icon())->toBe('check-circle');
    expect(Tier::LIKELY->icon())->toBe('question-mark-circle');
    expect(Tier::UNKNOWN->icon())->toBe('exclamation-triangle');
});

test('tier token class map covers every case', function () {
    expect(Tier::EXPLICIT->tokenClass())->toBe('text-tier-explicit');
    expect(Tier::CONFIDENT->tokenClass())->toBe('text-tier-confident');
    expect(Tier::LIKELY->tokenClass())->toBe('text-tier-likely');
    expect(Tier::UNKNOWN->tokenClass())->toBe('text-tier-unknown');
});

test('data nature icon map covers every case', function () {
    expect(DataNature::PERSISTENT->icon())->toBe('archive-box');
    expect(DataNature::REGENERATABLE->icon())->toBe('arrow-path');
    expect(DataNature::DERIVED->icon())->toBe('cube-transparent');
    expect(DataNature::NOT_BACKABLE->icon())->toBe('minus-circle');
    expect(DataNature::UNRESOLVED->icon())->toBe('exclamation-circle');
});

test('data nature token class map covers every case', function () {
    expect(DataNature::PERSISTENT->tokenClass())->toBe('text-nature-persistent');
    expect(DataNature::REGENERATABLE->tokenClass())->toBe('text-nature-regeneratable');
    expect(DataNature::DERIVED->tokenClass())->toBe('text-nature-derived');
    expect(DataNature::NOT_BACKABLE->tokenClass())->toBe('text-nature-not-backable');
    expect(DataNature::UNRESOLVED->tokenClass())->toBe('text-nature-unresolved');
});

test('verification run status icon map covers every case', function () {
    expect(VerificationRunStatus::PASSED->icon())->toBe('check-circle');
    expect(VerificationRunStatus::FAILED->icon())->toBe('x-circle');
    expect(VerificationRunStatus::QUEUED->icon())->toBe('clock');
    expect(VerificationRunStatus::CANCELED->icon())->toBe('clock');
    expect(VerificationRunStatus::RUNNING->icon())->toBe('arrow-path');
});
