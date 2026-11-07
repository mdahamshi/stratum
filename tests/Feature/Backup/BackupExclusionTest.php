<?php

namespace Tests\Feature\Backup;

use App\Models\Application;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupExclusionSet;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackupExclusionTest extends TestCase
{
    use RefreshDatabase;

    public function test_compose_stacks_table_has_required_columns(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        $exclusion = ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'excluded_at' => Carbon::now(),
        ]);

        $this->assertDatabaseHas('compose_stacks', [
            'id' => $exclusion->id,
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
        ]);

        $this->assertInstanceOf(CarbonInterface::class, $exclusion->excluded_at);
        $this->assertInstanceOf(CarbonInterface::class, $exclusion->created_at);
        $this->assertInstanceOf(CarbonInterface::class, $exclusion->updated_at);
    }

    public function test_compose_stack_unique_index_rejects_duplicate_stack(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'excluded_at' => Carbon::now(),
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('idx_compose_stacks_server_stack');

        ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'excluded_at' => Carbon::now(),
        ]);
    }

    public function test_compose_stack_unique_index_allows_different_working_dir(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'excluded_at' => Carbon::now(),
        ]);

        $exclusion2 = ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin-v2',
            'excluded_at' => Carbon::now(),
        ]);

        $this->assertDatabaseCount('compose_stacks', 2);
        $this->assertEquals('/opt/docker/jellyfin-v2', $exclusion2->compose_working_dir);
    }

    public function test_compose_stack_unique_index_allows_different_server(): void
    {
        $user = User::factory()->create();
        $server1 = Server::factory()->create(['user_id' => $user->id]);
        $server2 = Server::factory()->create(['user_id' => $user->id]);

        ComposeStack::create([
            'server_id' => $server1->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'excluded_at' => Carbon::now(),
        ]);

        $exclusion2 = ComposeStack::create([
            'server_id' => $server2->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'excluded_at' => Carbon::now(),
        ]);

        $this->assertDatabaseCount('compose_stacks', 2);
        $this->assertEquals($server2->id, $exclusion2->server_id);
    }

    public function test_compose_stack_unique_index_on_name_override(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'name_override' => 'my-jellyfin',
            'excluded_at' => Carbon::now(),
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('idx_compose_stacks_server_name');

        ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'immich',
            'compose_working_dir' => '/opt/docker/immich',
            'name_override' => 'my-jellyfin',
            'excluded_at' => Carbon::now(),
        ]);
    }

    public function test_compose_stack_name_override_unique_allows_null(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'name_override' => null,
            'excluded_at' => Carbon::now(),
        ]);

        // Multiple rows with null name_override should be allowed (unique index ignores nulls)
        $exclusion2 = ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'immich',
            'compose_working_dir' => '/opt/docker/immich',
            'name_override' => null,
            'excluded_at' => Carbon::now(),
        ]);

        $this->assertDatabaseCount('compose_stacks', 2);
        $this->assertNull($exclusion2->name_override);
    }

    public function test_compose_stack_belongs_to_server(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        $exclusion = ComposeStack::factory()->create([
            'server_id' => $server->id,
        ]);

        $this->assertInstanceOf(Server::class, $exclusion->server);
        $this->assertEquals($server->id, $exclusion->server->id);
    }

    public function test_compose_stack_factory_creates_valid_record(): void
    {
        $exclusion = ComposeStack::factory()->create();

        $this->assertDatabaseHas('compose_stacks', [
            'id' => $exclusion->id,
        ]);
        $this->assertNotNull($exclusion->server_id);
        $this->assertNotNull($exclusion->compose_project);
        $this->assertNotNull($exclusion->excluded_at);
    }

    public function test_application_backup_excluded_at_round_trips_as_datetime(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);
        $now = Carbon::parse('2026-11-06 12:34:56');

        $application = Application::factory()->create([
            'server_id' => $server->id,
            'backup_excluded_at' => $now,
        ]);

        $this->assertInstanceOf(CarbonInterface::class, $application->backup_excluded_at);
        $this->assertEquals('2026-11-06 12:34:56', $application->backup_excluded_at->format('Y-m-d H:i:s'));

        // Fresh from database
        $fresh = Application::find($application->id);
        $this->assertInstanceOf(CarbonInterface::class, $fresh->backup_excluded_at);
        $this->assertEquals('2026-11-06 12:34:56', $fresh->backup_excluded_at->format('Y-m-d H:i:s'));
    }

    public function test_application_backup_excluded_at_can_be_null(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        $application = Application::factory()->create([
            'server_id' => $server->id,
            'backup_excluded_at' => null,
        ]);

        $this->assertNull($application->backup_excluded_at);

        $fresh = Application::find($application->id);
        $this->assertNull($fresh->backup_excluded_at);
    }

    public function test_application_backup_excluded_at_is_fillable(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);
        $now = Carbon::now();

        $application = Application::factory()->create([
            'server_id' => $server->id,
        ]);

        $application->fill(['backup_excluded_at' => $now])->save();

        $this->assertInstanceOf(CarbonInterface::class, $application->fresh()->backup_excluded_at);
    }

    public function test_stack_exclusion_matches_when_application_has_null_working_dir_and_exclusion_has_empty_string(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        // Create a stack exclusion with compose_working_dir = '' (empty string)
        $exclusion = ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '',
            'excluded_at' => Carbon::now(),
        ]);

        // Create an application with compose_project set but compose_working_dir = null
        $application = Application::factory()->create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => null,
        ]);

        // Build the exclusion set
        $exclusionSet = new BackupExclusionSet(
            [ComposeStack::keyFor($exclusion->compose_project, $exclusion->compose_working_dir) => $exclusion],
            []
        );

        // Both methods should match the stack exclusion
        $this->assertTrue($exclusionSet->excludes($application), 'excludes() should match when application has null compose_working_dir and exclusion has empty string');
        $this->assertNotNull($exclusionSet->matchingStackExclusion($application), 'matchingStackExclusion() should return the exclusion when application has null compose_working_dir and exclusion has empty string');
        $this->assertEquals($exclusion->id, $exclusionSet->matchingStackExclusion($application)?->id);
    }

    public function test_compose_stack_excluded_at_can_be_null(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        // Create a ComposeStack row without exclusion (just for naming)
        $stack = ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'name_override' => 'my-jellyfin',
            'excluded_at' => null,
        ]);

        $this->assertNull($stack->excluded_at);
        $this->assertEquals('my-jellyfin', $stack->name_override);
    }

    public function test_stack_exclusion_excludes_when_excluded_at_set(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        // Create a stack exclusion with excluded_at set
        $exclusion = ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'excluded_at' => Carbon::now(),
        ]);

        // Create an application in that stack
        $application = Application::factory()->create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
        ]);

        // Build the exclusion set
        $exclusionSet = new BackupExclusionSet(
            [ComposeStack::keyFor($exclusion->compose_project, $exclusion->compose_working_dir) => $exclusion],
            []
        );

        // Should be excluded
        $this->assertTrue($exclusionSet->excludes($application));
        $this->assertNotNull($exclusionSet->matchingStackExclusion($application));
    }

    public function test_stack_exclusion_does_not_exclude_when_excluded_at_null(): void
    {
        $user = User::factory()->create();
        $server = Server::factory()->create(['user_id' => $user->id]);

        // Create a ComposeStack row with excluded_at = null (just for naming)
        $exclusion = ComposeStack::create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
            'name_override' => 'my-jellyfin',
            'excluded_at' => null,
        ]);

        // Create an application in that stack
        $application = Application::factory()->create([
            'server_id' => $server->id,
            'compose_project' => 'jellyfin',
            'compose_working_dir' => '/opt/docker/jellyfin',
        ]);

        // Build the exclusion set
        $exclusionSet = new BackupExclusionSet(
            [ComposeStack::keyFor($exclusion->compose_project, $exclusion->compose_working_dir) => $exclusion],
            []
        );

        // Should NOT be excluded because excluded_at is null
        $this->assertFalse($exclusionSet->excludes($application));
        $this->assertNull($exclusionSet->matchingStackExclusion($application));
    }
}
