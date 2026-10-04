<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SettingsController
{
    public function update(Request $r): RedirectResponse
    {
        $d = $r->validate(['roles' => 'sometimes|array', 'roles.*' => 'integer|distinct|exists:roles,id']);
        DB::transaction(function () use ($d) {
            $permission = Permission::firstOrCreate(['name' => 'rsvp.checkin'], ['group' => 'rsvp']);
            foreach (Role::query()->orderBy('id')->lockForUpdate()->get() as $role) {
                if ($role->isSuperAdmin()) {
                    continue;
                }
                if (in_array($role->id, $d['roles'] ?? [])) {
                    $role->permissions()->syncWithoutDetaching([$permission->id]);
                } else {
                    $role->permissions()->detach($permission->id);
                }
            }
        });

        return back()->with('status', __('cheft-rsvp::ui.saved'));
    }
}
