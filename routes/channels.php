<?php

use App\Services\Support\SupportAccess;
use App\Services\Support\SupportActor;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Auth endpoint: POST /api/broadcasting/auth (Sanctum bearer token, store or
| admin/staff/customer). The caller's role comes from the token, exactly like
| the support API - a ticket you cannot open over the API, you cannot listen to.
|
| This file runs on every request and Broadcast::channel() builds the
| broadcaster (Pusher client). Wrapped so a missing package / bad .env can
| only disable live chat - it must never take the whole API down.
|
*/

try {
    // Public conversation of one ticket: requester (store / customer) + staff who can see it.
    Broadcast::channel('support.ticket.{ticketId}', function ($user, $ticketId) {
        try {
            SupportAccess::find(SupportActor::from(request()), (int) $ticketId);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    });

    // Internal notes of one ticket: admin / staff only, never the requester.
    Broadcast::channel('support.ticket.{ticketId}.internal', function ($user, $ticketId) {
        try {
            $actor = SupportActor::from(request());
            if (!$actor->isInternal()) return false;
            SupportAccess::find($actor, (int) $ticketId);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    });
} catch (\Throwable $e) {
    Log::warning('broadcast channels not registered (live chat off): ' . $e->getMessage());
}
