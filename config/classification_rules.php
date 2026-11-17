<?php

use App\Enums\DataNature;
use App\Enums\Tier;

/**
 * The curated rule table — 18 distinct apps / 19 keys (the immich twins share one rule set). Versioned config, shipped inside the
 * Laravel app — deliberately NOT an external repo/YAML/PR pipeline.
 * See classification-model.md §6.
 *
 * Each rule: application name (matches Application::$slug), a list of
 * path matchers, and the data_nature/tier/confidence/reason to assign
 * when a matcher fires. data_nature is assigned explicitly per path,
 * never inferred (classification-model.md §2.2). An optional
 * `exclude_subpaths` lists subpaths of the matched mount that are excluded
 * from the backup (resolved to host paths on the plan item and passed to
 * restic as `--exclude`); they are subpaths, not separate plan items.
 */
$immichRules = [
    [
        'match' => '/data',
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 99,
        'reason' => 'Original user media',
        'exclude_subpaths' => [
            ['path' => 'thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library'],
        ],
    ],
    [
        'match' => '/data/thumbs*',
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 92,
        'reason' => 'Generated thumbnails — costly to rebuild on a large library',
    ],
    [
        'match' => '/data/library*',
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 99,
        'reason' => 'Original user media',
    ],
];

return [

    'jellyfin' => [
        [
            'match' => '/cache*',
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
            'confidence' => 98,
            'reason' => 'Known Jellyfin transcode/cache path',
        ],
        [
            'match' => '/config',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Jellyfin config and library metadata',
        ],
    ],

    'immich' => $immichRules,
    'immich-server' => $immichRules,

    'postgres' => [
        [
            'match' => '/var/lib/postgresql/data',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Primary database data directory',
        ],
    ],

    'mysql' => [
        [
            'match' => '/var/lib/mysql',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Primary database data directory',
        ],
    ],

    'mariadb' => [
        [
            'match' => '/var/lib/mysql',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Primary database data directory',
        ],
    ],

    'mongo' => [
        [
            'match' => '/data/db',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Primary database data directory',
        ],
        [
            'match' => '/data/configdb',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Config server / sharding metadata directory',
        ],
    ],

    'redis' => [
        [
            'match' => '/data*',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'AOF/RDB persistence directory',
        ],
    ],

    'plex' => [
        [
            'match' => '/config',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Plex config and library metadata',
        ],
        [
            'match' => '/transcode*',
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
            'confidence' => 98,
            'reason' => 'Plex transcode/cache staging',
        ],
    ],

    'nextcloud' => [
        [
            'match' => '/data',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Nextcloud user data (files/) — canonical mounted user-data volume',
        ],
        [
            'match' => '/var/www/html/data*',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 95,
            'reason' => 'Nextcloud default in-container data directory when not separately mounted',
        ],
    ],

    'vaultwarden' => [
        [
            'match' => '/data',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'SQLite database + config backup source — no disposable path in standard image',
        ],
    ],

    'ghost' => [
        [
            'match' => '/var/lib/ghost/content',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Ghost content volume — themes, posts, images, and sqlite database',
        ],
    ],

    'wordpress' => [
        [
            'match' => '/var/www/html*',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 95,
            'reason' => 'WordPress web root — user uploads, themes, and core in mounted volume',
        ],
    ],

    'n8n' => [
        [
            'match' => '/home/node/.n8n*',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 95,
            'reason' => 'n8n config, sqlite database, and encrypted credentials',
        ],
    ],

    'gitea' => [
        [
            'match' => '/data*',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 95,
            'reason' => 'Gitea data volume — git repositories, config, and database',
        ],
    ],

    'sonarr' => [
        [
            'match' => '/config',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Sonarr app config + sqlite DB',
        ],
    ],

    'radarr' => [
        [
            'match' => '/config',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Radarr app config + sqlite DB',
        ],
    ],

    'prowlarr' => [
        [
            'match' => '/config',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Prowlarr indexer config + DB',
        ],
    ],

    'qbittorrent' => [
        [
            'match' => '/config',
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'qBittorrent settings + resume data (BT_backup, torrent state) — not cheaply rebuilt',
        ],
    ],

    // Corpus current as of GF-1f. Additions follow the reviewed, curated-only discipline (classification-model.md §6).

];
