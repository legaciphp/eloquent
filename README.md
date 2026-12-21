# Legaci Eloquent

Use [Laravel's Eloquent ORM](https://laravel.com/docs/eloquent) in [Legaci](https://github.com/legaciphp/framework) apps. Models run on Legaci's own database connection, actions still return typed output classes for the OpenAPI document and TypeScript client, and a long-running worker starts each request clean.

```bash
composer require legaci/eloquent
```

Add the provider in `bootstrap/app.php`:

```php
return Application::configure(basePath: dirname(__DIR__))
    ->withModules()
    ->withProviders([Legaci\Eloquent\EloquentServiceProvider::class])
    // ...
    ->create();
```

There's no separate database config: Eloquent uses `config/database.php` and the same connection. Migrations stay Legaci's SQL files.

## Models are Eloquent models

Write models as you would in Laravel, in a module's `src/`:

```php
namespace Notes;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Note extends Model
{
    protected $guarded = [];

    protected $casts = ['pinned' => 'boolean', 'status' => Status::class];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

Use them through their own methods, such as `Note::create()`, `Note::where(...)->get()`, and `$note->save()`. The bridge sets up no `DB` facade and no global `Capsule`.

## Actions return output classes

An Eloquent model's fields aren't declared PHP types, so Legaci can't describe a model it's handed. Return an output class instead, and build it with `Output`:

```php
use Legaci\Eloquent\Output;

final class NoteData
{
    public function __construct(
        public int $id,
        public string $title,
        public bool $pinned,
        public DateTimeImmutable $createdAt,
        public ?UserData $author,
        #[ListOf(CommentData::class)] public array $comments = [],
    ) {
    }
}

#[Get('/notes/{id}', errors: [404])]
public function show(int $id): NoteData
{
    return Output::of(NoteData::class, Note::with('author')->find($id) ?? abort(404));
}

#[Get('/notes')]
#[ListOf(NoteData::class)]
public function index(PageInput $page): Page
{
    return Output::page(NoteData::class, Note::with('author')->latest()->paginate($page->perPage));
}
```

Each parameter reads the attribute with its own name or its snake_case name, through the model's casts and accessors, and converts it to the parameter's type as Legaci's own queries do. A loaded relation becomes the parameter's class, or for a collection, a list of the class `#[ListOf]` names. `Output::list()` builds a list, `Output::page()` turns `paginate()` into a Legaci `Page`, and `Output::cursorPage()` turns `cursorPaginate()` into a `CursorPage`. `paginate()` and `cursorPaginate()` read `?page=` and `?cursor=` from the request.

`Output` never loads a relation itself. If an output class asks for one the query didn't load with `with()`, it throws, unless the parameter has a default.

## Filtering and sorting

With Legaci's [filtering and sorting](https://legaci-php.mintlify.app/database/filtering), use `Filterable` on a model to apply the same `#[Filter]` and `#[Sort]` Input classes to its queries:

```php
use Legaci\Eloquent\Filterable;

final class Note extends Model
{
    use Filterable;
}

#[Get('/notes')]
#[ListOf(NoteData::class)]
public function index(NoteQuery $query, CursorInput $page): CursorPage
{
    return Output::cursorPage(NoteData::class, Note::filter($query)->cursorPaginate($page->perPage));
}
```

`filter()` applies each filter the client sent and the sort order, with the same operators and meaning as `Query::filter()`, so an Input class works with either query builder. It's a scope, so it also works on relations, as in `$user->notes()->filter($query)`. Columns are qualified with the model's table, so a filter stays unambiguous next to a join or a tenant scope.

## Lazy loading throws outside production

Outside production, the bridge turns on Eloquent's strict mode. Lazy loading throws, because it runs one query per row. So does reading an attribute the query didn't select, or setting one that isn't fillable, so these mistakes surface in tests. Set `eloquent.strict` in `config/eloquent.php` to `true` or `false` to choose for yourself:

```php
return ['strict' => true];
```

## One connection for both

Models and Legaci's queries share one PDO, so each sees the other's writes, and a model saved inside `$db->transaction()` commits or rolls back with it. Pick one API to open each transaction with. A transaction opened by one can't nest inside a transaction opened by the other, because each counts its own levels; PDO refuses the second `beginTransaction()`.

## Multi-tenancy

With Legaci's [multi-tenancy](https://legaci-php.mintlify.app/security/multi-tenancy), use `BelongsToTenant` on each model whose rows belong to a tenant:

```php
use Legaci\Eloquent\BelongsToTenant;

final class Project extends Model
{
    use BelongsToTenant;
}
```

It works as Legaci's own query builder does:

- Every query reads only the current tenant's rows, including relations that load the model, so `Project::find($id)` finds nothing for another tenant's ID.
- Creating a model fills in `tenant_id`.
- Creating a model for another tenant, or changing a model's `tenant_id`, throws.
- With no tenant set, queries throw instead of reading every tenant's rows. `Project::withoutTenant()` reads across tenants.

The column is `config('tenancy.column')`, `tenant_id` by default; override `getTenantColumn()` to change it for one model. A mass update such as `Project::query()->update([...])` reads only the current tenant's rows, but skips model events, so it doesn't check `tenant_id`; don't set it there.

## Workers

In a FrankenPHP worker, the bridge resets Eloquent's connection after every request. Legaci rolls back a transaction a request left open, and the bridge zeroes Eloquent's transaction level and forgets its query log and modified-records flag. Models' own static state, such as a value cached in a static property, is yours to reset, as with any static in a worker.

## Telemetry

With OpenTelemetry on, each model query gets a client span under the request's span and a `db.client.operation.duration` measurement, with the same attributes as Legaci's own queries. Eloquent doesn't report failed queries, so a failed query's span ends with an error status when the next query starts or the request ends, and it gets no measurement.

## Versions

PHP 8.2 or later, Laravel's `illuminate/database` 11, 12, or 13, and `legaci/framework` 0.14 or 0.15. Installing Eloquent brings Laravel's `env()` helper, which takes over from Legaci's. They read the environment the same way, and the bridge installs the `vlucas/phpdotenv` package that Laravel's version needs.

## License

MIT
