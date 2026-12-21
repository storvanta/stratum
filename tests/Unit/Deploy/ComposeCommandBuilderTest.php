<?php

use App\Services\Deploy\ComposeCommandBuilder;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

beforeEach(function (): void {
    $container = new Container;
    Container::setInstance($container);
    $container->instance(
        'config',
        new Repository([
            'deploy' => [
                'compose_helper_image' => 'docker:cli',
            ],
        ])
    );
});

function project(array $overrides = []): array
{
    return array_merge([
        'slug' => 'my-app',
        'deploy_path' => '/var/tmp/stratum/deploy/my-app',
        'compose_dir' => '/var/tmp/stratum/deploy/my-app',
        'files' => [['destination' => 'docker-compose.yml']],
        'env' => null,
        'volumes' => [],
        'databases' => [],
    ], $overrides);
}

it('carries the managed label on the detached branch', function (): void {
    $cmd = (new ComposeCommandBuilder)->build(project(), 'up -d', true, 'stratum-deploy-my-app');

    expect($cmd)->toContain('--label com.stratum.managed=deploy')
        ->and($cmd)->toContain('-d')
        ->and($cmd)->toContain('--name')
        ->and($cmd)->not->toContain('--rm');
});

it('carries the managed label on the --rm branch', function (): void {
    $cmd = (new ComposeCommandBuilder)->build(project(), 'up -d', false, '');

    expect($cmd)->toContain('--label com.stratum.managed=deploy')
        ->and($cmd)->toContain('--rm')
        ->and($cmd)->not->toContain('--name');
});

it('uses the configured compose helper image', function (): void {
    config(['deploy.compose_helper_image' => 'ghcr.io/stratum/helper:1']);

    $cmd = (new ComposeCommandBuilder)->build(project(), 'exec -T db pg_isready', false, '');

    expect($cmd)->toContain('ghcr.io/stratum/helper:1');
});

it('falls back to the default compose helper image', function (): void {
    $cmd = (new ComposeCommandBuilder)->build(project(), 'up -d', false, '');

    expect($cmd)->toContain('docker:cli');
});

it('throws when detached without a container name', function (): void {
    (new ComposeCommandBuilder)->build(project(), 'up -d', true, '');
})->throws(RuntimeException::class, 'containerName is required when detached mode is enabled');
