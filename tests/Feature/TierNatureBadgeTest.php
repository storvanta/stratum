<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use Illuminate\Support\Facades\Blade;

test('tier badge renders the icon, the label, and the token class', function () {
    $html = Blade::render('<x-tier-badge :tier="$tier" />', ['tier' => Tier::EXPLICIT]);

    expect($html)->toContain('data-flux-icon');
    expect($html)->toContain('Explicit');
    expect($html)->toContain('text-tier-explicit');
    expect(Tier::EXPLICIT->icon())->toBe('check-badge');
});

test('nature badge renders the icon, the label, and the token class', function () {
    $html = Blade::render('<x-nature-badge :nature="$nature" />', ['nature' => DataNature::PERSISTENT]);

    expect($html)->toContain('data-flux-icon');
    expect($html)->toContain('Persistent');
    expect($html)->toContain('text-nature-persistent');
    expect(DataNature::PERSISTENT->icon())->toBe('archive-box');
});

test('the axes never share a badge', function () {
    $tierHtml = Blade::render('<x-tier-badge :tier="$tier" />', ['tier' => Tier::UNKNOWN]);
    $natureHtml = Blade::render('<x-nature-badge :nature="$nature" />', ['nature' => DataNature::UNRESOLVED]);

    expect(Tier::UNKNOWN->icon())->toBe('exclamation-triangle');
    expect(DataNature::UNRESOLVED->icon())->toBe('exclamation-circle');
    expect($tierHtml)->toContain('text-tier-unknown');
    expect($natureHtml)->toContain('text-nature-unresolved');
    expect($tierHtml)->not->toContain('text-nature-unresolved');
    expect($natureHtml)->not->toContain('text-tier-unknown');
});
