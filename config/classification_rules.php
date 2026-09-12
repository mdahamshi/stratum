<?php

use App\Enums\DataNature;
use App\Enums\Tier;

/**
 * The curated ~25-app rule table. Versioned config, shipped inside the
 * Laravel app — deliberately NOT an external repo/YAML/PR pipeline.
 * See classification-model.md §6.
 *
 * Each rule: application name (matches Application::$name), a list of
 * path matchers, and the data_nature/tier/confidence/reason to assign
 * when a matcher fires. data_nature is assigned explicitly per path,
 * never inferred (classification-model.md §2.2).
 */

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

    'immich' => [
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
    ],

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

    // TODO: remaining ~14 curated apps per roadmap.md Phase 4 list
    // (MySQL/MariaDB, MongoDB, Redis, Plex, Nextcloud, Vaultwarden,
    //  Ghost, WordPress, n8n, Gitea, Sonarr, Radarr, Prowlarr,
    //  qBittorrent, node_modules/.cache, .next/cache, build caches...)

];
