<?php

namespace App\Domain\Maty;

use App\Domain\Farm\StatuePrice;
use App\Engines\Vision\VisionDescriber;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Http\Request;

/**
 * The orders Maty goes along with in round 1 (docs/AN.md §30.3): the unpaid order of a pet statue, seen by its customer.
 * Every other order (another tool, a paid one, somebody else's) has no Maty.
 */
final class MatyOrder
{
    /** An order nobody has paid yet: its choices are open, its price is being counted or is known, or its preparation failed. */
    public const UNPAID = [FarmOrder::STATUS_AWAITING_CHOICES, FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_SLICED, FarmOrder::STATUS_FAILED];

    /** An unpaid order of a statue of a pet made from a photo. */
    public static function fits(FarmOrder $order): bool
    {
        return in_array($order->status, self::UNPAID, true) && $order->paid_at === null
            && app(StatuePrice::class)->kindOf($order->modelFile) === 'pet';
    }

    /**
     * The one word about the pet's coat the photo check left with the figurine (VisionDescriber::COATS), for the advice on
     * colours; null when the check said nothing. A figurine coloured in the paint tool leads back to the one it was made from.
     */
    public static function coat(FarmOrder $order): ?string
    {
        $coat = self::statue($order)?->description['coat'] ?? null;

        return in_array($coat, VisionDescriber::COATS, true) ? $coat : null;
    }

    /**
     * The address of the statue's own page with this very statue on it (the link of a statue made from a photo,
     * ?generation=…): what the order's page cannot change (the name, the base, the size, the look) is changed there
     * (Roman, 12 Dec 2026: a visitor who forgot the name got a long explanation instead of the way back).
     */
    public static function statueUrl(FarmOrder $order): ?string
    {
        $statue = self::statue($order);

        return $statue ? route('tools.pet', ['generation' => $statue->token]) : null;
    }

    /** The making of the statue this order prints; a statue coloured in the paint tool leads back to the one it was made from. */
    private static function statue(FarmOrder $order): ?GenerationRequest
    {
        $file = $order->modelFile;
        for ($hops = 0; $file && $hops < 5; $hops++) {
            if ($file->origin === 'generated' && $file->origin_ref) {
                return GenerationRequest::where('token', $file->origin_ref)->first();
            }
            if ($file->origin !== 'paint' || ! $file->origin_ref) {
                return null;
            }
            $file = ModelFile::where('uuid', $file->origin_ref)->first();
        }

        return null;
    }

    /**
     * The order of this token when Maty goes along with it and it is this visitor's: his account's, his browser's, or one
     * he opened by the link of the confirmation mail in this visit (the same three ways the order's page lets him in).
     */
    public static function of(Request $request, mixed $token): ?FarmOrder
    {
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{8,64}$/', $token)) {
            return null;
        }
        $order = FarmOrder::where('token', $token)->first();
        if (! $order || ! self::fits($order)) {
            return null;
        }
        $user = $request->user();
        $session = $request->attributes->get('anon_session');
        $seen = (array) ($request->hasSession() ? $request->session()->get('farm.orders', []) : []);
        $mine = ($user && ($order->user_id === $user->id || $user->isAdmin()))
            || ($order->anonymous_session_id !== null && $session instanceof AnonymousSession && $session->exists && $session->id === $order->anonymous_session_id)
            || in_array($order->token, $seen, true);

        return $mine ? $order : null;
    }
}
