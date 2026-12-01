<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\FailedPasswordResetLinkRequestResponse as FortifyFailedResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

/**
 * EA-5 (S-13): a password-reset request for an address that has no account must look the same as one that has. Fortify answers an
 * unknown address with an error ("we can't find a user"), which lets anyone ask the form which addresses are registered. An unknown
 * address now gets the success message; every other refusal (a throttled request, say) is shown as before.
 */
class UniformPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct(private readonly string $status) {}

    public function toResponse($request)
    {
        if ($this->status === Password::INVALID_USER) {
            return (new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT))->toResponse($request);
        }

        return (new FortifyFailedResponse($this->status))->toResponse($request);
    }
}
