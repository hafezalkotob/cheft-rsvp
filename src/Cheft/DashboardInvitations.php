<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Contracts\DashboardWidget;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

final class DashboardInvitations implements DashboardWidget
{
    public function __construct(private readonly InvitationsTab $tab) {}

    public function view(): string
    {
        return 'cheft-rsvp::guest.dashboard-invitations';
    }

    public function data(User $user): ?array
    {
        if (! $this->tab->canView($user, $user) || ! Schema::hasTable('rsvp_invitations')) {
            return null;
        }

        $invitations = $this->tab->query($user, $user)->with('event')
            ->latest()->latest('id')->limit(6)->get();

        return $invitations->isEmpty() ? null : ['invitations' => $invitations];
    }
}
