<?php

use App\Models\Application;
use App\Services\StorageDiscovery\ApplicationNaming;
use Illuminate\Support\Collection;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config(['application_naming.words' => ['sunshine']]);
});

it('returns identical labels for two calls with the same facts', function (): void {
    $facts = [
        [
            'container_name' => 'termix-app',
            'slug' => 'termix-app',
            'image' => 'nginx:latest',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'app',
        ],
    ];

    $first = ApplicationNaming::resolve(1, $facts);
    $second = ApplicationNaming::resolve(1, $facts);

    expect($first)->toBe($second);
});

it('names a termix stack with services app, postgres, and redis', function (): void {
    $facts = [
        [
            'container_name' => 'termix-app',
            'slug' => 'termix-app',
            'image' => 'nginx:latest',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'app',
        ],
        [
            'container_name' => 'termix-postgres',
            'slug' => 'termix-postgres',
            'image' => 'postgres:15',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'postgres',
        ],
        [
            'container_name' => 'termix-redis',
            'slug' => 'redis',
            'image' => 'redis:7',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'redis',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['termix-app'])->toBe('termix-sunshine-app')
        ->and($result['labels']['termix-postgres'])->toBe('termix-sunshine-postgres')
        ->and($result['labels']['termix-redis'])->toBe('termix-sunshine-redis')
        ->and($result['stacks']["termix\0"])->toBe('termix-sunshine');
});

it('names a standalone sentinel fact', function (): void {
    $facts = [
        [
            'container_name' => 'sentinel',
            'slug' => 'sentinel',
            'image' => 'nginx:latest',
            'compose_project' => null,
            'compose_working_dir' => null,
            'compose_service' => null,
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['sentinel'])->toBe('sentinel-sunshine');
});

it('names a compose app whose service equals its stack base', function (): void {
    $facts = [
        [
            'container_name' => 'open-webui',
            'slug' => 'open-webui',
            'image' => 'nginx:latest',
            'compose_project' => 'open-webui',
            'compose_working_dir' => null,
            'compose_service' => 'open-webui',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['open-webui'])->toBe('open-webui-sunshine');
});

it('names a project with only a database fact using its slug', function (): void {
    $facts = [
        [
            'container_name' => 'dbapp',
            'slug' => 'dbapp',
            'image' => 'postgres:15',
            'compose_project' => 'dbproj',
            'compose_working_dir' => null,
            'compose_service' => 'postgres',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["dbproj\0"])->toBe('dbapp-sunshine');
});

it('returns project labels keyed by raw compose project', function (): void {
    $facts = [
        [
            'container_name' => 'termix-app',
            'slug' => 'termix-app',
            'image' => 'nginx:latest',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'app',
        ],
    ];

    $result = ApplicationNaming::projectLabels(1, $facts);

    expect($result)->toBe(['termix' => 'termix-sunshine']);
});

it('maps applications via factsFor', function (): void {
    $app = new Application([
        'container_name' => 'sentinel',
        'slug' => 'sentinel',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => [
            'com.docker.compose.service' => 'web',
            'org.opencontainers.image.title' => 'Babble',
        ]],
        'compose_project' => 'proj',
        'compose_working_dir' => '/tmp',
    ]);

    $facts = ApplicationNaming::factsFor(new Collection([$app]));

    expect($facts)->toHaveCount(1)
        ->and($facts[0]['container_name'])->toBe('sentinel')
        ->and($facts[0]['compose_service'])->toBe('web')
        ->and($facts[0]['compose_working_dir'])->toBe('/tmp')
        ->and($facts[0]['image_title'])->toBe('Babble');
});

it('names a generic compose service from the OCI image title', function (): void {
    $facts = [
        [
            'container_name' => 'acme-app',
            'slug' => 'acme-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => 'Babble',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["acme\0"])->toBe('babble-sunshine')
        ->and($result['labels']['acme-app'])->toBe('babble-sunshine-app');
});

it('sanitizes the OCI image title into a kebab-case name', function (): void {
    $facts = [
        [
            'container_name' => 'acme-app',
            'slug' => 'acme-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => 'My App!',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["acme\0"])->toBe('my-app-sunshine');
});

it('truncates a sanitized OCI image title to 40 characters and drops a trailing dash', function (): void {
    $facts = [
        [
            'container_name' => 'acme-app',
            'slug' => 'acme-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => str_repeat('a', 39).'!b',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["acme\0"])->toBe(str_repeat('a', 39).'-sunshine');
});

it('falls back to the image slug when the OCI title is a generic role', function (): void {
    $facts = [
        [
            'container_name' => 'acme-app',
            'slug' => 'acme-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => 'app',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["acme\0"])->toBe('acme-sunshine');
});

it('uses the OCI image title when the compose service is machine-generated', function (): void {
    $service = 'y0o4kk4wskswo4sco0g00s08-20261105T174631';

    $facts = [
        [
            'container_name' => $service,
            'slug' => $service,
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => $service,
            'image_title' => 'Babble',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["acme\0"])->toBe('babble-sunshine');
});

it('names a termix stack from real service and image pairs', function (): void {
    config(['application_naming.words' => ['kangaroo']]);

    $facts = [
        [
            'container_name' => 'termix-1',
            'slug' => 'guacd',
            'image' => 'guacd:latest',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'termix',
        ],
        [
            'container_name' => 'guacd-1',
            'slug' => 'guacd',
            'image' => 'guacd:latest',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'guacd',
        ],
        [
            'container_name' => 'postgres-1',
            'slug' => 'postgres',
            'image' => 'postgres:15',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'postgres',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['termix-1'])->toBe('termix-kangaroo')
        ->and($result['labels']['guacd-1'])->toBe('termix-kangaroo-guacd')
        ->and($result['labels']['postgres-1'])->toBe('termix-kangaroo-postgres')
        ->and($result['stacks']["termix\0"])->toBe('termix-kangaroo');
});

it('names a twenty stack from real service and image pairs', function (): void {
    config(['application_naming.words' => ['kangaroo']]);

    $facts = [
        [
            'container_name' => 'twenty-1',
            'slug' => 'twenty',
            'image' => 'twenty:latest',
            'compose_project' => 'twenty',
            'compose_working_dir' => null,
            'compose_service' => 'twenty',
        ],
        [
            'container_name' => 'worker-1',
            'slug' => 'worker',
            'image' => 'worker:latest',
            'compose_project' => 'twenty',
            'compose_working_dir' => null,
            'compose_service' => 'worker',
        ],
        [
            'container_name' => 'redis-1',
            'slug' => 'redis',
            'image' => 'redis:7',
            'compose_project' => 'twenty',
            'compose_working_dir' => null,
            'compose_service' => 'redis',
        ],
        [
            'container_name' => 'postgres-1',
            'slug' => 'postgres',
            'image' => 'postgres:15',
            'compose_project' => 'twenty',
            'compose_working_dir' => null,
            'compose_service' => 'postgres',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['twenty-1'])->toBe('twenty-kangaroo')
        ->and($result['labels']['worker-1'])->toBe('twenty-kangaroo-worker')
        ->and($result['labels']['redis-1'])->toBe('twenty-kangaroo-redis')
        ->and($result['labels']['postgres-1'])->toBe('twenty-kangaroo-postgres')
        ->and($result['stacks']["twenty\0"])->toBe('twenty-kangaroo');
});

it('names an authentik stack from real service and image pairs', function (): void {
    config(['application_naming.words' => ['waffle']]);

    $facts = [
        [
            'container_name' => 'authentik-server',
            'slug' => 'server',
            'image' => 'goauthentik/server:latest',
            'compose_project' => 'authentik',
            'compose_working_dir' => null,
            'compose_service' => 'authentik-server',
        ],
        [
            'container_name' => 'authentik-worker',
            'slug' => 'server',
            'image' => 'goauthentik/server:latest',
            'compose_project' => 'authentik',
            'compose_working_dir' => null,
            'compose_service' => 'authentik-worker',
        ],
        [
            'container_name' => 'authentik-postgresql',
            'slug' => 'postgresql',
            'image' => 'postgres:15',
            'compose_project' => 'authentik',
            'compose_working_dir' => null,
            'compose_service' => 'postgresql',
        ],
        [
            'container_name' => 'authentik-redis',
            'slug' => 'redis',
            'image' => 'redis:7',
            'compose_project' => 'authentik',
            'compose_working_dir' => null,
            'compose_service' => 'redis',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['authentik-server'])->toBe('authentik-waffle-server')
        ->and($result['labels']['authentik-worker'])->toBe('authentik-waffle-worker')
        ->and($result['labels']['authentik-postgresql'])->toBe('authentik-waffle-postgresql')
        ->and($result['labels']['authentik-redis'])->toBe('authentik-waffle-redis')
        ->and($result['stacks']["authentik\0"])->toBe('authentik-waffle');
});

it('names a jenkins stack from real service and image pairs', function (): void {
    config(['application_naming.words' => ['noodle']]);

    $facts = [
        [
            'container_name' => 'jenkins-1',
            'slug' => 'jenkins-kubectl',
            'image' => 'jenkins-kubectl:latest',
            'compose_project' => 'jenkins',
            'compose_working_dir' => null,
            'compose_service' => 'jenkins',
        ],
        [
            'container_name' => 'kubectl-1',
            'slug' => 'kubectl',
            'image' => 'kubectl:latest',
            'compose_project' => 'jenkins',
            'compose_working_dir' => null,
            'compose_service' => 'kubectl',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['jenkins-1'])->toBe('jenkins-noodle')
        ->and($result['labels']['kubectl-1'])->toBe('jenkins-noodle-kubectl')
        ->and($result['stacks']["jenkins\0"])->toBe('jenkins-noodle');
});

it('names a linkwarden stack from real service and image pairs', function (): void {
    config(['application_naming.words' => ['salsa']]);

    $facts = [
        [
            'container_name' => 'linkwarden-app',
            'slug' => 'linkwarden',
            'image' => 'linkwarden:latest',
            'compose_project' => 'linkwarden',
            'compose_working_dir' => null,
            'compose_service' => 'linkwarden',
        ],
        [
            'container_name' => 'linkwarden-meilisearch',
            'slug' => 'meilisearch',
            'image' => 'getmeili/meilisearch:latest',
            'compose_project' => 'linkwarden',
            'compose_working_dir' => null,
            'compose_service' => 'meilisearch',
        ],
        [
            'container_name' => 'linkwarden-postgresql',
            'slug' => 'postgresql',
            'image' => 'postgres:15',
            'compose_project' => 'linkwarden',
            'compose_working_dir' => null,
            'compose_service' => 'postgresql',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['linkwarden-app'])->toBe('linkwarden-salsa')
        ->and($result['labels']['linkwarden-meilisearch'])->toBe('linkwarden-salsa-meilisearch')
        ->and($result['labels']['linkwarden-postgresql'])->toBe('linkwarden-salsa-postgresql')
        ->and($result['stacks']["linkwarden\0"])->toBe('linkwarden-salsa');
});

it('treats a database image as auxiliary when deriving stack base', function (): void {
    $facts = [
        [
            'container_name' => 'db-1',
            'slug' => 'db',
            'image' => 'postgres:15',
            'compose_project' => 'myapp',
            'compose_working_dir' => null,
            'compose_service' => 'db',
        ],
        [
            'container_name' => 'myapp-1',
            'slug' => 'myapp',
            'image' => 'myapp:latest',
            'compose_project' => 'myapp',
            'compose_working_dir' => null,
            'compose_service' => 'myapp',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["myapp\0"])->toBe('myapp-sunshine')
        ->and($result['labels']['db-1'])->toBe('myapp-sunshine-db')
        ->and($result['labels']['myapp-1'])->toBe('myapp-sunshine');
});

it('limits image-based auxiliary detection to database engines', function (): void {
    $facts = [
        [
            'container_name' => 'cache-1',
            'slug' => 'cache',
            'image' => 'redis:7',
            'compose_project' => 'myapp',
            'compose_working_dir' => null,
            'compose_service' => 'cache',
        ],
        [
            'container_name' => 'myapp-1',
            'slug' => 'myapp',
            'image' => 'myapp:latest',
            'compose_project' => 'myapp',
            'compose_working_dir' => null,
            'compose_service' => 'myapp',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["myapp\0"])->toBe('cache-sunshine');
});

it('derives the stack base from a mixed title and service candidate group', function (): void {
    // First order: acme-app-1 comes before acme-worker-1 alphabetically
    $facts = [
        [
            'container_name' => 'acme-app-1',
            'slug' => 'acme-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => 'Babble',
        ],
        [
            'container_name' => 'acme-worker-1',
            'slug' => 'acme-worker',
            'image' => 'ghcr.io/acme/worker:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'worker',
            'image_title' => null,
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["acme\0"])->toBe('babble-sunshine')
        ->and($result['labels']['acme-app-1'])->toBe('babble-sunshine-app')
        ->and($result['labels']['acme-worker-1'])->toBe('babble-sunshine-worker');
});

it('derives the stack base from a mixed title and service candidate group with reversed container name order', function (): void {
    // Reversed order: z-acme-app comes after a-acme-worker alphabetically
    // but the title candidate (babble) should still win because of source priority
    $facts = [
        [
            'container_name' => 'a-acme-worker',
            'slug' => 'acme-worker',
            'image' => 'ghcr.io/acme/worker:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'worker',
            'image_title' => null,
        ],
        [
            'container_name' => 'z-acme-app',
            'slug' => 'acme-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'acme',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => 'Babble',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["acme\0"])->toBe('babble-sunshine')
        ->and($result['labels']['a-acme-worker'])->toBe('babble-sunshine-worker')
        ->and($result['labels']['z-acme-app'])->toBe('babble-sunshine-app');
});

it('returns defaults map for compose group with app and worker facts', function (): void {
    $facts = [
        [
            'container_name' => 'babble-app',
            'slug' => 'babble-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'babble',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => 'Babble',
        ],
        [
            'container_name' => 'babble-worker',
            'slug' => 'babble-worker',
            'image' => 'ghcr.io/acme/worker:latest',
            'compose_project' => 'babble',
            'compose_working_dir' => null,
            'compose_service' => 'worker',
            'image_title' => null,
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    // defaults should have the base without the word suffix (same as labels without -sunshine)
    expect($result['defaults']['babble-app'])->toBe('babble-app')
        ->and($result['defaults']['babble-worker'])->toBe('babble-worker')
        // labels should keep the -<word> suffix
        ->and($result['labels']['babble-app'])->toBe('babble-sunshine-app')
        ->and($result['labels']['babble-worker'])->toBe('babble-sunshine-worker');
});

it('returns defaults for standalone fact using title when present', function (): void {
    $facts = [
        [
            'container_name' => 'my-container',
            'slug' => 'my-image',
            'image' => 'my-image:latest',
            'compose_project' => null,
            'compose_working_dir' => null,
            'compose_service' => null,
            'image_title' => 'My App',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['defaults']['my-container'])->toBe('my-app')
        ->and($result['labels']['my-container'])->toBe('my-app-sunshine');
});

it('returns defaults for standalone fact using slug when title is absent', function (): void {
    $facts = [
        [
            'container_name' => 'my-container',
            'slug' => 'my-image',
            'image' => 'my-image:latest',
            'compose_project' => null,
            'compose_working_dir' => null,
            'compose_service' => null,
            'image_title' => null,
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['defaults']['my-container'])->toBe('my-image')
        ->and($result['labels']['my-container'])->toBe('my-image-sunshine');
});

it('provides defaultsFor helper returning just the defaults map', function (): void {
    $facts = [
        [
            'container_name' => 'babble-app',
            'slug' => 'babble-app',
            'image' => 'ghcr.io/acme/app:latest',
            'compose_project' => 'babble',
            'compose_working_dir' => null,
            'compose_service' => 'app',
            'image_title' => 'Babble',
        ],
        [
            'container_name' => 'standalone',
            'slug' => 'standalone',
            'image' => 'standalone:latest',
            'compose_project' => null,
            'compose_working_dir' => null,
            'compose_service' => null,
            'image_title' => 'Standalone Title',
        ],
    ];

    $defaults = ApplicationNaming::defaultsFor(1, $facts);

    expect($defaults['babble-app'])->toBe('babble-app')
        ->and($defaults['standalone'])->toBe('standalone-title');
});
