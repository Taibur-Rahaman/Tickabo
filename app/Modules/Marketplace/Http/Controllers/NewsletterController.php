<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Marketplace\Models\NewsletterSubscription;
use App\Modules\Marketplace\Services\HomepageContent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * OD-046: POST /api/newsletter/subscribe — the home page footer form. Public, rate limited per IP.
 *
 * Stores the email once (unique, lower-case) with subscribed_at. A repeat is an honest success
 * ("already subscribed"), never an error page. Nothing is sent yet: no mail goes out from this table until
 * the owner decides on sending (open item in OD-046). JSON callers get JSON; a plain browser form post (no
 * JavaScript) is sent back to the home page with the outcome in ?newsletter=, so it never lands on raw JSON.
 */
final class NewsletterController
{
    public function subscribe(Request $request): JsonResponse|RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'max:254', 'email:rfc'],
        ]);
        $json = $request->expectsJson() || $request->isJson();

        if ($validator->fails()) {
            return $json
                ? response()->json(['message' => HomepageContent::text('footer.news_invalid'), 'errors' => $validator->errors()], 422)
                : redirect()->to(url('/').'?newsletter=invalid#newsletter');
        }

        $email = strtolower(trim((string) $validator->validated()['email']));
        $created = false;
        if (! NewsletterSubscription::query()->where('email', $email)->exists()) {
            try {
                NewsletterSubscription::query()->create(['email' => $email, 'subscribed_at' => now()]);
                $created = true;
            } catch (UniqueConstraintViolationException) {
                // Two requests raced for the same email: the other one stored it. Same honest answer.
            }
        }

        if (! $json) {
            return redirect()->to(url('/').'?newsletter='.($created ? 'subscribed' : 'already').'#newsletter');
        }

        return $created
            ? response()->json(['status' => 'subscribed', 'message' => HomepageContent::text('footer.news_ok')], 201)
            : response()->json(['status' => 'already_subscribed', 'message' => HomepageContent::text('footer.news_already')], 200);
    }
}
