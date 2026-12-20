<?php

use App\Models\User;
use Livewire\Livewire;

test('settings layout shows replay welcome tour action button', function () {
    $user = User::factory()->create();

    $html = Livewire::actingAs($user)->test('pages::settings.profile')->html();

    expect($html)->toContain('data-test="replay-welcome-tour"')
        ->and($html)->toContain('Replay welcome tour');
});

test('settings layout does not render replay welcome tour as a navlist item', function () {
    $user = User::factory()->create();

    $html = Livewire::actingAs($user)->test('pages::settings.profile')->html();

    expect(substr_count($html, 'Replay welcome tour'))->toBe(1);
});
