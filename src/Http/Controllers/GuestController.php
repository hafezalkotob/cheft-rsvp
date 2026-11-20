<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use App\Services\PanelPreview\PreviewContext;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Hafezalkotob\CheftRsvp\Cheft\InvitationsTab;
use Hafezalkotob\CheftRsvp\Cheft\UpgradeOptions;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Services\CompanionDetails;
use Hafezalkotob\CheftRsvp\Services\EventAudience;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class GuestController
{
    private function invitation(string $token): Invitation
    {
        return Invitation::with('event', 'slot', 'checkin', 'guest', 'guest.identityProfile', 'guest.correspondenceProfile', 'guests')
            ->where('token', $token)
            ->firstOrFail();
    }

    private function authorizeOwner(
        Request $request,
        Invitation $invitation
    ): void {
        $user = $request->user();

        abort_unless(
            $user !== null
            && ! $user->trashed()
            && ! $user->isRestricted()
            && (int) $invitation->guest_id === (int) $user->id
            && $invitation->eligible()
            && is_string($user->mobile)
            && hash_equals(
                (string) $invitation->mobile,
                $user->mobile
            ),
            403
        );
    }

    public function show(
        Request $request,
        string $token
    ): View {
        $invitation = $this->invitation($token);

        abort_unless($invitation->eligible(), 404);

        $user = $request->user();

        $verified = $user !== null
            && ! $user->trashed()
            && ! $user->isRestricted()
            && (int) $invitation->guest_id === (int) $user->id
            && is_string($user->mobile)
            && hash_equals(
                (string) $invitation->mobile,
                $user->mobile
            );

        if ($verified && ! app(PreviewContext::class)->active()) {
            $invitation->audits()->firstOrCreate(['action' => 'invitation_opened'], ['actor_id' => $user->id, 'data' => []]);
        }
        $levelAllowed = $verified && ($invitation->response === 'confirmed' || app(EventAudience::class)->allows($invitation->event, (int) $invitation->guest_id));
        $cardOnly = $user === null && $invitation->response === 'confirmed';
        $answered = $invitation->response !== 'pending';
        $step = 1;
        $editing = false;
        $companions = (int) $invitation->companions;
        if ($verified) {
            $query = $request->validate([
                'step' => 'nullable|integer|between:1,3',
                'edit' => 'nullable|in:1',
            ]);
            $editing = $answered && ($request->boolean('edit') || old('_rsvp_wizard') === $invitation->token);
            $step = old('_rsvp_wizard') === $invitation->token ? 3 : (int) ($query['step'] ?? 1);
            $draft = $request->session()->get($this->draftKey($invitation));
            $guestRows = is_array($draft) ? $draft : $invitation->guests->map->only(['first_name', 'last_name', 'phone'])->all();
            $companions = is_array($draft) ? count($draft) : (int) $invitation->companions;
            $hasCompanions = $companions > 0;
            if (old('_guest_form') === $invitation->token) {
                $guestRows = is_array(old('guests')) ? array_slice(array_values(array_filter(old('guests'), 'is_array')), 0, 20) : [];
                $hasCompanions = (string) old('has_companions', '0') === '1';
            }
            if (! $guestRows && $hasCompanions) {
                $guestRows = array_fill(0, min(20, max(1, $companions)), ['first_name' => '', 'last_name' => '', 'phone' => '']);
            }
        }
        $deadline = $invitation->confirmed_at
            ? ($invitation->event->change_deadline ?? $invitation->event->response_deadline)
            : $invitation->event->response_deadline;
        $editable = $verified && $levelAllowed && ! $invitation->checkin && $invitation->event->status === 'published'
            && (! $deadline || $deadline->isFuture())
            && ! ($invitation->response === 'confirmed' && $invitation->slot && now()->gte($invitation->slot->starts_at));

        $canCancel = $verified && $invitation->response === 'confirmed' && ! $invitation->checkin
            && $invitation->event->status === 'published' && (! $deadline || $deadline->isFuture())
            && $invitation->slot && now()->lt($invitation->slot->ends_at);
        $cancelUntil = $canCancel ? ($deadline && $deadline->lt($invitation->slot->ends_at) ? $deadline : $invitation->slot->ends_at) : null;
        $editing = $editing && $editable;

        return view('cheft-rsvp::guest.show', [
            'invitation' => $invitation,
            'cardOnly' => $cardOnly,
            'upgradeParameters' => $verified ? app(UpgradeOptions::class)->forEvent($invitation->event, $user) : null,
            'verified' => $verified, 'levelAllowed' => $levelAllowed,
            'answered' => $answered, 'editing' => $editing, 'step' => $step, 'companions' => $companions, 'editable' => $editable, 'canCancel' => $canCancel, 'cancelUntil' => $cancelUntil,
            'guestRows' => $guestRows ?? [], 'hasCompanions' => $hasCompanions ?? false,
            'slots' => $verified
                ? $invitation->event->slots()
                    ->where('enabled', true)
                    ->forGuest((int) $invitation->guest_id)
                    ->where('starts_at', '>', now())
                    ->get()
                : collect(),
        ]);
    }

    private function draftKey(Invitation $invitation): string
    {
        return 'rsvp.guests.'.$invitation->guest_id.'.'.$invitation->id;
    }

    public function companions(Request $request, string $token, CompanionDetails $details): RedirectResponse
    {
        $invitation = $this->invitation($token);
        $this->authorizeOwner($request, $invitation);
        app(Reservations::class)->assertEditable($invitation, $invitation->event);
        try {
            $rows = $details->validate($request->all(), (int) $invitation->event->max_companions);
        } catch (ValidationException $exception) {
            $exception->redirectTo(route('rsvp.guest.show', array_filter([$token, 'step' => 2, 'edit' => $invitation->response !== 'pending' ? 1 : null], fn ($value) => $value !== null)));
            throw $exception;
        }
        $request->session()->put($this->draftKey($invitation), $rows);

        return redirect()->route('rsvp.guest.show', array_filter([$token, 'step' => 3, 'edit' => $invitation->response !== 'pending' ? 1 : null], fn ($v) => $v !== null));
    }

    public function reserve(
        Request $request,
        string $token,
        Reservations $service
    ): RedirectResponse {
        $invitation = $this->invitation($token);

        $this->authorizeOwner($request, $invitation);

        $data = $request->validate([
            'slot_id' => 'required|integer',
            'companions' => 'required|integer|min:0|max:20',
        ]);

        $rows = app(CompanionDetails::class)->validate($request->all(), (int) $invitation->event->max_companions);
        if (count($rows) !== (int) $data['companions']) {
            throw ValidationException::withMessages(['guests' => __('cheft-rsvp::ui.companion_details_required')]);
        }

        $service->reserve(
            $invitation,
            (int) $data['slot_id'],
            count($rows),
            $rows
        );

        $request->session()->forget($this->draftKey($invitation));

        return redirect()
            ->route('rsvp.guest.show', $token)
            ->with('status', __('cheft-rsvp::ui.reserved'));
    }

    public function cancel(
        Request $request,
        string $token,
        Reservations $service
    ): RedirectResponse {
        $invitation = $this->invitation($token);

        $this->authorizeOwner($request, $invitation);

        $service->cancel(
            $invitation,
            $request->boolean('decline')
        );

        $request->session()->forget($this->draftKey($invitation));

        return redirect()
            ->route('rsvp.guest.show', $token)
            ->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function qr(
        Request $request,
        string $token
    ): Response {
        $invitation = $this->invitation($token);

        if ($request->user() === null) {
            abort_unless($invitation->eligible(), 403);
        } else {
            $this->authorizeOwner($request, $invitation);
        }

        abort_unless($invitation->response === 'confirmed', 403);

        $qr = new QrCode(
            data: 'CHEFT-RSVP:'.$invitation->card_token,
            size: 280,
            margin: 12
        );

        $result = (new SvgWriter)->write($qr);

        return response($result->getString(), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function mine(Request $request): View
    {
        abort_unless($request->user()->can('profile.access'), 403);

        return view('cheft-rsvp::guest.invitations', [
            'sectionData' => app(InvitationsTab::class)->data($request->user(), $request->user()),
        ]);
    }

    public function open(
        Request $request,
        Invitation $invitation
    ): RedirectResponse {
        $this->authorizeOwner($request, $invitation);

        return redirect()->route(
            'rsvp.guest.show',
            $invitation->token
        );
    }

    public function login(
        Request $request,
        string $token
    ): RedirectResponse {
        $invitation = $this->invitation($token);

        abort_unless($invitation->eligible(), 404);

        if ($request->user() !== null) {
            return redirect()->route('rsvp.guest.show', $token);
        }

        $request->session()->put(
            'url.intended',
            route('rsvp.guest.show', $token)
        );

        return redirect()->route('login');
    }
}
