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
