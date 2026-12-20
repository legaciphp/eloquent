<?php

namespace Tests;

use Illuminate\Database\Connection as EloquentConnection;
use Illuminate\Database\LazyLoadingViolationException;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Eloquent\EloquentServiceProvider;
use Legaci\Eloquent\Output;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\Author;
use Tests\Fixtures\Comment;
use Tests\Fixtures\Note;
use Tests\Fixtures\NoteController;
use Tests\Fixtures\NoteData;
use Tests\Fixtures\Status;

class EloquentTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-eloquent-test');
        config(['app.env' => 'local']);
        $app->make(Router::class)->registerController(NoteController::class);

        $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->execute('create table authors (id integer primary key, name text not null)');
        $db->execute('create table notes (id integer primary key, author_id integer, title text not null, pinned integer not null default 0, status text not null, meta text not null, created_at text, updated_at text)');
        $db->execute('create table comments (id integer primary key, note_id integer not null, body text not null)');
        $app->instance(Connection::class, $db);
        $app->register(EloquentServiceProvider::class);
        $app->bootstrap();

        return $app;
    }

    private function db(): Connection
    {
        return $this->app()->make(Connection::class);
    }

    /**
     * @return array{Author, Note}
     */
    private function seed(): array
    {
        $ada = Author::create(['name' => 'Ada']);
        $note = Note::create(['author_id' => $ada->id, 'title' => 'Ship it', 'pinned' => true, 'status' => Status::Published, 'meta' => ['words' => 3]]);
        Comment::create(['note_id' => $note->id, 'body' => 'First']);
        Comment::create(['note_id' => $note->id, 'body' => 'Second']);
        Note::create(['author_id' => null, 'title' => 'Draft', 'status' => Status::Draft, 'meta' => []]);

        return [$ada, $note];
    }

    public function test_models_and_legaci_queries_share_one_connection_and_its_transactions(): void
    {
        $this->app();
        Author::create(['name' => 'Ada']);
        $this->assertSame('Ada', $this->db()->table('authors')->value('name'), 'Legaci reads what a model wrote, on an in-memory database only one PDO can see.');

        try {
            $this->db()->transaction(function () {
                Author::create(['name' => 'Grace']);
                throw new RuntimeException('Undo it.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(['Ada'], Author::pluck('name')->all(), "A model saved in Legaci's transaction rolls back with it.");
    }

    public function test_a_worker_forgets_a_transaction_a_request_left_open(): void
    {
        $this->app();
        $eloquent = $this->app()->make(EloquentConnection::class);
        $eloquent->beginTransaction();
        Author::create(['name' => 'Left open']);

        $this->app()->flushRequestState();

        $this->assertSame(0, $eloquent->transactionLevel());
        $this->assertSame(0, Author::count(), 'The open transaction was rolled back.');
        $eloquent->transaction(fn () => Author::create(['name' => 'Next request']));
        $this->assertSame(['Next request'], array_column($this->db()->select('select name from authors'), 'name'), 'The next request starts and commits its own transaction.');
    }

    public function test_output_classes_read_casts_accessors_dates_and_loaded_relations(): void
    {
        $this->app();
        [$ada, $note] = $this->seed();

        $data = Output::of(NoteData::class, Note::with('author', 'comments')->find($note->id));

        $this->assertSame([true, Status::Published, ['words' => 3]], [$data->pinned, $data->status, $data->meta]);
        $this->assertSame([$ada->id, 'ADA'], [$data->author?->id, $data->author?->displayName], 'The accessor fills displayName.');
        $this->assertSame(['First', 'Second'], array_map(fn ($c) => $c->body, $data->comments));
        $this->assertSame($note->created_at->format('c'), $data->createdAt->format('c'));

        // Comments has a default, so leaving it unloaded is allowed; author has none.
        $this->assertSame([], Output::of(NoteData::class, Note::with('author')->find($note->id))->comments);
        try {
            Output::of(NoteData::class, Note::find($note->id));
            $this->fail('Expected an unloaded relation without a default to be refused.');
        } catch (LogicException $e) {
            $this->assertSame("Load [Tests\\Fixtures\\Note]'s relation [author] with with('author') to build [Tests\\Fixtures\\NoteData], or give the parameter a default.", $e->getMessage());
        }
    }

    public function test_lazy_loading_throws_outside_production(): void
    {
        $this->app();
        $this->seed();

        $this->expectException(LazyLoadingViolationException::class);
        Note::all()->each(fn (Note $note) => $note->author);
    }

    public function test_pages_and_cursor_pages_answer_through_the_contract(): void
    {
        $this->app();
        $this->seed();

        // Every response is checked against the OpenAPI document built from NoteData.
        $this->get('/notes', ['perPage' => 1, 'page' => 2])
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Draft')
            ->assertJsonPath('data.0.author', null)
            ->assertJsonPath('meta.total', 2);

        $first = $this->get('/feed', ['perPage' => 1])->assertOk()->assertJsonPath('data.0.title', 'Ship it');
        $this->get('/feed', ['perPage' => 1, 'cursor' => $first->json('meta.nextCursor')])->assertOk()->assertJsonPath('data.0.title', 'Draft')->assertJsonPath('meta.nextCursor', null);

        $this->get('/notes/1')->assertOk()->assertJsonPath('author.displayName', 'ADA')->assertJsonCount(2, 'comments')->assertJsonPath('status', 'published');
        $this->get('/notes/99')->assertNotFound();
    }

    public function test_env_still_reads_legacis_conversions_with_illuminate_installed(): void
    {
        $_ENV['LEGACI_ELOQUENT_FLAG'] = 'false';
        $_ENV['LEGACI_ELOQUENT_EMPTY'] = '(empty)';

        $this->assertFalse(env('LEGACI_ELOQUENT_FLAG'));
        $this->assertSame('', env('LEGACI_ELOQUENT_EMPTY'));
        $this->assertSame('fallback', env('LEGACI_ELOQUENT_MISSING', 'fallback'));

        unset($_ENV['LEGACI_ELOQUENT_FLAG'], $_ENV['LEGACI_ELOQUENT_EMPTY']);
    }
}
