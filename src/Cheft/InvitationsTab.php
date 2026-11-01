<?php

namespace Hafezalkotob\CheftRsvp\Cheft;

use App\Contracts\UserProfileTab;
use App\Models\User;
use Hafezalkotob\CheftRsvp\Models\Invitation;

final class InvitationsTab implements UserProfileTab
{
    public function canView(User $actor, User $subject): bool
    {
        return $actor->is($subject) && ! $actor->trashed() && ! $actor->isRestricted()
            && $actor->can('profile.access');
    }

    public function canUpdate(User $actor, User $subject): bool
    {
        return false;
    }

    public function label(): string
    {
        return 'cheft-rsvp::ui.my_invitations';
    }

    public function view(): string
    {
        return 'cheft-rsvp::guest.mine';
    }

    public function data(User $actor, User $subject): array
    {
        abort_unless($this->canView($actor, $subject), 403);

        return ['invitations' => Invitation::with(['event', 'slot', 'checkin'])
            ->where('guest_id', $subject->id)->latest()->paginate(20)->withQueryString()];
    }
}
