<?php
namespace App\Domain\Notifications;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Log};
use Illuminate\Support\Str;

final class NotificationWorker {
    public function __construct(private NotificationAudience $audience,private NotificationMail $mail) {}
    private function sandbox(): void {
        if(!app()->environment('local','testing')) throw new \RuntimeException('DEV14 processing is restricted to local/testing.');
    }
    private function delay(int $attempt): int { return min(3600,60*(2**max(0,$attempt-1))); }
    private function optedIn(string $user,?string $before=null): bool {
        $q=DB::table('haulhub.notification_preferences')->where('user_id',$user)->where('email_enabled',true);
        if($before) $q->where('updated_at','<=',$before);
        return $q->exists();
    }
    private function event(): ?string {
        return DB::transaction(function(){
            $e=DB::table('haulhub.outbox_events')->whereNull('processed_at')->whereNull('failed_at')->whereRaw('available_at <= clock_timestamp()')->orderBy('available_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if(!$e) return null;
            $attempt=(int)$e->attempts+1;
            try {
                // Nested transaction rolls back partial notifications before scheduling a retry.
                $result=DB::transaction(function()use($e){
                    $resolved=$this->audience->resolve($e);
                    if($resolved===null) return 'unsupported';
                    foreach($resolved['scopes'] as $scope) foreach($this->audience->recipients($scope,$e) as $u) {
                        $id=(string)Str::uuid();
                        $values=array_diff_key($scope,array_flip(['only_user','except_user']));
                        $inserted=DB::table('haulhub.notifications')->insertOrIgnore($values+['id'=>$id,'event_id'=>$e->id,'recipient_user_id'=>$u->id,'subject'=>$resolved['subject'],'body'=>$resolved['body']]);
                        if($inserted && $this->optedIn($u->id,$e->created_at) && DB::table('haulhub.visible_notifications')->where('id',$id)->exists()) {
                            DB::table('haulhub.notification_deliveries')->insertOrIgnore(['notification_id'=>$id]);
                        }
                    }
                    return 'processed';
                });
                if($result==='unsupported') {
                    DB::table('haulhub.outbox_events')->where('id',$e->id)->update(['attempts'=>$attempt,'failed_at'=>now(),'last_error'=>'unsupported_event']);
                    Log::warning('HaulHub notification event unsupported',['event_id'=>$e->id]); return 'failed';
                }
                DB::table('haulhub.outbox_events')->where('id',$e->id)->update(['attempts'=>$attempt,'processed_at'=>now(),'last_error'=>null]); return 'processed';
            } catch(\Throwable $ignored) {
                $failed=$attempt>=5;
                DB::table('haulhub.outbox_events')->where('id',$e->id)->update(['attempts'=>$attempt,'available_at'=>now()->addSeconds($this->delay($attempt)),'failed_at'=>$failed?now():null,'last_error'=>'processing_failed']);
                Log::warning('HaulHub notification processing failed',['event_id'=>$e->id,'attempt'=>$attempt,'terminal'=>$failed]);
                return $failed?'failed':'retry';
            }
        },3);
    }
    private function email(): ?string {
        // Log/array transport is a local side effect, not a financial or business transaction.
        return DB::transaction(function(){
            $d=DB::table('haulhub.notification_deliveries')->where('status','pending')->whereRaw('available_at <= clock_timestamp()')->orderBy('available_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if(!$d) return null;
            $attempt=(int)$d->attempts+1;
            $n=DB::table('haulhub.visible_notifications')->where('id',$d->notification_id)->first();
            $u=$n?HaulHubUser::find($n->recipient_user_id):null;
            if(!$u || !$this->optedIn($u->id,DB::table('haulhub.outbox_events')->where('id',$n->event_id)->value('created_at'))) {
                DB::table('haulhub.notification_deliveries')->where('id',$d->id)->update(['status'=>'skipped','completed_at'=>now(),'last_error'=>null]); return 'skipped';
            }
            try { $this->mail->send($u); }
            catch(\Throwable $ignored) {
                $failed=$attempt>=5;
                DB::table('haulhub.notification_deliveries')->where('id',$d->id)->update(['status'=>$failed?'failed':'pending','attempts'=>$attempt,'available_at'=>now()->addSeconds($this->delay($attempt)),'completed_at'=>$failed?now():null,'last_error'=>'mail_failed']);
                Log::warning('HaulHub notification mail failed',['delivery_id'=>$d->id,'attempt'=>$attempt,'terminal'=>$failed]); return $failed?'failed':'retry';
            }
            DB::table('haulhub.notification_deliveries')->where('id',$d->id)->update(['status'=>'logged','attempts'=>$attempt,'completed_at'=>now(),'last_error'=>null]); return 'logged';
        });
    }
    public function run(int $limit=25,bool $sendEmail=true): array {
        $this->sandbox(); $limit=max(1,min(100,$limit));
        $result=['processed'=>0,'logged'=>0,'skipped'=>0,'retry'=>0,'failed'=>0];
        for($i=0;$i<$limit;$i++){ $r=$this->event(); if($r===null) break; $result[$r]++; }
        if($sendEmail) for($i=0;$i<$limit;$i++){ $r=$this->email(); if($r===null) break; $result[$r]++; }
        return $result;
    }
    public function health(): array {
        return ['events_pending'=>DB::table('haulhub.outbox_events')->whereNull('processed_at')->whereNull('failed_at')->count(),
            'events_failed'=>DB::table('haulhub.outbox_events')->whereNotNull('failed_at')->count(),
            'emails_pending'=>DB::table('haulhub.notification_deliveries')->where('status','pending')->count(),
            'emails_failed'=>DB::table('haulhub.notification_deliveries')->where('status','failed')->count(),
            'emails_logged'=>DB::table('haulhub.notification_deliveries')->where('status','logged')->count()];
    }
}
