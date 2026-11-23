<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class EmailVerificationService
{
    public function sendCode(User $user): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->forceFill([
            'verification_code' => Hash::make($code),
            'verification_expires_at' => now()->addMinutes(10),
        ])->save();

        Mail::raw(
            "Your Threefold verification code is: {$code}\n\nIt expires in 10 minutes. If you did not request this, you can ignore this email.",
            function ($message) use ($user) {
                $message->to($user->email)->subject('Your Threefold verification code');
            }
        );
    }
}
