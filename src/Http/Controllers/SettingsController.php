<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Support\AccountNumbers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class SettingsController
{
    public function update(Request $r): RedirectResponse
    {
        if (is_string($r->input('reception_staff_code'))) {
            $r->merge(['reception_staff_code' => AccountNumbers::digits($r->input('reception_staff_code'))]);
        }
        $d = $r->validate([
            'roles_present' => 'sometimes|accepted', 'roles' => 'sometimes|array', 'roles.*' => 'integer|distinct|exists:roles,id',
            'reception_users_present' => 'prohibited', 'reception_user_ids' => 'prohibited',
            'reception_staff_code' => 'nullable|digits:6',
            'allow_staff_code' => 'sometimes|boolean', 'allow_without_rsvp' => 'sometimes|boolean',
            'enforce_reception_window' => 'sometimes|boolean', 'enforce_reception_companion_limit' => 'sometimes|boolean',
        ]);
        DB::transaction(function () use ($d): void {
            foreach (['enforce_reception_window', 'enforce_reception_companion_limit', 'allow_staff_code', 'allow_without_rsvp'] as $key) {
                if (array_key_exists($key, $d)) {
                    Setting::updateOrCreate(['group' => 'rsvp', 'key' => $key], ['value' => $d[$key] ? '1' : '0']);
                }
            }
            if (filled($d['reception_staff_code'] ?? null)) {
                Setting::updateOrCreate(['group' => 'rsvp', 'key' => 'reception_staff_code_hash'], ['value' => Hash::make($d['reception_staff_code'])]);
            }
            if (isset($d['roles_present']) || array_key_exists('roles', $d)) {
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
            }
        });

        return back()->with('status', __('cheft-rsvp::ui.saved'));
    }
}
