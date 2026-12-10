<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\{Str,Carbon};
use Tests\TestCase;

final class HaulHubShipmentTest extends TestCase
{
    private bool $transactionStarted=false;
    private array $files=[];
    private array $pods=[];
    protected function setUp(): void {
        parent::setUp();
        if(config('database.default')!=='pgsql' || DB::connection()->getDatabaseName()!=='haulhub_test' || DB::selectOne('SELECT current_database() AS name')->name!=='haulhub_test') throw new \RuntimeException('Use isolated PostgreSQL haulhub_test only.');
        config(['session.driver'=>'array','cache.default'=>'array','mail.default'=>'array']);
        DB::beginTransaction(); $this->transactionStarted=true;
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
    public function test_full_lifecycle_and_reservation_completion(): void {
        [$s,$so,$c,$co,$id,$driver,$aid]=$this->arrived(); $pod=$this->uploadPod($co,$id,5); $admin=$this->admin(); $this->login($admin); $this->scanPod($co,$id,$pod); $this->login($s);
        $this->decide($so,$id,$pod,6)->assertOk()->assertJsonPath('data.status','delivered')->assertJsonPath('data.version',7);
        $this->assertDatabaseHas('haulhub.assignments',['id'=>$aid,'status'=>'completed']); $this->login($admin);
        $this->postJson($this->ops($co,$id).'/close',['version'=>7,'reason'=>'Synthetic closure'])->assertOk()->assertJsonPath('data.status','closed');
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$id,'status'=>'closed','version'=>8]); $this->assertDatabaseHas('haulhub.outbox_events',['aggregate_id'=>$id,'event_type'=>'shipment.closed']);
        $this->login($s); $this->getJson($this->ship($so,$id))->assertOk()->assertJsonPath('data.status','closed')->assertJsonCount(7,'data.events');
    }
    public function test_event_replay_stale_and_skipped_transitions(): void {
        [$s,$so,$c,$co,$id]=$this->assigned(); $key=(string)Str::uuid(); $this->progress($co,$id,'arrived',2)->assertConflict();
        $a=$this->progress($co,$id,'collected',2,$key)->assertOk()->json('data'); $this->assertSame($a,$this->progress($co,$id,'collected',2,$key)->assertOk()->json('data'));
        $this->progress($co,$id,'in_transit',3,$key)->assertConflict(); $this->progress($co,$id,'in_transit',2)->assertConflict(); $this->progress($co,$id,'in_transit',3)->assertOk();
        $this->assertSame(1,DB::table('haulhub.shipment_events')->where('shipment_id',$id)->where('client_event_id',$key)->count());
    }
    public function test_early_collection_is_blocked_until_pickup_start_without_consuming_event_key(): void {
        [$s,$so,$c,$co,$id,$driver,$aid]=$this->assigned();
        $a=DB::table('haulhub.assignments')->where('id',$aid)->first();
        $load=DB::table('haulhub.shipments as s')->join('haulhub.bookings as b','b.id','=','s.booking_id')->where('s.id',$id)->value('b.load_id');
        $pickup=DB::table('haulhub.load_stops')->where('load_id',$load)->where('kind','pickup')->first();
        $key=(string)Str::uuid();
        $this->travelTo(Carbon::parse($a->reserved_from)->subSecond());
        $this->progress($co,$id,'collected',2,$key)->assertConflict()->assertJsonPath('error.message','Collection is outside the active reservation. Contact dispatch.');
        $this->travelTo(Carbon::parse($pickup->window_start)->subSecond());
        $this->progress($co,$id,'collected',2,$key)->assertConflict()->assertJsonPath('error.message','Collection cannot be recorded before the agreed pickup window.');
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$id,'status'=>'assigned','version'=>2]);
        $this->assertDatabaseMissing('haulhub.shipment_events',['shipment_id'=>$id,'client_event_id'=>$key]);
        $this->travelTo(Carbon::parse($pickup->window_start));
        $receipt=$this->progress($co,$id,'collected',2,$key)->assertOk()->json('data');
        $this->assertSame($receipt,$this->progress($co,$id,'collected',2,$key)->assertOk()->json('data'));
        $this->getJson($this->ship($co,$id))->assertOk()->assertJsonPath('data.stops.0.kind','pickup')->assertJsonPath('data.events.1.schedule_timing','on_time');
    }
    public function test_late_collection_and_early_arrival_remain_recordable(): void {
        [$s,$so,$c,$co,$id]=$this->assigned();
        $load=DB::table('haulhub.shipments as s')->join('haulhub.bookings as b','b.id','=','s.booking_id')->where('s.id',$id)->value('b.load_id');
        $pickup=DB::table('haulhub.load_stops')->where('load_id',$load)->where('kind','pickup')->first();
        $this->travelTo(Carbon::parse($pickup->window_end)->addSecond());
        $this->progress($co,$id,'collected',2)->assertOk();
        $this->progress($co,$id,'in_transit',3)->assertOk();
        $this->progress($co,$id,'arrived',4)->assertOk();
        $this->login($s);
        $this->getJson($this->ship($so,$id))->assertOk()->assertJsonPath('data.events.1.schedule_timing','late')->assertJsonPath('data.events.3.schedule_timing','early');
    }
    public function test_reservation_end_blocks_collection_but_not_late_arrival_reporting(): void {
        [$s,$so,$c,$co,$id,$driver,$aid]=$this->assigned();
        $a=DB::table('haulhub.assignments')->where('id',$aid)->first();
        $this->travelTo(Carbon::parse($a->reserved_until));
        $this->progress($co,$id,'collected',2)->assertConflict()->assertJsonPath('error.message','Collection is outside the active reservation. Contact dispatch.');
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$id,'status'=>'assigned','version'=>2]);
        $this->travelTo(Carbon::parse($a->reserved_from)->addHours(2));
        $this->progress($co,$id,'collected',2)->assertOk();
        $this->progress($co,$id,'in_transit',3)->assertOk();
        $this->travelTo(Carbon::parse($a->reserved_until)->addMinute());
        $this->progress($co,$id,'arrived',4)->assertOk();
        $this->getJson($this->ship($co,$id))->assertOk()->assertJsonPath('data.events.3.schedule_timing','late');
    }
    public function test_tenant_driver_and_role_isolation(): void {
        [$s,$so,$c,$co,$id,$driver]=$this->assigned(); $outsider=$this->user(); $this->member($outsider,$co,'driver'); $this->login($outsider); $this->getJson($this->ship($co,$id))->assertNotFound(); $this->progress($co,$id,'collected',2)->assertNotFound();
        $this->login($c); $other=$this->org($c,'carrier'); $this->getJson($this->ship($other,$id))->assertNotFound(); $this->progress($co,$id,'collected',2)->assertForbidden();
        $this->login($s); $this->progress($so,$id,'collected',2)->assertForbidden(); $this->getJson($this->ship($so,$id))->assertOk();
        DB::table('haulhub.memberships')->where('org_id',$co)->where('user_id',$driver->id)->update(['status'=>'revoked']); $this->login($driver); $this->progress($co,$id,'collected',2)->assertForbidden();
    }
    public function test_collection_rechecks_credential_revocation(): void {
        [$s,$so,$c,$co,$id,$driver,$aid,$v]=$this->assigned(); DB::table('haulhub.vehicle_credentials')->where('vehicle_id',$v)->where('kind','registration')->update(['status'=>'revoked']);
        $this->progress($co,$id,'collected',2)->assertConflict(); $this->assertDatabaseHas('haulhub.shipments',['id'=>$id,'status'=>'assigned','version'=>2]);
    }
    public function test_quarantine_file_validation_and_authorised_download(): void {
        [$s,$so,$c,$co,$id]=$this->arrived(); $this->post($this->ship($co,$id).'/pod',['version'=>5,'document'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('bad.txt','not a document')],['Accept'=>'application/json'])->assertUnprocessable();
        $pod=$this->uploadPod($co,$id,5); $this->login($s); $url=$this->ship($so,$id)."/pod/$pod/download"; $this->get($url,['Accept'=>'application/json'])->assertNotFound(); $this->decide($so,$id,$pod,6)->assertConflict();
        $this->postJson($this->ops($co,$id)."/pod/$pod/scan",['result'=>'clean','reason'=>'forged'])->assertForbidden(); $admin=$this->admin(); $this->login($admin); $this->scanPod($co,$id,$pod); $this->login($s); $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
        $other=$this->org($s); $this->get($this->ship($other,$id)."/pod/$pod/download",['Accept'=>'application/json'])->assertNotFound();
    }
    public function test_manual_scan_attestation_is_disabled_outside_development(): void {
        [$s,$so,$c,$co,$id]=$this->arrived(); $pod=$this->uploadPod($co,$id,5); $this->login($this->admin());
        $previous=app()->environment();
        try {
            app()->instance('env','production');
            // Invoke the service directly: changing environment also changes test CSRF handling.
            try {
                app(\App\Domain\Shipments\ShipmentService::class)->scan(request(),$co,$id,$pod,['result'=>'clean','reason'=>'Synthetic']);
                $this->fail('Production manual scan must be disabled.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(503,$e->getStatusCode()); }
        } finally { app()->instance('env',$previous); }
        $doc=DB::table('haulhub.pod_versions')->where('id',$pod)->value('document_id');
        $this->assertDatabaseHas('haulhub.documents',['id'=>$doc,'scan_state'=>'quarantined','scanned_at'=>null]);
    }
    public function test_disputed_pod_requires_new_evidence_and_explicit_resolution(): void {
        [$s,$so,$c,$co,$id,$driver]=$this->arrived(); $pod=$this->uploadPod($co,$id,5); $admin=$this->admin(); $this->login($admin); $this->scanPod($co,$id,$pod); $this->login($s);
        $did=$this->decide($so,$id,$pod,6,'disputed')->assertOk()->assertJsonPath('data.status','arrived')->json('data.dispute_id'); $this->login($driver); $next=$this->uploadPod($co,$id,7);
        $this->assertDatabaseHas('haulhub.pod_versions',['id'=>$pod,'status'=>'superseded','reason'=>'Synthetic receipt review']); $this->login($admin); $this->scanPod($co,$id,$next); $this->login($s);
        $this->decide($so,$id,$pod,8)->assertConflict(); $this->decide($so,$id,$next,8)->assertOk(); $this->login($admin);
        $this->postJson($this->ops($co,$id).'/close',['version'=>9,'reason'=>'Synthetic'])->assertConflict();
        $this->postJson($this->ops($co,$id)."/cases/dispute/$did/resolve",['reason'=>'Replacement evidence confirmed'])->assertOk();
        $this->postJson($this->ops($co,$id).'/close',['version'=>9,'reason'=>'Synthetic'])->assertOk();
    }
    public function test_rejected_scan_and_evidence_integrity(): void {
        [$s,$so,$c,$co,$id,$driver]=$this->arrived(); $pod=$this->uploadPod($co,$id,5); $admin=$this->admin(); $this->login($admin); $this->scanPod($co,$id,$pod,'rejected'); $this->login($s); $this->decide($so,$id,$pod,6)->assertConflict();
        $this->login($driver); $next=$this->uploadPod($co,$id,6); $this->login($admin); $this->scanPod($co,$id,$next);
        app(\App\Domain\Shipments\ShipmentService::class)->disk()->put(end($this->pods),'modified'); $this->login($s); $this->decide($so,$id,$next,7)->assertConflict();
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$id,'status'=>'arrived','version'=>7]);
    }
    public function test_incident_preserves_physical_status_and_audit_history(): void {
        [$s,$so,$c,$co,$id]=$this->assigned(); $iid=$this->postJson($this->ship($co,$id).'/incidents',['kind'=>'breakdown','severity'=>'high','notes'=>'Synthetic breakdown'])->assertCreated()->assertJsonPath('data.shipment_status','assigned')->json('data.incident_id');
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$id,'status'=>'assigned','version'=>2]); $admin=$this->admin(); $this->login($admin); $this->postJson($this->ops($co,$id)."/cases/incident/$iid/resolve",['reason'=>'Synthetic repaired'])->assertOk();
        $this->assertDatabaseHas('haulhub.incidents',['id'=>$iid,'status'=>'resolved']); $this->assertSame(2,DB::table('haulhub.case_events')->where('incident_id',$iid)->count());
    }
    public function test_database_prevents_pod_history_rewrite(): void {
        [$s,$so,$c,$co,$id]=$this->arrived(); $pod=$this->uploadPod($co,$id,5);
        try { DB::transaction(fn()=>DB::table('haulhub.pod_versions')->where('id',$pod)->update(['version'=>99])); $this->fail('POD version was rewritten'); }
        catch(\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
        $this->assertDatabaseHas('haulhub.pod_versions',['id'=>$pod,'version'=>1,'status'=>'pending_review']);
    }
    public function test_trusted_scan_uses_pod_storage_and_preserves_review_boundary(): void {
        [$s,$so,$c,$co,$id]=$this->arrived(); $pod=$this->uploadPod($co,$id,5);
        $doc=DB::table('haulhub.pod_versions')->where('id',$pod)->value('document_id');
        $service=app(\App\Support\Documents\TrustedDocumentScan::class);
        $this->assertSame('clean',$service->scan($doc,function($bytes){
            $this->assertStringStartsWith('%PDF-1.4',$bytes); return 'clean';
        }));
        $this->assertDatabaseHas('haulhub.documents',['id'=>$doc,'scan_state'=>'clean']);
        $this->assertDatabaseHas('haulhub.pod_versions',['id'=>$pod,'status'=>'pending_review']);
        $this->assertDatabaseHas('haulhub.audit_events',['resource_id'=>$doc,'action'=>'document.scan.clean']);
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$id,'status'=>'arrived','version'=>6]);
        $this->login($s); $this->get($this->ship($so,$id)."/pod/$pod/download")->assertOk();
        $this->decide($so,$id,$pod,6)->assertOk()->assertJsonPath('data.status','delivered');
    }
}
