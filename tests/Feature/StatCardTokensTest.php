<?php

test('rendering with rate=50 emits text-danger and no text-red-600', function () {
    $html = view('components.stat-card', ['title' => 'X', 'value' => '50%', 'rate' => 50])->render();

    expect($html)->toContain('text-danger');
    expect($html)->not->toContain('text-red-600');
});

test('rendering with color=amber emits text-warning', function () {
    $html = view('components.stat-card', ['title' => 'X', 'value' => '50%', 'color' => 'amber'])->render();

    expect($html)->toContain('text-warning');
});

test('rendering with neither emits ring-border and text-numeric-data and no ring-zinc-800', function () {
    $html = view('components.stat-card', ['title' => 'X', 'value' => '42'])->render();

    expect($html)->toContain('ring-border');
    expect($html)->toContain('text-numeric-data');
    expect($html)->not->toContain('ring-zinc-800');
});
