<?php

namespace Tests\Fixtures;

use App\Http\Controllers\Controller;
use App\Models\Admin\Permission;

class PermissionDeclaringController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:'.Permission::MANAGE_STAFF);
    }

    public function index()
    {
        return response()->noContent();
    }
}
