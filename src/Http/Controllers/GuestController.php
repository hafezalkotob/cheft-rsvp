<?php

namespace Hafezalkotob\CheftRsvp\Http\Controllers;

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Hafezalkotob\CheftRsvp\Models\Invitation;
use Hafezalkotob\CheftRsvp\Services\Reservations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

final class GuestController
{
    private function invitation(string $token): Invitation
    {
        return Invitation::with('event', 'slot', 'checkin', 'user')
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
            && (int) $invitation->user_id === (int) $user->id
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
            && (int) $invitation->user_id === (int) $user->id
            && is_string($user->mobile)
            && hash_equals(
                (string) $invitation->mobile,
                $user->mobile
            );

        return view('cheft-rsvp::guest.show', [
            'invitation' => $invitation,
            'verified' => $verified,
            'slots' => $verified
                ? $invitation->event->slots()
                    ->where('enabled', true)
                    ->where('starts_at', '>', now())
                    ->get()
                : collect(),
        ]);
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

        $service->reserve(
            $invitation,
            (int) $data['slot_id'],
            (int) $data['companions']
        );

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

        return redirect()
            ->route('rsvp.guest.show', $token)
            ->with('status', __('cheft-rsvp::ui.saved'));
    }

    public function qr(
        Request $request,
        string $token
    ): Response {
        $invitation = $this->invitation($token);

        $this->authorizeOwner($request, $invitation);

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
        return view('cheft-rsvp::guest.mine', [
            'invitations' => Invitation::with(
                'event',
                'slot',
                'checkin'
            )
                ->where('user_id', $request->user()->id)
                ->latest()
                ->paginate(20),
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