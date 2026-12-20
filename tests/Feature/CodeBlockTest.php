<?php

use Illuminate\Support\Facades\Blade;

test('renders the code content inside a pre carrying the type-code composition and the sunken surface', function () {
    $html = Blade::render('<x-code-block :code="$code" />', ['code' => 'echo hello']);

    expect($html)->toContain('text-code');
    expect($html)->toContain('font-mono');
    expect($html)->toContain('bg-surface-sunken');
    expect($html)->toContain('echo hello');
});

test('renders the copy control with the aria-label and the clipboard icon', function () {
    $html = Blade::render('<x-code-block code="echo hello" />');

    expect($html)->toContain('aria-label="Copy code"');
    expect($html)->toContain('data-flux-icon');
});

test('forwards caller attributes onto the pre', function () {
    $html = Blade::render('<x-code-block code="echo hello" x-ref="test" />');

    expect($html)->toContain('x-ref="test"');
    expect($html)->toMatch('/<pre[^>]*x-ref="test"/');
});
