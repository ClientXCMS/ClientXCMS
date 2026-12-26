<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\BoundsApiPageSize;
use App\Http\Middleware\AuthorizeApplicationApi;
use App\Http\Middleware\EnsureApplicationApiPrincipal;
use App\Models\Admin\Admin;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\QueryBuilderRequest;

class AbstractApiController
{
    use BoundsApiPageSize;

    protected string $model;

    protected int $perPage = 25;

    protected array $sorts = [];

    protected array $relations = [];

    protected array $filters = [];

    /** Amounts, compared to the cent. */
    protected array $amountFilters = [];

    /** Free text and dates, searched by part: any other filter matches the whole value. */
    protected array $partialFilters = [
        'name', 'firstname', 'lastname', 'email', 'phone', 'subject', 'description', 'reason',
        'slug', 'code', 'domain', 'address', 'hostname', 'created_at', 'updated_at',
    ];

    /**
     * Includes that expose another API resource, with that resource. Route checks only
     * cover the resource of the route, so these are checked per request (see authorizeIncludes).
     */
    private const INCLUDE_RESOURCES = [
        'customer' => 'customers',
        'invoices' => 'invoices',
        'services' => 'services',
        'tickets' => 'tickets',
    ];

    protected function queryIndex(Request $request): LengthAwarePaginator
    {
        $this->authorizeIncludes($request);

        $page = QueryBuilder::for($this->model)
            ->allowedFilters($this->allowedFilters())
            ->allowedSorts($this->sorts)
            ->allowedIncludes($this->relations)
            ->paginate($this->boundedPageSize($request, $this->perPage))
            ->appends(request()->query());
        $this->hideUnlistableRelations($request, $page->items());

        return $page;
    }

    protected function queryShow($id): LengthAwarePaginator
    {
        $this->authorizeIncludes(request());

        $page = QueryBuilder::for($this->model)
            ->allowedFilters($this->allowedFilters())
            ->allowedSorts($this->sorts)
            ->allowedIncludes($this->relations)
            ->where('id', $id)
            ->paginate($this->boundedPageSize(request(), $this->perPage))
            ->appends(request()->query());
        $this->hideUnlistableRelations(request(), $page->items());

        return $page;
    }

    protected function allowedFilters(): array
    {
        $filters = array_map(fn ($filter) => match (true) {
            ! is_string($filter) => $filter,
            in_array($filter, $this->partialFilters, true) => AllowedFilter::partial($filter),
            default => AllowedFilter::exact($filter),
        }, $this->filters);

        // Prices are stored as single precision floats, which do not equal the decimal they show.
        $amounts = array_map(fn (string $filter) => AllowedFilter::callback($filter, function (Builder $query, $value) use ($filter) {
            $column = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn($filter));
            $query->whereIn(DB::raw("ROUND({$column}, 2)"), Arr::wrap($value));
        }), $this->amountFilters);

        return array_merge($filters, $amounts);
    }

    /**
     * Refuse (403, like the endpoint itself would) an include that loads another
     * resource unless the token and the owner's role may list that resource.
     */
    protected function authorizeIncludes(Request $request): void
    {
        $user = $request->user();
        if (! $user instanceof Admin) {
            return;
        }
        $suffixes = [config('query-builder.count_suffix', 'Count'), config('query-builder.exists_suffix', 'Exists')];
        foreach (QueryBuilderRequest::fromRequest($request)->includes() as $include) {
            $relation = trim((string) $include);
            foreach ($suffixes as $suffix) {
                if (! array_key_exists($relation, self::INCLUDE_RESOURCES) && Str::endsWith($relation, $suffix)) {
                    $relation = Str::beforeLast($relation, $suffix);
                }
            }
            $resource = self::INCLUDE_RESOURCES[$relation] ?? null;
            if ($resource !== null && in_array($relation, $this->relations, true)
                && ! AuthorizeApplicationApi::allows($user, $resource, 'index')) {
                EnsureApplicationApiPrincipal::deny($request, 'related_resource', $user);
            }
        }
    }

    // A model can carry another resource without ?include= (a ticket message loads its author): left out unless the token and role may list it.
    protected function hideUnlistableRelations(Request $request, iterable $models): void
    {
        $user = $request->user();
        if (! $user instanceof Admin) {
            return;
        }
        $hidden = array_keys(array_filter(self::INCLUDE_RESOURCES, fn (string $resource) => ! AuthorizeApplicationApi::allows($user, $resource, 'index')));
        if ($hidden !== []) {
            $this->hideRelations($models, $hidden, 3);
        }
    }

    private function hideRelations(iterable $models, array $relations, int $depth): void
    {
        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }
            $model->makeHidden($relations);
            if ($depth > 1) {
                foreach ($model->getRelations() as $related) {
                    $this->hideRelations($related instanceof Model ? [$related] : ($related ?? []), $relations, $depth - 1);
                }
            }
        }
    }
}
