<?php

namespace App\Support;

/**
 * OTP sign-in needs a real SMS provider. The `log` driver (codes written to the log) only works in
 * local/testing, so in production without a provider OTP is switched off: the UI hides it and the API
 * refuses it with a clear message. The SmsGateway contract stays for a future provider.
 */
final class Otp
{
    public static function available(): bool
    {
        if (config('otp.sms_driver') !== 'log') {
            return true;
        }

        return app()->environment(['local', 'testing']) && ! config('otp.disabled', false);
    }

    public const DISABLED_MESSAGE = 'Sign-in with a mobile code is not available on this deployment. Use email and password.';
}
