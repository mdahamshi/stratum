<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Shared\ImageDigestResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function imageDigestContainer(string $imageId, ?string $digest = null): array
{
    return [
        'container_name' => 'app',
        'image' => 'nginx:latest',
        'image_id' => $imageId,
        'image_digest' => $digest,
        'slug' => 'nginx',
        'labels' => [],
        'mounts' => [],
        'env' => [],
    ];
}

it('returns the containers unchanged and runs no command when no valid image id is present', function (): void {
    $server = Server::factory()->create();

    $containers = [
        imageDigestContainer(''),
        imageDigestContainer('not-a-digest'),
        imageDigestContainer('sha256:short'),
    ];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldNotReceive('execute');

    $resolved = (new ImageDigestResolver($executor))->resolve($server, $containers);

    expect($resolved)->toBe($containers);
});

it('runs one image inspect over the unique valid image ids and sets the first non-empty digest', function (): void {
    $server = Server::factory()->create();

    $firstId = 'sha256:'.str_repeat('a', 64);
    $secondId = 'sha256:'.str_repeat('b', 64);

    $containers = [
        imageDigestContainer($firstId),
        imageDigestContainer($firstId),
        imageDigestContainer($secondId),
        imageDigestContainer('invalid-id'),
    ];

    $expectedCommand = "docker image inspect --format '{{.Id}} {{json .RepoDigests}}' {$firstId} {$secondId}";

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, $expectedCommand)
        ->andReturn(new CommandResult(0, $firstId.' ["nginx@sha256:first", "nginx@sha256:second"]'."\n"
            .$secondId.' []'."\n"));

    $resolved = (new ImageDigestResolver($executor))->resolve($server, $containers);

    expect($resolved[0]['image_digest'])->toBe('nginx@sha256:first')
        ->and($resolved[1]['image_digest'])->toBe('nginx@sha256:first')
        ->and($resolved[2]['image_digest'])->toBeNull()
        ->and($resolved[3]['image_digest'])->toBeNull();
});

it('returns the containers unchanged when the image inspect command fails', function (): void {
    $server = Server::factory()->create();

    $imageId = 'sha256:'.str_repeat('c', 64);
    $containers = [imageDigestContainer($imageId, 'nginx@sha256:existing')];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->once()
        ->andReturn(new CommandResult(1, '', 'permission denied'));

    $resolved = (new ImageDigestResolver($executor))->resolve($server, $containers);

    expect($resolved)->toBe($containers)
        ->and($resolved[0]['image_digest'])->toBe('nginx@sha256:existing');
});

it('ignores malformed image inspect output lines and non-string digests', function (): void {
    $server = Server::factory()->create();

    $imageId = 'sha256:'.str_repeat('d', 64);
    $containers = [imageDigestContainer($imageId)];

    $output = "not a valid line\n"
        .$imageId.' {"unexpected":"object"}'."\n"
        .$imageId.' [null, 123, ""]'."\n";

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->once()
        ->andReturn(new CommandResult(0, $output));

    $resolved = (new ImageDigestResolver($executor))->resolve($server, $containers);

    expect($resolved[0]['image_digest'])->toBeNull();
});
