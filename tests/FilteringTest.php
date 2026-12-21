<?php

namespace Tests;

use DateTimeImmutable;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Database\Filter;
use Legaci\Database\Sort;
use Legaci\Eloquent\EloquentServiceProvider;
use Legaci\Eloquent\Output;
use Legaci\Http\Input;
use Legaci\Pagination\CursorInput;
use Legaci\Pagination\CursorPage;
use Legaci\Routing\Attributes\Get;
use Legaci\Routing\Router;
use Legaci\Testing\MakesRequests;
use Legaci\Validation\Rules\ListOf;
use LogicException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Ticket;
use Tests\Fixtures\TicketStatus;

final class TicketQuery implements Input
{
    public function __construct(
        #[Filter, ListOf(TicketStatus::class)] public array $status = [],
        #[Filter('status', op: '!='), ListOf(TicketStatus::class)] public array $notStatus = [],
        #[Filter(op: 'contains')] public ?string $title = null,
        #[Filter('title', op: 'starts_with')] public ?string $prefix = null,
        #[Filter('created_at', op: '>=')] public ?DateTimeImmutable $since = null,
        #[Filter('status')] public ?TicketStatus $exactly = null,
        #[Sort(['title', 'date' => 'created_at'])] public string $sort = '-date',
    ) {
    }
}

final class TicketRow
{
    public function __construct(public int $id, public string $title)
    {
    }
}

final class TicketController
{
    #[Get('/tickets', name: 'tickets.index')]
    #[ListOf(TicketRow::class)]
    public function index(TicketQuery $query, CursorInput $page): CursorPage
    {
        return Output::cursorPage(TicketRow::class, Ticket::filter($query)->cursorPaginate($page->perPage));
    }
}

/**
 * The same rows, requests, and answers as the framework's own
 * FilteringTest, so filter() means the same on either query builder.
 */
class FilteringTest extends TestCase
{
    use MakesRequests;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-eloquent-filtering-test');
        $app->make(Router::class)->registerController(TicketController::class);

        $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->execute('create table tickets (id integer primary key, status text not null, title text not null, created_at text not null)');
        foreach ([
            [1, 'draft', 'Plan Q1', '2026-01-05 09:00:00'],
            [2, 'review', '100% done', '2026-01-05 09:00:00'],
            [3, 'draft', 'plan budget', '2026-02-01 00:00:00'],
            [4, 'done', 'Shipping plan', '2026-03-01 12:00:00'],
            [5, 'review', '100 done_ish', '2026-01-05 09:00:00'],
        ] as [$id, $status, $title, $created]) {
            $db->insert('tickets', ['id' => $id, 'status' => $status, 'title' => $title, 'created_at' => $created]);
        }
        $app->instance(Connection::class, $db);
        $app->register(EloquentServiceProvider::class);
        $app->bootstrap();

        return $app;
    }

    /**
     * @return list<int>
     */
    private function ids(array $query): array
    {
        return array_column($this->get('/tickets', $query + ['perPage' => 100])->assertOk()->json('data'), 'id');
    }

    public function test_filters_apply_only_when_sent_and_bind_typed_values(): void
    {
        $this->assertSame([4, 3, 5, 2, 1], $this->ids([]));
        $this->assertSame([3, 5, 2, 1], $this->ids(['status' => ['draft', 'review']]));
        $this->assertSame([3, 1], $this->ids(['status' => ['draft']]));
        $this->assertSame([5, 2], $this->ids(['notStatus' => ['draft', 'done']]));
        $this->assertSame([4, 3], $this->ids(['since' => '2026-02-01']), 'from includes the boundary');
        $this->assertSame([3, 1], $this->ids(['status' => ['draft'], 'since' => '2026-01-01']), 'filters combine with and');
        $this->assertSame([4], $this->ids(['exactly' => 'done']), 'A single enum binds its value.');
    }

    public function test_text_filters_ignore_case_and_treat_wildcards_as_text(): void
    {
        $this->assertSame([4, 3, 1], $this->ids(['title' => 'PLAN']));
        $this->assertSame([3, 1], $this->ids(['prefix' => 'plan']));
        $this->assertSame([2], $this->ids(['title' => '100%']));
        $this->assertSame([], $this->ids(['title' => '0_d']), 'An underscore matches only an underscore.');
        $this->assertSame([5], $this->ids(['title' => 'e_i']));
        $this->assertSame([], $this->ids(['title' => 'x!']));
    }

    public function test_sort_takes_several_keys(): void
    {
        $this->assertSame([5, 2, 1, 3, 4], $this->ids(['sort' => 'date,title']));
        $this->assertSame([1, 2, 5, 3, 4], $this->ids(['sort' => 'date,-title']));
        $this->assertSame([3, 4, 1, 2, 5], $this->ids(['sort' => '-title']));
    }

    public function test_cursor_pages_walk_a_sorted_list_with_ties_without_gaps_or_repeats(): void
    {
        foreach (['-date', 'date', 'date,-title'] as $sort) {
            $seen = [];
            $cursor = null;

            do {
                $response = $this->get('/tickets', ['sort' => $sort, 'perPage' => 2] + ($cursor === null ? [] : ['cursor' => $cursor]))->assertOk();
                array_push($seen, ...array_column($response->json('data'), 'id'));
                $cursor = $response->json('meta.nextCursor');
            } while ($cursor !== null);

            $this->assertSame($this->ids(['sort' => $sort]), $seen, "Pages sorted by $sort");
        }
    }

    public function test_an_input_without_filter_fields_is_refused(): void
    {
        $this->app();

        $this->expectExceptionObject(new LogicException(TicketRow::class.' has no #[Filter] or #[Sort] fields for filter() to apply.'));
        Ticket::filter(new TicketRow(1, 'x'));
    }
}
