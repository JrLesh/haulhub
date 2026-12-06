<?php
namespace App\Domain\Notifications;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\Mail;

// Explicitly no real mail transport in DEV14. Log/array mail is not delivery confirmation.
class NotificationMail {
    public function send(HaulHubUser $user): void {
        if(!app()->environment('local','testing')) throw new \RuntimeException('Development notifications only.');
        $mailer=app()->environment('testing')?'array':'log';
        if(config('mail.mailers.'.$mailer.'.transport')!==$mailer) throw new \RuntimeException('Unsafe notification mail transport.');
        Mail::mailer($mailer)->raw('You have a new HaulHub update. Sign in to your authorised workspace to review it.',fn($m)=>$m->to($user->email)->subject('HaulHub notification'));
    }
}
