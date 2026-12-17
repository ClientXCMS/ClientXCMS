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
use App\Models\Admin\Admin;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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

        return QueryBuilder::for($this->model)
            ->allowedFilters($this->filters)
            ->allowedSorts($this->sorts)
            ->allowedIncludes($this->relations)
            ->paginate($this->boundedPageSize($request, $this->perPage))
            ->appends(request()->query());
    }

    protected function queryShow($id): LengthAwarePaginator
    {
        $this->authorizeIncludes(request());

        return QueryBuilder::for($this->model)
            ->allowedFilters($this->filters)
            ->allowedSorts($this->sorts)
            ->allowedIncludes($this->relations)
            ->where('id', $id)
            ->paginate($this->boundedPageSize(request(), $this->perPage))
            ->appends(request()->query());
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
                abort(403);
            }
        }
    }
}
