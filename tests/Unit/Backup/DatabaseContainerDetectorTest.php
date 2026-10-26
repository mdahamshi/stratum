<?php

namespace Tests\Unit\Backup;

use App\Services\Backup\DatabaseContainerDetector;
use Tests\TestCase;

/**
 * Unit tests for DatabaseContainerDetector.
 *
 * Parses REAL-shaped `docker inspect --format '{{json .}}'` output.
 * Fixtures based on real tool output shapes. The container ID comes from each
 * record's own `Id` field (see the detector docblock for why it is not matched
 * positionally against `docker ps`).
 */
class DatabaseContainerDetectorTest extends TestCase
{
    /** @var string Real docker inspect output with postgres, mysql, mariadb, and jellyfin */
    private string $dockerInspect;

    /** @var string Docker inspect output with compose labels (service and project) */
    private string $dockerInspectWithCompose;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dockerInspect = <<<'JSON'
{"Id":"e5b2f9c0a1d4","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16-alpine","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=myapp","POSTGRES_PASSWORD=secret123","PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin","PGDATA=/var/lib/postgresql/data"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"9d81b4a2c7e0","Name":"/mysql","Config":{"Hostname":"mysql","Image":"mysql:8.0","Labels":{},"Env":["MYSQL_USER=appuser","MYSQL_DATABASE=appdb","MYSQL_PASSWORD=mysqlpass","PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"3c44a6e1b92f","Name":"/mariadb","Config":{"Hostname":"mariadb","Image":"mariadb:11","Labels":{},"Env":["MYSQL_ROOT_PASSWORD=rootpass","MYSQL_DATABASE=appdb","PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"a1b2c3d4e5f6","Name":"/jellyfin","Config":{"Hostname":"jellyfin","Image":"lscr.io/linuxserver/jellyfin:latest","Labels":{"com.docker.compose.service":"jellyfin"},"Env":["PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON;

        $this->dockerInspectWithCompose = <<<'JSON'
{"Id":"abc123","Name":"/myproject-db-1","Config":{"Hostname":"myproject-db-1","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"myproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"def456","Name":"/otherproject-postgres-1","Config":{"Hostname":"otherproject-postgres-1","Image":"postgres:15","Labels":{"com.docker.compose.service":"postgres","com.docker.compose.project":"otherproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"nolabels","Name":"/standalone-postgres","Config":{"Hostname":"standalone-postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON;
    }

    public function test_detects_postgres_container(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);

        $postgres = collect($databases)->firstWhere('engine', 'postgres');
        $this->assertNotNull($postgres);
        $this->assertEquals('postgres', $postgres['container_name']);
        $this->assertEquals('e5b2f9c0a1d4', $postgres['container_id']);
        $this->assertEquals('postgres', $postgres['slug']);
        $this->assertEquals('postgres', $postgres['image_base']);
    }

    public function test_detects_mysql_container(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);

        $mysql = collect($databases)->firstWhere('engine', 'mysql');
        $this->assertNotNull($mysql);
        $this->assertEquals('mysql', $mysql['container_name']);
        $this->assertEquals('mysql', $mysql['slug']);
        $this->assertEquals('mysql', $mysql['image_base']);
    }

    public function test_detects_mariadb_container(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);

        $mariadb = collect($databases)->firstWhere('engine', 'mariadb');
        $this->assertNotNull($mariadb);
        $this->assertEquals('mariadb', $mariadb['container_name']);
        $this->assertEquals('mariadb', $mariadb['slug']);
        $this->assertEquals('mariadb', $mariadb['image_base']);
    }

    public function test_ignores_non_database_containers(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);

        $jellyfin = collect($databases)->firstWhere('container_name', 'jellyfin');
        $this->assertNull($jellyfin);
    }

    public function test_returns_empty_for_empty_ps(): void
    {
        $databases = DatabaseContainerDetector::detect('');
        $this->assertEmpty($databases);
    }

    public function test_returns_empty_for_no_containers(): void
    {
        $databases = DatabaseContainerDetector::detect("\n\n");
        $this->assertEmpty($databases);
    }

    public function test_derive_credentials_postgres(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);
        $postgres = collect($databases)->firstWhere('engine', 'postgres');

        $creds = DatabaseContainerDetector::deriveCredentials($postgres);

        $this->assertNotNull($creds);
        $this->assertEquals('postgres', $creds['user']);
        $this->assertEquals('myapp', $creds['database']);
        $this->assertEquals('secret123', $creds['password']);
        $this->assertEquals('postgres', $creds['host']);
    }

    public function test_derive_credentials_mysql(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);
        $mysql = collect($databases)->firstWhere('engine', 'mysql');

        $creds = DatabaseContainerDetector::deriveCredentials($mysql);

        $this->assertNotNull($creds);
        $this->assertEquals('appuser', $creds['user']);
        $this->assertEquals('appdb', $creds['database']);
        $this->assertEquals('mysqlpass', $creds['password']);
        $this->assertEquals('mysql', $creds['host']);
    }

    public function test_derive_credentials_mariadb_with_root(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);
        $mariadb = collect($databases)->firstWhere('engine', 'mariadb');

        $creds = DatabaseContainerDetector::deriveCredentials($mariadb);

        $this->assertNotNull($creds);
        $this->assertEquals('root', $creds['user']);
        $this->assertEquals('appdb', $creds['database']);
        $this->assertEquals('rootpass', $creds['password']);
        $this->assertEquals('mariadb', $creds['host']);
    }

    public function test_derive_credentials_returns_null_for_missing_password(): void
    {
        $inspectOutput = <<<'JSON'
{"Id":"nopass","Name":"/nopass","Config":{"Hostname":"nopass","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON;

        $databases = DatabaseContainerDetector::detect($inspectOutput);
        $db = $databases[0] ?? null;

        $this->assertNotNull($db);
        $creds = DatabaseContainerDetector::deriveCredentials($db);
        $this->assertNull($creds);
    }

    public function test_derive_credentials_works_for_custom_network(): void
    {
        $inspectOutput = <<<'JSON'
{"Id":"customnet","Name":"/customnet","Config":{"Hostname":"customnet","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret","PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"]},"HostConfig":{"NetworkMode":"custom-network"}}
JSON;

        $databases = DatabaseContainerDetector::detect($inspectOutput);
        $db = $databases[0] ?? null;

        $this->assertNotNull($db);
        $creds = DatabaseContainerDetector::deriveCredentials($db);
        $this->assertNotNull($creds);
        $this->assertEquals('postgres', $creds['user']);
        $this->assertEquals('test', $creds['database']);
        $this->assertEquals('secret', $creds['password']);
        $this->assertEquals('customnet', $creds['host']); // host is container name
    }

    public function test_derive_credentials_fallback_postgres_user_db(): void
    {
        $inspectOutput = <<<'JSON'
{"Id":"minimal","Name":"/minimal","Config":{"Hostname":"minimal","Image":"postgres:16","Labels":{},"Env":["POSTGRES_PASSWORD=secret","PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON;

        $databases = DatabaseContainerDetector::detect($inspectOutput);
        $db = $databases[0] ?? null;

        $this->assertNotNull($db);
        $creds = DatabaseContainerDetector::deriveCredentials($db);

        $this->assertNotNull($creds);
        $this->assertEquals('postgres', $creds['user']); // fallback
        $this->assertEquals('minimal', $creds['database']); // fallback to container name
    }

    public function test_detect_handles_image_with_tag_and_digest(): void
    {
        $inspectOutput = <<<'JSON'
{"Id":"tagged","Name":"/tagged","Config":{"Hostname":"tagged","Image":"postgres:16-alpine","Labels":{},"Env":["POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"digested","Name":"/digested","Config":{"Hostname":"digested","Image":"postgres@sha256:abc123","Labels":{},"Env":["POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON;

        $databases = DatabaseContainerDetector::detect($inspectOutput);

        $this->assertCount(2, $databases);
        $this->assertEquals('postgres', $databases[0]['image_base']);
        $this->assertEquals('postgres', $databases[1]['image_base']);
    }

    public function test_detect_exposes_service_and_compose_project_for_labelled_containers(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspectWithCompose);

        $this->assertCount(3, $databases);

        // First container: myproject-db-1 with service=db, project=myproject
        $db1 = collect($databases)->firstWhere('container_name', 'myproject-db-1');
        $this->assertNotNull($db1);
        $this->assertEquals('db', $db1['service']);
        $this->assertEquals('myproject', $db1['compose_project']);

        // Second container: otherproject-postgres-1 with service=postgres, project=otherproject
        $db2 = collect($databases)->firstWhere('container_name', 'otherproject-postgres-1');
        $this->assertNotNull($db2);
        $this->assertEquals('postgres', $db2['service']);
        $this->assertEquals('otherproject', $db2['compose_project']);

        // Third container: standalone-postgres without compose labels
        $db3 = collect($databases)->firstWhere('container_name', 'standalone-postgres');
        $this->assertNotNull($db3);
        $this->assertEquals('', $db3['service']);
        $this->assertEquals('', $db3['compose_project']);
    }

    public function test_detect_exposes_empty_service_and_compose_project_for_unlabelled_containers(): void
    {
        $databases = DatabaseContainerDetector::detect($this->dockerInspect);

        $postgres = collect($databases)->firstWhere('engine', 'postgres');
        $this->assertNotNull($postgres);
        $this->assertEquals('postgres', $postgres['container_name']);
        $this->assertEquals('', $postgres['service']);
        $this->assertEquals('', $postgres['compose_project']);

        $mysql = collect($databases)->firstWhere('engine', 'mysql');
        $this->assertNotNull($mysql);
        $this->assertEquals('mysql', $mysql['container_name']);
        $this->assertEquals('', $mysql['service']);
        $this->assertEquals('', $mysql['compose_project']);

        $mariadb = collect($databases)->firstWhere('engine', 'mariadb');
        $this->assertNotNull($mariadb);
        $this->assertEquals('mariadb', $mariadb['container_name']);
        $this->assertEquals('', $mariadb['service']);
        $this->assertEquals('', $mariadb['compose_project']);
    }
}
