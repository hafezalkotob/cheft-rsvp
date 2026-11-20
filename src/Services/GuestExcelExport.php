<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Models\User;
use App\Services\Accounts\UserExcelExport;
use App\Support\MobileNumber;
use App\Support\XlsxDownload;
use Generator;
use Hafezalkotob\CheftRsvp\Models\Event;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class GuestExcelExport
{
    public function __construct(private GuestDirectory $directory, private UserExcelExport $accounts, private XlsxDownload $xlsx) {}

    public function download(User $actor, Event $event, array $filters): StreamedResponse
    {
        return $this->xlsx->response('event-'.$event->id.'-guests-'.now()->format('Y-m-d-His').'.xlsx',
            $this->accounts->headers(), $this->rows($actor, $event, $filters), app()->getLocale() === 'fa_IR');
    }

    private function rows(User $actor, Event $event, array $filters): Generator
    {
        $query = $this->directory->query($event, $filters)->withoutEagerLoads()
            ->select(['rsvp_invitations.id', 'rsvp_invitations.guest_id', 'rsvp_invitations.mobile'])
            ->with(['guest.identityProfile:id,user_id,storage_format,first_name,last_name', 'guest.correspondenceProfile',
                'guest.clubMembership.level', 'guest.activePaidClubMemberships.level']);
        $lastId = 0;
        do {
            $invitations = (clone $query)->where('rsvp_invitations.id', '>', $lastId)
                ->orderBy('rsvp_invitations.id')->limit(500)->get();
            $users = $invitations->pluck('guest')->filter()->unique('id');
            $values = $this->accounts->values($users, $actor);
            foreach ($invitations as $invitation) {
                $row = $values->get($invitation->guest_id, ['', '', '', '', '']);
                // Export the event's invited number, including historical/account-less invitations.
                $row[0] = MobileNumber::display($invitation->mobile, '');
                yield $row;
                $lastId = $invitation->id;
            }
        } while ($invitations->count() === 500);
    }
}
