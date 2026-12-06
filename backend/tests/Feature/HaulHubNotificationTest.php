<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;
use App\Domain\Notifications\{NotificationWorker,NotificationAudience,NotificationMail};
use App\Jobs\ProcessHaulHubNotifications;
use Illuminate\Support\Facades\Queue;

final class HaulHubNotificationTest extends TestCase
{
    private bool $transactionStarted=false;
    private array $files=[];
    private array $pods=[];
    protected function setUp(): void {
        parent::setUp();
        if(config('database.default')!=='pgsql' || DB::connection()->getDatabaseName()!=='haulhub_test' || DB::selectOne('SELECT current_database() AS name')->name!=='haulhub_test') throw new \RuntimeException('Use isolated PostgreSQL haulhub_test only.');
        config(['session.driver'=>'array','cache.default'=>'array','mail.default'=>'array','mail.mailers.array.transport'=>'array']);
        DB::beginTransaction(); $this->transactionStarted=true;
        // Do not process unrelated fixtures or pre-existing test records. Roll back at teardown.
        DB::table('haulhub.outbox_events')->whereNull('processed_at')->whereNull('failed_at')->update(['available_at'=>now()->addYears(2)]);
        DB::table('haulhub.notification_deliveries')->where('status','pending')->update(['available_at'=>now()->addYears(2)]);
    }
    protected function tearDown(): void { try { if($this->transactionStarted) DB::rollBack(); foreach($this->pods as $key) app(\App\Domain\Shipments\ShipmentService::class)->disk()->delete($key); foreach($this->files as $key) app(\App\Domain\Organisations\OrganisationService::class)->disk()->delete($key); } finally { $this->travelBack(); parent::tearDown(); } }
    private function user(): HaulHubUser {
        $u=HaulHubUser::create(['email'=>Str::uuid().'@example.test','full_name'=>'Synthetic','password_hash'=>Hash::make('ExamplePassword123!')]);
        $u->forceFill(['email_verified_at'=>now()])->save(); return $u->fresh();
    }
    private function login(HaulHubUser $u): void { $this->actingAs($u,'web')->withSession(['haulhub_password_fingerprint'=>hash('sha256',$u->password_hash)]); }
    private function org(HaulHubUser $u,string $kind='shipper',?string $role=null): string {
        $o=(string)Str::uuid(); $m=(string)Str::uuid();
        DB::table('haulhub.organisations')->insert(['id'=>$o,'name'=>'Synthetic company','kind'=>$kind]);
        DB::table('haulhub.memberships')->insert(['id'=>$m,'user_id'=>$u->id,'org_id'=>$o]);
        DB::table('haulhub.membership_roles')->insert(['membership_id'=>$m,'role_id'=>DB::table('haulhub.roles')->where('code',$role??($kind==='carrier'?'transporter':$kind))->value('id')]); return $o;
    }
    private function approve(string $org,HaulHubUser $reviewer): void {
        DB::table('haulhub.verification_records')->insert(['org_id'=>$org,'status'=>'approved','reviewed_by'=>$reviewer->id,'reviewed_at'=>now()->subMinute(),'reason'=>'Synthetic approval','expires_at'=>now()->addDays(10)]);
    }
    private function at(int $hours): string { return now()->addHours($hours)->format('Y-m-d\TH:i:sP'); }
    private function payload(): array {
        return ['cargo_description'=>'Private cargo notes','cargo_category'=>'General freight','equipment_type'=>'Flatbed','weight_kg'=>1000,
            'pickup'=>['region'=>'Gauteng','city'=>'Midrand','address'=>'Synthetic pickup secret','contact_name'=>'Synthetic private contact','contact_phone'=>'0000000000','instructions'=>'Private instructions','window_start'=>$this->at(48),'window_end'=>$this->at(50)],
            'delivery'=>['region'=>'Limpopo','city'=>'Polokwane','address'=>'Synthetic delivery secret','window_start'=>$this->at(72),'window_end'=>$this->at(74)]];
    }
    private function path(string $org): string { return '/api/v1/organisations/'.$org; }
    private function draft(string $o,?array $d=null): string { return $this->postJson($this->path($o).'/loads',$d??$this->payload(),['Idempotency-Key'=>(string)Str::uuid()])->assertCreated()->json('data.load_id'); }
    private function publish(string $o,string $id,int $version=1): void { $this->postJson($this->path($o)."/loads/$id/publish",['version'=>$version,'expires_at'=>$this->at(24)])->assertOk()->assertJsonPath('data.status','published'); }
    private function setupMarket(): array {
        $shipper=$this->user(); $this->login($shipper); $s=$this->org($shipper); $load=$this->draft($s); $this->publish($s,$load);
        $carrier=$this->user(); $c=$this->org($carrier,'carrier'); $this->approve($c,$shipper);
        return [$shipper,$s,$load,$carrier,$c];
    }
    private function quotes(string $org,string $load): string { return $this->path($org)."/loads/$load/quotations"; }
    private function offer(string $amount='1000.10'): array { return ['freight_amount'=>$amount,'terms'=>'Synthetic general freight terms','expires_at'=>$this->at(12)]; }
    private function submit(string $org,string $load,array $data=[]): string {
        return $this->postJson($this->quotes($org,$load),$data?:$this->offer())->assertCreated()->json('data.bid_id');
    }
    private function award(string $org,string $load,string $bid): string { return $this->quotes($org,$load)."/$bid/accept"; }
    private function accept(string $org,string $load,string $bid,?string $key=null,array $data=[]): \Illuminate\Testing\TestResponse {
        return $this->postJson($this->award($org,$load,$bid),$data+['revision'=>1,'load_version'=>2],['Idempotency-Key'=>$key??(string)Str::uuid()]);
    }
    private function ready(): array {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $bid=$this->submit($co,$load); $this->login($s); return [$s,$so,$load,$c,$co,$bid];
    }
    private function member(HaulHubUser $u,string $org,string $role): void {
        $m=(string)Str::uuid(); DB::table('haulhub.memberships')->insert(['id'=>$m,'org_id'=>$org,'user_id'=>$u->id]);
        DB::table('haulhub.membership_roles')->insert(['membership_id'=>$m,'role_id'=>DB::table('haulhub.roles')->where('code',$role)->value('id')]);
    }
    private function admin(): HaulHubUser { $u=$this->user(); $this->org($u,'platform','administrator'); return $u; }
    private function doc(string $org,HaulHubUser $u,bool $clean=true): string {
        $id=(string)Str::uuid(); $key='synthetic/'.$id.'.pdf'; $content='%PDF-1.4 synthetic test only';
        app(\App\Domain\Organisations\OrganisationService::class)->disk()->put($key,$content); $this->files[]=$key;
        DB::table('haulhub.documents')->insert(['id'=>$id,'owner_org_id'=>$org,'uploaded_by'=>$u->id,'storage_key'=>$key,'mime_type'=>'application/pdf','size_bytes'=>strlen($content),'sha256'=>hash('sha256',$content),'scan_state'=>$clean?'clean':'quarantined','scanned_at'=>$clean?now():null]); return $id;
    }
    private function assets(string $org,HaulHubUser $carrier,?HaulHubUser $driver=null,string $reg='TEST123'): array {
        $driver??=$this->user(); $this->member($driver,$org,'driver'); $this->login($carrier);
        $v=$this->postJson($this->path($org).'/fleet/vehicle',['registration_no'=>$reg,'equipment_type'=>'Flatbed','capacity_kg'=>2000])->assertCreated()->json('data.id');
        $d=$this->postJson($this->path($org).'/fleet/driver',['user_id'=>$driver->id])->assertCreated()->json('data.id'); return [$v,$d,$driver];
    }
    private function seedCredentials(string $org,HaulHubUser $carrier,string $v,string $d,?string $expiry=null): void {
        $admin=$this->admin(); $doc=$this->doc($org,$carrier);
        foreach(['vehicle'=>[$v,['registration','roadworthiness']],'driver'=>[$d,['licence','professional_permit']]] as $kind=>[$id,$kinds]) {
            DB::table('haulhub.'.$kind.'s')->where('id',$id)->update(['status'=>'approved']);
            foreach($kinds as $k) DB::table('haulhub.'.$kind.'_credentials')->insert([$kind.'_id'=>$id,'carrier_org_id'=>$org,'document_id'=>$doc,'kind'=>$k,'status'=>'approved','expires_at'=>$expiry??$this->at(240),'reviewed_by'=>$admin->id,'reviewed_at'=>now()->subMinute()]);
        }
    }
    private function booked(): array {
        [$s,$so,$load,$c,$co,$bid]=$this->ready(); $b=$this->accept($so,$load,$bid)->assertCreated()->json('data'); return [$s,$so,$load,$c,$co,$b];
    }
    private function another(HaulHubUser $s,string $so,HaulHubUser $c,string $co): array {
        $this->login($s); $load=$this->draft($so); $this->publish($so,$load); $this->login($c); $bid=$this->submit($co,$load); $this->login($s); return $this->accept($so,$load,$bid)->assertCreated()->json('data');
    }
    private function assignment(string $org,string $shipment,string $v,string $d,array $data=[]): \Illuminate\Testing\TestResponse {
        return $this->postJson($this->path($org)."/dispatch/shipments/$shipment/assign",$data+['vehicle_id'=>$v,'driver_id'=>$d,'version'=>1,'reserved_from'=>$this->at(47),'reserved_until'=>$this->at(75)]);
    }
    private function assigned(): array {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d,$driver]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d); $this->login($c);
        $aid=$this->assignment($co,$b['shipment_id'],$v,$d)->assertCreated()->json('data.assignment_id');
        $this->travel(48)->hours(); $this->login($driver);
        return [$s,$so,$c,$co,$b['shipment_id'],$driver,$aid,$v,$d];
    }
    private function ship(string $org,string $id): string { return $this->path($org).'/shipments/'.$id; }
    private function ops(string $org,string $id): string { return '/api/v1/admin/organisations/'.$org.'/shipments/'.$id; }
    private function progress(string $org,string $id,string $event,int $version,?string $key=null): \Illuminate\Testing\TestResponse {
        return $this->postJson($this->ship($org,$id).'/events',['event'=>$event,'version'=>$version,'client_event_id'=>$key??(string)Str::uuid()]);
    }
    private function arrived(): array {
        $a=$this->assigned(); $this->progress($a[3],$a[4],'collected',2)->assertOk(); $this->progress($a[3],$a[4],'in_transit',3)->assertOk(); $this->progress($a[3],$a[4],'arrived',4)->assertOk(); return $a;
    }
    private function uploadPod(string $org,string $id,int $version): string {
        $response=$this->post($this->ship($org,$id).'/pod',['version'=>$version,'document'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('pod.pdf',"%PDF-1.4\nSynthetic test only\n%%EOF\n")],['Accept'=>'application/json'])->assertCreated()->assertJsonPath('data.scan_state','quarantined');
        $pid=$response->json('data.pod_id'); $this->pods[]=DB::table('haulhub.pod_versions as p')->join('haulhub.documents as d','d.id','=','p.document_id')->where('p.id',$pid)->value('d.storage_key'); return $pid;
    }
    private function scanPod(string $org,string $id,string $pod,string $result='clean'): void { $this->postJson($this->ops($org,$id)."/pod/$pod/scan",['result'=>$result,'reason'=>'Synthetic external scan fixture'])->assertOk(); }
    private function decide(string $org,string $id,string $pod,int $version,string $decision='accepted'): \Illuminate\Testing\TestResponse { return $this->postJson($this->ship($org,$id)."/pod/$pod/decision",['version'=>$version,'decision'=>$decision,'reason'=>'Synthetic receipt review']); }
    private function financeUsers(): array {
        $one=$this->user(); $platform=$this->org($one,'platform','administrator'); $two=$this->user(); $this->member($two,$platform,'administrator'); return [$one,$two,$platform];
    }
    private function closed(): array {
        [$s,$so,$c,$co,$id]=$this->arrived(); $pod=$this->uploadPod($co,$id,5); $admin=$this->admin(); $this->login($admin); $this->scanPod($co,$id,$pod); $this->login($s);
        $this->decide($so,$id,$pod,6)->assertOk(); $this->login($admin); $this->postJson($this->ops($co,$id).'/close',['version'=>7,'reason'=>'Synthetic closure'])->assertOk();
        return [$s,$so,$c,$co,DB::table('haulhub.shipments')->where('id',$id)->value('booking_id'),$id];
    }
    private function base(string $p): string { return '/api/v1/admin/finance/'.$p; }
    private function write(string $url,array $d=[],?string $key=null): \Illuminate\Testing\TestResponse { return $this->postJson($url,$d+['reason'=>'Synthetic finance test'],['Idempotency-Key'=>$key??(string)Str::uuid()]); }
    private function requestIssue(string $p,string $b,?string $key=null): \Illuminate\Testing\TestResponse { return $this->write($this->base($p)."/bookings/$b/issue",[],$key); }
    private function review(string $p,string $req,string $decision='approved',?string $key=null): \Illuminate\Testing\TestResponse { return $this->write($this->base($p)."/requests/$req/review",['decision'=>$decision],$key); }
    private function issuePair(string $p,string $b,HaulHubUser $a,HaulHubUser $r): array {
        $this->login($a); $req=$this->requestIssue($p,$b)->assertCreated()->json('data.request_id'); $this->login($r); return $this->review($p,$req)->assertOk()->json('data.result');
    }
    private function propose(string $p,string $i,string $kind,array $d,HaulHubUser $a): string {
        $this->login($a); return $this->write($this->base($p)."/invoices/$i/$kind",$d)->assertCreated()->json('data.request_id');
    }
    private function payment(string $p,string $i,string $amount,HaulHubUser $a,?string $ref=null): string {
        return $this->propose($p,$i,'payments',['amount'=>$amount,'external_reference'=>$ref??(string)Str::uuid(),'occurred_at'=>now()->subMinute()->format('Y-m-d\TH:i:sP')],$a);
    }
    private function invoiceUrl(string $org,string $id): string { return $this->path($org).'/finance/invoices/'.$id; }
    private function worker(): NotificationWorker { return app(NotificationWorker::class); }
    private function eventId(string $type,string $aggregate): string { return DB::table('haulhub.outbox_events')->where('event_type',$type)->where('aggregate_id',$aggregate)->value('id'); }
    private function recipients(string $event): array { return DB::table('haulhub.visible_notifications')->where('event_id',$event)->orderBy('recipient_user_id')->pluck('recipient_user_id')->all(); }
    private function inbox(): string { return '/api/v1/notifications'; }
    private function messagePath(string $o,string $id): string { return $this->ship($o,$id).'/messages'; }
    public function test_booking_and_quotation_events_are_recipient_specific_and_retry_safe(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); $outsider=$this->user(); $this->org($outsider,'carrier');
        $bidVersion=DB::table('haulhub.bookings')->where('id',$b['booking_id'])->value('bid_version_id');
        $offer=$this->eventId('quotation.carrier_offer',$bidVersion); $award=$this->eventId('booking.confirmed',$b['booking_id']);
        $this->assertSame(2,$this->worker()->run(25,false)['processed']);
        $this->assertSame([$s->id],$this->recipients($offer)); $this->assertEqualsCanonicalizing([$s->id,$c->id],$this->recipients($award));
        $this->assertSame(0,$this->worker()->run(25,false)['processed']);
        $this->assertSame(3,DB::table('haulhub.notifications')->whereIn('event_id',[$offer,$award])->count());
        $this->login($s); $response=$this->getJson($this->inbox())->assertOk()->assertJsonPath('data.unread_count',2)->assertJsonCount(2,'data.notifications');
        $id=$response->json('data.notifications.0.id'); $this->patchJson($this->inbox().'/'.$id)->assertOk();
        $this->getJson($this->inbox().'?unread=1')->assertOk()->assertJsonCount(1,'data.notifications');
        $this->postJson($this->inbox().'/read-all')->assertOk()->assertJsonPath('data.marked_read',1);
        $this->getJson($this->inbox())->assertOk()->assertJsonPath('data.unread_count',0);
        $this->login($outsider); $this->getJson($this->inbox())->assertOk()->assertJsonCount(0,'data.notifications'); $this->patchJson($this->inbox().'/'.$id)->assertNotFound();
        $this->assertSame(0,DB::table('haulhub.notification_deliveries as d')->join('haulhub.notifications as n','n.id','=','d.notification_id')->whereIn('n.event_id',[$offer,$award])->count());
    }
    public function test_revoked_membership_hides_existing_notice_and_skips_email(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($s); $this->getJson($this->inbox().'/preferences')->assertOk()->assertJsonPath('data.email_enabled',false);
        $this->patchJson($this->inbox().'/preferences',['email_enabled'=>true])->assertOk()->assertJsonPath('data.email_enabled',true);
        $this->login($c); $bid=$this->submit($co,$load); $this->worker()->run(25,false);
        $this->login($s); $n=$this->getJson($this->inbox())->assertOk()->assertJsonCount(1,'data.notifications')->json('data.notifications.0.id');
        $this->assertDatabaseHas('haulhub.notification_deliveries',['notification_id'=>$n,'status'=>'pending']);
        DB::table('haulhub.memberships')->where('org_id',$so)->where('user_id',$s->id)->update(['status'=>'revoked']);
        $this->getJson($this->inbox())->assertOk()->assertJsonCount(0,'data.notifications')->assertJsonPath('data.unread_count',0);
        $this->patchJson($this->inbox().'/'.$n)->assertNotFound();
        $this->assertSame(1,$this->worker()->run()['skipped']);
        $this->assertDatabaseHas('haulhub.notification_deliveries',['notification_id'=>$n,'status'=>'skipped']);
    }
    public function test_only_assigned_driver_receives_assignment_and_release_removes_access(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d,$driver]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d);
        $other=$this->user(); $this->member($other,$co,'driver'); $this->login($c);
        $aid=$this->assignment($co,$b['shipment_id'],$v,$d)->assertCreated()->json('data.assignment_id');
        $this->worker()->run(25,false); $e=$this->eventId('assignment.confirmed',$aid);
        $this->assertEqualsCanonicalizing([$s->id,$c->id,$driver->id],$this->recipients($e));
        $this->login($other); $this->getJson($this->inbox())->assertOk()->assertJsonCount(0,'data.notifications');
        $this->login($driver); $this->getJson($this->inbox())->assertOk()->assertJsonCount(1,'data.notifications');
        $this->login($c); $this->postJson($this->path($co).'/dispatch/shipments/'.$b['shipment_id'].'/release',['version'=>2,'reason'=>'Synthetic release'])->assertOk();
        $this->worker()->run(25,false); $this->assertEqualsCanonicalizing([$s->id,$c->id],$this->recipients($e));
        $this->login($driver); $this->getJson($this->inbox())->assertOk()->assertJsonCount(0,'data.notifications');
        $this->assertDatabaseHas('haulhub.outbox_events',['aggregate_id'=>$b['shipment_id'],'event_type'=>'shipment.assignment_released']);
    }
    public function test_development_email_is_opt_in_and_logged_not_delivered(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($s); $this->patchJson($this->inbox().'/preferences',['email_enabled'=>true])->assertOk();
        $this->login($c); $this->submit($co,$load); $result=$this->worker()->run();
        $this->assertSame(1,$result['processed']); $this->assertSame(1,$result['logged']);
        $n=DB::table('haulhub.notifications')->where('recipient_user_id',$s->id)->value('id');
        $this->assertDatabaseHas('haulhub.notification_deliveries',['notification_id'=>$n,'status'=>'logged','attempts'=>1]);
        $this->assertSame(0,$this->worker()->run()['logged']);
    }
    public function test_email_retry_backoff_terminal_failure_and_opt_out(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($s); $this->patchJson($this->inbox().'/preferences',['email_enabled'=>true])->assertOk();
        $this->login($c); $bid=$this->submit($co,$load); $this->worker()->run(25,false);
        $n=DB::table('haulhub.notifications')->where('recipient_user_id',$s->id)->value('id');
        $d=DB::table('haulhub.notification_deliveries')->where('notification_id',$n)->value('id');
        $mail=\Mockery::mock(NotificationMail::class); $mail->shouldReceive('send')->times(5)->andThrow(new \RuntimeException('Private error must not be stored'));
        $worker=new NotificationWorker(app(NotificationAudience::class),$mail);
        for($i=1;$i<=5;$i++) {
            $out=$worker->run(); $this->assertSame(1,$out[$i===5?'failed':'retry']);
            $this->assertDatabaseHas('haulhub.notification_deliveries',['id'=>$d,'attempts'=>$i,'status'=>$i===5?'failed':'pending','last_error'=>'mail_failed']);
            if($i<5) { $this->assertSame(0,$worker->run()['retry']); DB::table('haulhub.notification_deliveries')->where('id',$d)->update(['available_at'=>now()->subMinute()]); }
        }
        $this->assertSame(0,$worker->run()['failed']);
        $this->login($s); $this->patchJson($this->inbox().'/preferences',['email_enabled'=>false])->assertOk()->assertJsonPath('data.email_enabled',false);
    }
    public function test_unsupported_events_and_atomic_processing_retry(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); $award=$this->eventId('booking.confirmed',$b['booking_id']);
        $unknown=(string)Str::uuid(); DB::table('haulhub.outbox_events')->insert(['id'=>$unknown,'event_type'=>'forged.event','aggregate_type'=>'booking','aggregate_id'=>$b['booking_id'],'payload'=>json_encode(['email'=>'private@example.test'])]);
        // Force the second/any carrier insert to fail; savepoint must also roll back a preceding shipper notification.
        DB::unprepared("CREATE FUNCTION haulhub.hh14_test_fail_notice() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.event_id='$award' AND NEW.recipient_user_id='{$c->id}' THEN RAISE EXCEPTION 'Synthetic failure'; END IF; RETURN NEW; END; $$; CREATE TRIGGER hh14_test_fail_notice BEFORE INSERT ON haulhub.notifications FOR EACH ROW EXECUTE FUNCTION haulhub.hh14_test_fail_notice();");
        $r=$this->worker()->run(25,false); $this->assertSame(1,$r['retry']); $this->assertSame(1,$r['failed']);
        $this->assertDatabaseHas('haulhub.outbox_events',['id'=>$unknown,'last_error'=>'unsupported_event']);
        $this->assertSame(0,DB::table('haulhub.notifications')->where('event_id',$award)->count());
        $this->assertDatabaseHas('haulhub.outbox_events',['id'=>$award,'attempts'=>1,'processed_at'=>null,'last_error'=>'processing_failed']);
        DB::unprepared('DROP TRIGGER hh14_test_fail_notice ON haulhub.notifications; DROP FUNCTION haulhub.hh14_test_fail_notice();');
        DB::table('haulhub.outbox_events')->where('id',$award)->update(['available_at'=>now()->subMinute()]);
        $this->assertSame(1,$this->worker()->run(25,false)['processed']);
        $this->assertEqualsCanonicalizing([$s->id,$c->id],$this->recipients($award));
    }
    public function test_shipment_messages_retry_scope_and_abuse_reporting(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); $id=$b['shipment_id']; $admin=$this->user(); $platform=$this->org($admin,'platform','administrator');
        $outsider=$this->user(); $oo=$this->org($outsider); $this->login($outsider); $this->getJson($this->messagePath($oo,$id))->assertNotFound();
        $this->login($s); $url=$this->messagePath($so,$id); $data=['client_message_id'=>(string)Str::uuid(),'body'=>'Private synthetic cargo detail'];
        $first=$this->postJson($url,$data)->assertCreated()->json('data.id'); $this->postJson($url,$data)->assertCreated()->assertJsonPath('data.id',$first);
        $this->postJson($url,array_replace($data,['body'=>'Changed']))->assertConflict();
        $this->assertSame(1,DB::table('haulhub.messages')->where('shipment_id',$id)->count());
        $this->login($c); $url=$this->messagePath($co,$id); $this->getJson($url)->assertOk()->assertJsonPath('data.messages.0.body',$data['body']);
        $report=$this->postJson($url.'/'.$first.'/report',['reason'=>'Synthetic abuse concern'])->assertCreated()->json('data.report_id');
        $this->postJson($url.'/'.$first.'/report',['reason'=>'Synthetic abuse concern'])->assertCreated()->assertJsonPath('data.report_id',$report);
        $this->worker()->run(25,false); $me=$this->eventId('message.received',$first); $re=$this->eventId('message.reported',$report);
        $this->assertSame([$c->id],$this->recipients($me)); $this->assertSame([$admin->id],$this->recipients($re));
        $this->assertStringNotContainsString($data['body'],DB::table('haulhub.outbox_events')->where('id',$me)->value('payload'));
        $this->assertStringNotContainsString($data['body'],DB::table('haulhub.notifications')->where('event_id',$me)->value('body'));
        $this->login($admin); $reports=$this->getJson('/api/v1/admin/command/'.$platform.'/communications/reports')->assertOk()->json('data.reports'); $this->assertContains($report,array_column($reports,'id'));
        $this->member($admin,$co,'transporter'); $reports=$this->getJson('/api/v1/admin/command/'.$platform.'/communications/reports')->assertOk()->json('data.reports'); $this->assertNotContains($report,array_column($reports,'id'));
        $this->assertSame([],$this->recipients($re));
    }
    public function test_award_rollback_also_rolls_back_notification_event(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready(); $before=DB::table('haulhub.outbox_events')->where('event_type','booking.confirmed')->count();
        DB::unprepared("CREATE FUNCTION haulhub.hh14_test_fail_shipment() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Synthetic shipment failure' USING ERRCODE='23514'; END; $$; CREATE TRIGGER hh14_test_fail_shipment BEFORE INSERT ON haulhub.shipments FOR EACH ROW EXECUTE FUNCTION haulhub.hh14_test_fail_shipment();");
        $response=$this->accept($so,$load,$bid); $this->assertGreaterThanOrEqual(400,$response->getStatusCode());
        $this->assertSame($before,DB::table('haulhub.outbox_events')->where('event_type','booking.confirmed')->count());
        $this->assertDatabaseMissing('haulhub.bookings',['load_id'=>$load]);
        DB::unprepared('DROP TRIGGER hh14_test_fail_shipment ON haulhub.shipments; DROP FUNCTION haulhub.hh14_test_fail_shipment();');
        $this->accept($so,$load,$bid)->assertCreated(); $this->assertSame($before+1,DB::table('haulhub.outbox_events')->where('event_type','booking.confirmed')->count());
    }
    public function test_financial_notifications_only_reach_invoice_party(): void {
        [$s,$so,$c,$co,$b]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $pair=$this->issuePair($p,$b,$a,$r);
        $broker=$this->user(); $this->org($broker,'broker'); $this->worker()->run(100,false);
        $receivable=$this->eventId('finance.invoice_issued',$pair['receivable']); $payable=$this->eventId('finance.invoice_issued',$pair['payable']);
        $this->assertSame([$s->id],$this->recipients($receivable)); $this->assertSame([$c->id],$this->recipients($payable));
        $this->assertStringNotContainsString('1000.10',DB::table('haulhub.notifications')->where('event_id',$payable)->value('body'));
        $this->login($a); $this->getJson('/api/v1/admin/command/'.$p.'/communications/health')->assertOk()->assertJsonPath('data.events_pending',DB::table('haulhub.outbox_events')->whereNull('processed_at')->whereNull('failed_at')->count());
        $this->login($s); $this->getJson('/api/v1/admin/command/'.$p.'/communications/health')->assertForbidden();
    }
    public function test_verification_owner_scope_and_database_queue_command(): void {
        $owner=$this->user(); $org=$this->org($owner,'carrier'); $peer=$this->user(); $this->member($peer,$org,'transporter');
        $m=DB::table('haulhub.memberships')->where('org_id',$org)->where('user_id',$owner->id)->value('id'); DB::table('haulhub.organisation_owners')->insert(['org_id'=>$org,'membership_id'=>$m]);
        $admin=$this->admin(); $v=(string)Str::uuid(); DB::table('haulhub.verification_records')->insert(['id'=>$v,'org_id'=>$org]);
        DB::table('haulhub.verification_records')->where('id',$v)->update(['status'=>'approved','reviewed_by'=>$admin->id,'reviewed_at'=>now(),'reason'=>'Synthetic decision','expires_at'=>now()->addDays(7)]);
        Queue::fake(); $this->artisan('haulhub:notifications:process',['--queue'=>true,'--limit'=>25,'--no-email'=>true])->assertSuccessful();
        Queue::assertPushedOn('haulhub-notifications',ProcessHaulHubNotifications::class);
        $this->worker()->run(25,false); $this->assertSame([$owner->id],$this->recipients($this->eventId('verification.approved',$v)));
    }
}
