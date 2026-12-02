<?php
namespace App\Domain\Identity;

use App\Models\HaulHubUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

final class IdentityTokens
{
    public function __construct(private IdentityMail $mail) {}

    public function issue(string $email, string $purpose): void
    {
        $result = DB::transaction(function () use ($email,$purpose) {
            $user = HaulHubUser::query()->where('email',$email)->lockForUpdate()->first();
            if (!$user || $user->status !== 'active' || ($purpose==='verify_email' && $user->email_verified_at)) return null;
            $existing = DB::table('haulhub_identity_tokens')->where('user_id',$user->id)->where('purpose',$purpose)->first();
            if ($existing && now()->subMinute()->lt(\Illuminate\Support\Carbon::parse($existing->created_at))) return null;
            $token = bin2hex(random_bytes(32));
            DB::table('haulhub_identity_tokens')->updateOrInsert(['user_id'=>$user->id,'purpose'=>$purpose], [
                'token_hash'=>hash('sha256',$token), 'created_at'=>now(), 'expires_at'=>now()->addMinutes(30),
            ]);
            return [$user,$token];
        });
        if ($result) {
            try { $this->mail->deliver($result[0],$purpose,$result[1]); }
            catch (\Throwable $e) { Log::warning('HaulHub identity mail delivery failed', ['purpose'=>$purpose]); }
        }
    }

    public function consume(Request $request, string $email, string $purpose, string $token, ?string $password = null): bool
    {
        return DB::transaction(function () use ($request,$email,$purpose,$token,$password) {
            $user = HaulHubUser::query()->where('email',$email)->lockForUpdate()->first();
            if (!$user || $user->status !== 'active') return false;
            $query = DB::table('haulhub_identity_tokens')->where('user_id',$user->id)->where('purpose',$purpose);
            $record = $query->lockForUpdate()->first();
            if (!$record || now()->gte(\Illuminate\Support\Carbon::parse($record->expires_at)) || !hash_equals($record->token_hash,hash('sha256',$token))) return false;
            if ($purpose==='verify_email') {
                $user->forceFill(['email_verified_at'=>now()])->save();
            } else {
                $user->forceFill(['password_hash'=>Hash::make($password)])->save();
                DB::table('haulhub_sessions')->where('user_id',$user->id)->delete();
            }
            $query->delete();
            IdentityAudit::write($request,$purpose==='verify_email'?'email.verified':'password.reset',$user->id);
            return true;
        });
    }
}
