<?php

namespace Tests;

use Illuminate\Database\Eloquent\Model;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Eloquent\EloquentServiceProvider;
use Legaci\Tenancy\Tenancy;
use LogicException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Project;
use Tests\Fixtures\Task;

class TenancyTest extends TestCase
{
    private Tenancy $tenancy;

    protected function setUp(): void
    {
        // Each test's app has its own event dispatcher, so boot the models again to listen on it.
        Model::clearBootedModels();
        $app = new Application(sys_get_temp_dir().'/legaci-eloquent-tenancy');
        config(['tenancy' => ['tables' => ['projects', 'tasks']]]);

        $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->execute('create table tenants (id integer primary key, slug text not null)');
        $db->execute('create table projects (id integer primary key, tenant_id integer not null, name text not null)');
        $db->execute('create table tasks (id integer primary key, tenant_id integer not null, project_id integer not null, title text not null)');
        $db->execute("insert into tenants values (1, 'acme'), (2, 'globex')");
        $app->instance(Connection::class, $db);
        $app->register(EloquentServiceProvider::class);
        $app->bootstrap();

        $this->tenancy = $app->make(Tenancy::class);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function as(string $tenant, callable $callback): mixed
    {
        return $this->tenancy->run($this->tenancy->find($tenant), $callback(...));
    }

    public function test_each_tenant_creates_and_reads_only_its_own_models_and_relations(): void
    {
        $launch = $this->as('acme', function () {
            $launch = Project::create(['name' => 'Launch']);
            $launch->tasks()->create(['title' => 'Write copy']);

            return $launch;
        });
        $this->as('globex', function () use ($launch) {
            $merger = Project::create(['name' => 'Merger']);
            $merger->tasks()->create(['title' => 'Call lawyers']);
            // A Globex task hung on Acme's project, to show relations stay in the tenant.
            Task::create(['project_id' => $launch->id, 'title' => 'Snoop']);
        });

        $this->assertSame(1, $launch->tenant_id);
        $this->assertSame(['Launch'], $this->as('acme', fn () => Project::pluck('name')->all()));
        $this->assertNull($this->as('globex', fn () => Project::find($launch->id)), "Globex can't find Acme's project by its ID.");
        $this->assertSame(['Write copy'], $this->as('acme', fn () => Project::with('tasks')->first()->tasks->pluck('title')->all()));
        $this->assertSame(['Write copy'], $this->as('acme', fn () => $launch->fresh()->tasks()->pluck('title')->all()));
        $this->assertSame(0, $this->as('globex', fn () => Project::where('name', 'Launch')->delete()));
        $this->assertSame(2, Project::withoutTenant()->count());
    }

    public function test_it_refuses_to_run_with_no_tenant_or_to_cross_tenants(): void
    {
        foreach ([fn () => Project::count(), fn () => Project::create(['name' => 'Orphan'])] as $query) {
            try {
                $query();
                $this->fail('A query with no tenant should throw.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Tests\Fixtures\Project belongs to tenants, but no tenant is set.', $e->getMessage());
            }
        }

        $this->as('acme', function () {
            $project = Project::create(['name' => 'Launch']);

            foreach ([
                fn () => Project::create(['name' => 'Sneaky', 'tenant_id' => 2]),
                fn () => $project->update(['tenant_id' => 2]),
            ] as $cross) {
                try {
                    $cross();
                    $this->fail('Crossing tenants should throw.');
                } catch (LogicException $e) {
                    $this->assertMatchesRegularExpression('/tenant/', $e->getMessage());
                }
            }

            $this->assertSame('1', (string) Project::create(['name' => 'Explicit', 'tenant_id' => 1])->tenant_id, 'Naming the current tenant is fine.');
        });

        $this->assertSame(['1', '1'], Project::withoutTenant()->pluck('tenant_id')->map(fn ($id) => (string) $id)->all());
    }
}
