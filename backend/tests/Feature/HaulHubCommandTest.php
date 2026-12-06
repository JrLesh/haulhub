<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubCommandTest extends TestCase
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
    private function command(string $p): string { return '/api/v1/admin/command/'.$p; }
    private function change(string $p,string $kind,string $id,string $action,array $d=[]): \Illuminate\Testing\TestResponse { return $this->postJson($this->command($p)."/cases/$kind/$id/$action",$d+['reason'=>'Synthetic investigation']); }
    private function dispute(string $org,string $shipment): string { return $this->ship($org,$shipment).'/finance-disputes'; }
    private function incidentFixture(string $id,HaulHubUser $u): string { $cid=(string)Str::uuid(); DB::table('haulhub.incidents')->insert(['id'=>$cid,'shipment_id'=>$id,'reported_by'=>$u->id,'kind'=>'delay','severity'=>'low','notes'=>'Synthetic delay']); return $cid; }
    public function test_command_access_and_safe_directory(): void {
        [$a,$r,$p]=$this->financeUsers(); $u=$this->user(); $o=$this->org($u);
        $this->getJson($this->command($p).'/overview')->assertUnauthorized(); $this->login($u); $this->getJson($this->command($p).'/overview')->assertForbidden();
        $this->login($a); $this->getJson($this->command($o).'/overview')->assertForbidden(); $this->getJson($this->command($p).'/overview')->assertOk();
        $result=$this->getJson($this->command($p).'/directory/users?id='.$u->id)->assertOk()->assertJsonPath('data.items.0.id',$u->id)->json('data.items.0');
        $this->assertArrayNotHasKey('password_hash',$result); $this->getJson($this->command($p).'/directory/organisations?id='.$o)->assertOk()->assertJsonPath('data.items.0.id',$o);
        DB::table('haulhub.memberships')->where('user_id',$a->id)->where('org_id',$p)->update(['status'=>'revoked']); $this->getJson($this->command($p).'/overview')->assertForbidden();
    }
    public function test_account_suspension_revokes_sessions_and_audits_reinstatement(): void {
        [$a,$r,$p]=$this->financeUsers(); $u=$this->user(); $o=$this->org($u); $url=$this->command($p).'/users/'.$u->id.'/status';
        DB::table('public.haulhub_sessions')->insert(['id'=>(string)Str::uuid(),'user_id'=>$u->id,'payload'=>'synthetic','last_activity'=>time()]);
        $this->login($a); $this->postJson($url,['decision'=>'suspend'])->assertUnprocessable(); $this->postJson($url,['decision'=>'suspend','reason'=>'Synthetic security review'])->assertOk()->assertJsonPath('data.status','suspended');
        $this->assertDatabaseMissing('public.haulhub_sessions',['user_id'=>$u->id]); $this->login($u->fresh()); $this->getJson($this->path($o).'/workspace-access')->assertUnauthorized();
        $this->login($a); $this->postJson($url,['decision'=>'reinstate','reason'=>'Synthetic clearance'])->assertOk()->assertJsonPath('data.status','active');
        $this->assertDatabaseHas('haulhub.audit_events',['resource_id'=>$u->id,'action'=>'account.reinstate']);
        $this->getJson($this->command($p).'/audit?resource_id='.$u->id.'&action=account.reinstate')->assertOk()->assertJsonPath('data.items.0.action','account.reinstate');
    }
    public function test_platform_accounts_and_active_driver_are_protected(): void {
        [$a,$r,$p]=$this->financeUsers(); $this->login($a); $this->postJson($this->command($p).'/users/'.$r->id.'/status',['decision'=>'suspend','reason'=>'Synthetic'])->assertForbidden();
        $assigned=$this->assigned(); $driver=$assigned[5]; $this->login($a); $this->postJson($this->command($p).'/users/'.$driver->id.'/status',['decision'=>'suspend','reason'=>'Synthetic'])->assertConflict();
        $this->assertDatabaseHas('haulhub.users',['id'=>$driver->id,'status'=>'active']);
    }
    public function test_incident_assignment_escalation_stale_version_and_existing_resolution(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$a,$r,$p]=$this->financeUsers(); $id=$this->incidentFixture($b['shipment_id'],$s); $this->login($a);
        $this->change($p,'incident',$id,'assign',['version'=>1,'owner_user_id'=>$s->id])->assertUnprocessable();
        $this->change($p,'incident',$id,'assign',['version'=>1,'owner_user_id'=>$r->id])->assertOk()->assertJsonPath('data.version',2)->assertJsonPath('data.status','investigating');
        $this->change($p,'incident',$id,'escalate',['version'=>1,'severity'=>'critical'])->assertConflict();
        $this->change($p,'incident',$id,'escalate',['version'=>2,'severity'=>'critical'])->assertOk()->assertJsonPath('data.version',3);
        $this->getJson($this->command($p).'/cases/incident?severity=critical&owner='.$r->id)->assertOk()->assertJsonPath('data.items.0.id',$id);
        $this->login($r); $this->postJson($this->ops($co,$b['shipment_id'])."/cases/incident/$id/resolve",['reason'=>'Synthetic repair'])->assertOk();
        $this->getJson($this->command($p)."/cases/incident/$id")->assertOk()->assertJsonPath('data.case.command_version',4)->assertJsonCount(3,'data.events');
        $this->change($p,'incident',$id,'escalate',['version'=>4,'severity'=>'critical'])->assertConflict();
    }
    public function test_finance_dispute_tenant_privacy_and_duplicate_prevention(): void {
        [$s,$so,$c,$co,$booking,$shipment]=$this->closed(); $x=$this->user(); $xo=$this->org($x); $this->login($x);
        $this->postJson($this->dispute($xo,$shipment),['reason'=>'Synthetic'])->assertNotFound(); $this->getJson($this->dispute($xo,$shipment))->assertNotFound();
        $this->login($s); $id=$this->postJson($this->dispute($so,$shipment),['reason'=>'Synthetic discrepancy'])->assertCreated()->assertJsonPath('data.shipment_status','closed')->json('data.case_id');
        $this->login($c); $this->getJson($this->dispute($co,$shipment))->assertOk()->assertJsonPath('data.items.0.id',$id); $this->postJson($this->dispute($co,$shipment),['reason'=>'Duplicate'])->assertConflict();
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$shipment,'status'=>'closed']);
    }
    public function test_finance_dispute_blocks_pending_approval_until_assigned_resolution(): void {
        [$s,$so,$c,$co,$b,$shipment]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $this->login($a); $req=$this->requestIssue($p,$b)->assertCreated()->json('data.request_id');
        $this->login($s); $id=$this->postJson($this->dispute($so,$shipment),['reason'=>'Synthetic discrepancy'])->assertCreated()->json('data.case_id');
        $this->login($r); $this->review($p,$req)->assertConflict(); $this->change($p,'dispute',$id,'resolve',['version'=>1])->assertForbidden();
        $this->login($a); $this->change($p,'dispute',$id,'assign',['version'=>1,'owner_user_id'=>$r->id])->assertOk(); $this->change($p,'dispute',$id,'resolve',['version'=>2])->assertForbidden();
        $this->login($r); $this->change($p,'dispute',$id,'resolve',['version'=>2])->assertOk()->assertJsonPath('data.status','resolved');
        $this->assertSame(0,DB::table('haulhub.invoices')->where('booking_id',$b)->count()); $this->review($p,$req)->assertOk(); $this->assertSame(2,DB::table('haulhub.invoices')->where('booking_id',$b)->count());
    }
    public function test_conflicted_administrator_cannot_investigate_and_delivery_cannot_bypass_pod(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$a,$r,$p]=$this->financeUsers(); $this->member($a,$so,'shipper'); $id=(string)Str::uuid();
        DB::table('haulhub.disputes')->insert(['id'=>$id,'shipment_id'=>$b['shipment_id'],'raised_by'=>$s->id,'kind'=>'delivery','reason'=>'Synthetic']);
        $this->login($a); $this->getJson($this->command($p)."/cases/dispute/$id")->assertForbidden(); $this->change($p,'dispute',$id,'assign',['version'=>1,'owner_user_id'=>$r->id])->assertForbidden();
        $this->login($r); $this->change($p,'dispute',$id,'assign',['version'=>1,'owner_user_id'=>$a->id])->assertForbidden(); $this->change($p,'dispute',$id,'resolve',['version'=>1])->assertConflict();
        $this->postJson($this->ops($co,$b['shipment_id'])."/cases/dispute/$id/resolve",['reason'=>'Synthetic'])->assertConflict();
    }
    public function test_case_history_is_append_only_and_resolved_case_is_immutable(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$a,$r,$p]=$this->financeUsers(); $id=$this->incidentFixture($b['shipment_id'],$s); $this->login($a);
        $this->change($p,'incident',$id,'assign',['version'=>1,'owner_user_id'=>$r->id])->assertOk(); $this->login($r);
        $this->postJson($this->ops($co,$b['shipment_id'])."/cases/incident/$id/resolve",['reason'=>'Synthetic resolution'])->assertOk();
        foreach([fn()=>DB::table('haulhub.incidents')->where('id',$id)->update(['resolution'=>'Rewritten']),fn()=>DB::table('haulhub.case_events')->where('incident_id',$id)->delete()] as $attempt) {
            try { DB::transaction($attempt); $this->fail('History rewrite allowed'); } catch(\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
        }
        $this->assertDatabaseHas('haulhub.incidents',['id'=>$id,'resolution'=>'Synthetic resolution']);
    }
}
