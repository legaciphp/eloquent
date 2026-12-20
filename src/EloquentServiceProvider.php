<?php

namespace Legaci\Eloquent;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection as EloquentConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Http\Request;
use Legaci\Support\ServiceProvider;
use Legaci\Telemetry\Telemetry;

/**
 * Boots Eloquent on Legaci's own database connection. Models and Legaci's
 * queries share one PDO, so they see each other's writes, and a request's
 * open transaction is rolled back for both before a worker's next request.
 *
 * Add it in bootstrap/app.php: ->withProviders([EloquentServiceProvider::class]).
 */
class EloquentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Capsule::class, function (Application $app) {
            $db = $app->make(Connection::class);
            $capsule = new Capsule();
            $capsule->addConnection($db->getConfig() + ['prefix' => '', 'database' => '']);
            $capsule->setEventDispatcher(new Dispatcher($capsule->getContainer()));

            $connection = $capsule->getConnection();
            $shared = fn () => $db->pdo();
            $connection->setPdo($shared)->setReadPdo(null);
            // Reconnecting would open a second PDO; point back at the shared one.
            $connection->setReconnector(fn (EloquentConnection $connection) => $connection->setPdo($shared));

            return $capsule;
        });

        $this->app->singleton(EloquentConnection::class, fn (Application $app) => $app->make(Capsule::class)->getConnection());

        $this->app->singleton(ConnectionState::class, fn (Application $app) => new ConnectionState(
            $app->make(EloquentConnection::class),
            $app->bound(Telemetry::class) ? $app->make(Telemetry::class) : null,
        ));
    }

    public function boot(Capsule $capsule, ConnectionState $state): void
    {
        $capsule->bootEloquent();

        // Strict outside production: lazy loading, which makes a query per
        // row, throws, as do unknown attributes, so mistakes surface in tests.
        $strict = $this->app->make('config')->get('eloquent.strict');
        Model::shouldBeStrict((bool) ($strict ?? ! $this->app->environment('production')));

        // paginate() and cursorPaginate() read ?page= and ?cursor= from the current request.
        $query = fn (string $name): mixed => $this->app->bound(Request::class) ? $this->app->make(Request::class)->query->get($name) : null;
        Paginator::currentPageResolver(fn (string $name = 'page') => max(1, (int) filter_var($query($name), FILTER_VALIDATE_INT)));
        CursorPaginator::currentCursorResolver(fn (string $name = 'cursor') => is_string($cursor = $query($name)) ? Cursor::fromEncoded($cursor) : null);
    }
}
