<?php
namespace App\Domain\Identity;

use App\Models\HaulHubUser;
use Illuminate\Support\Facades\Mail;

class IdentityMail
{
    public function deliver(HaulHubUser $user, string $purpose, string $token): void
    {
        if (!app()->environment('local','testing') && in_array(config('mail.default'), ['log','array'], true)) {
            throw new \RuntimeException('A private mail transport must be configured.');
        }
        $subject = $purpose === 'verify_email' ? 'Verify your HaulHub email' : 'Reset your HaulHub password';
        Mail::raw("Your one-time HaulHub code is:\n\n{$token}\n\nIt expires in 30 minutes. If you did not request this, ignore this message.",
            fn ($message) => $message->to($user->email)->subject($subject));
    }
}
