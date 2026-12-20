<?php

namespace Tests;

use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Eloquent\EloquentServiceProvider;
use Legaci\Eloquent\Output;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Author;
use Tests\Fixtures\Note;
use Tests\Fixtures\NoteData;
use Tests\Fixtures\Status;

/**
 * Runs models on every database Legaci supports: SQLite always, and MySQL
 * or Postgres when LEGACI_TEST_MYSQL or LEGACI_TEST_PGSQL holds a URL such
 * as mysql://legaci:secret@127.0.0.1:3306/legaci_test.
 */
class DriversTest extends TestCase
{
    public static function drivers(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    #[DataProvider('drivers')]
    public function test_models_write_read_cast_and_roll_back_on_the_shared_connection(string $driver): void
    {
        $config = ['driver' => 'sqlite', 'database' => ':memory:'];

        if ($driver !== 'sqlite') {
            $url = getenv('LEGACI_TEST_'.strtoupper($driver)) ?: $this->markTestSkipped('Set LEGACI_TEST_'.strtoupper($driver)." to test $driver.");
            $parts = parse_url($url);
            $config = ['driver' => $driver, 'host' => $parts['host'], 'port' => $parts['port'] ?? null, 'database' => ltrim($parts['path'], '/'), 'username' => $parts['user'] ?? '', 'password' => $parts['pass'] ?? ''];
        }

        $app = new Application(sys_get_temp_dir().'/legaci-eloquent-drivers');
        $db = new Connection($config);
        $id = match ($driver) {
            'mysql' => 'bigint primary key auto_increment',
            'pgsql' => 'bigserial primary key',
            default => 'integer primary key autoincrement',
        };
        foreach (['notes', 'authors'] as $table) {
            $db->execute("drop table if exists $table");
        }
        $db->execute("create table authors (id $id, name varchar(50) not null)");
        $db->execute("create table notes (id $id, author_id bigint null, title varchar(50) not null, pinned boolean not null default false, status varchar(10) not null, meta text not null, created_at timestamp null, updated_at timestamp null)");
        $app->instance(Connection::class, $db);
        $app->register(EloquentServiceProvider::class);
        $app->bootstrap();

        $ada = Author::create(['name' => 'Ada']);
        $note = Note::create(['author_id' => $ada->id, 'title' => 'Ship it', 'pinned' => true, 'status' => Status::Published, 'meta' => ['a' => 1]]);
        $this->assertSame([(string) $ada->id, 'Ship it'], [(string) $db->table('notes')->value('author_id'), $db->table('notes')->value('title')]);

        $data = Output::of(NoteData::class, Note::with('author')->findOrFail($note->id));
        $this->assertSame([true, Status::Published, ['a' => 1], 'ADA'], [$data->pinned, $data->status, $data->meta, $data->author?->displayName]);

        try {
            $db->transaction(function () {
                Author::create(['name' => 'Grace']);
                throw new \RuntimeException('Undo it.');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(1, Author::count());

        $app->make(\Illuminate\Database\Connection::class)->transaction(fn () => Author::create(['name' => 'Linus']));
        $this->assertSame(2, (int) $db->scalar('select count(*) from authors'), "Eloquent's own transactions commit on the shared PDO too.");
    }
}
