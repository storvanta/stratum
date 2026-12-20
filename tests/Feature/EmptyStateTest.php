<?php

use Illuminate\Support\Facades\Blade;

test('renders the heading text and data-test="empty-state"', function () {
    $html = view('components.empty-state', ['heading' => 'No classifications yet'])->render();

    expect($html)->toContain('data-test="empty-state"');
    expect($html)->toContain('No classifications yet');
});

test('icon renders aria-hidden="true" with the text-text-muted class', function () {
    $html = view('components.empty-state', ['heading' => 'No classifications yet'])->render();

    expect($html)->toContain('aria-hidden="true"');
    expect($html)->toContain('text-text-muted');
});

test('default slot renders', function () {
    $html = Blade::render('<x-empty-state icon="clipboard" heading="No classifications yet"><a href="/x">go</a></x-empty-state>');

    expect($html)->toContain('<a href="/x">go</a>');
});

test('renders body text inside the type-secondary composition', function () {
    $html = view('components.empty-state', ['heading' => 'No classifications yet', 'body' => 'Some body text'])->render();

    expect($html)->toContain('text-secondary font-secondary');
    expect($html)->toContain('Some body text');
});

test('renders items-center text-center when align is center', function () {
    $html = view('components.empty-state', ['heading' => 'No classifications yet', 'align' => 'center'])->render();

    expect($html)->toContain('items-center text-center');
});
