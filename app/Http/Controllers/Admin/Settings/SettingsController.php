<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Http\Controllers\Admin\Settings;

use Illuminate\Http\Request;

class SettingsController
{
    public function index()
    {
        $cards = app('settings')->getCards();

        return view('admin.settings.index', compact('cards'));
    }

    public function show(string $card, string $uuid, Request $request)
    {
        $card = app('settings')->getCards()->firstWhere('uuid', $card);
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', $uuid);
        \View::share('current_card', $card);
        \View::share('current_item', $item);
        if (! $item) {
            abort(404);
        }
        if (! staff_has_permission($item->permission)) {
            abort(403);
        }
        if (is_callable($item->action)) {
            return $item->action();
        }
        if (is_string($item->action)) {
            return redirect()->intended($item->action);
        }
        if (is_array($item->action)) {
            if (count($item->action) != 2 || ! class_exists($item->action[0]) || ! method_exists($item->action[0], $item->action[1])) {
                abort(404);
            }

            return app($item->action[0])->{$item->action[1]}($request);
        }
        abort(404);
    }
}
