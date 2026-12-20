<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an authenticated user can view the design showcase when enabled', function (): void {
    config(['design-system.showcase_enabled' => true]);

    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('design-system.showcase'))
        ->assertOk()
        ->assertSee('Token palette')
        ->assertSee('Type scale')
        ->assertSee('Flux primitives');
});

test('the design showcase aborts 404 when disabled and not local', function (): void {
    config(['design-system.showcase_enabled' => false]);

    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('design-system.showcase'))->assertNotFound();
});

test('the enabled showcase renders a tier token swatch class', function (): void {
    config(['design-system.showcase_enabled' => true]);

    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('design-system.showcase'))->assertOk();

    $content = $response->getContent();
    $this->assertTrue(
        str_contains($content, 'text-tier-explicit') || str_contains($content, 'bg-tier-explicit'),
        'Expected a tier token swatch class in the rendered page.'
    );
});
