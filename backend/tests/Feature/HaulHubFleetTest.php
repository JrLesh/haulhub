<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubFleetTest extends TestCase
{
    private bool $transactionStarted=false;
    private array $files=[];
    protected function setUp(): void {
        parent::setUp();
        if(config('database.default')!=='pgsql' || DB::connection()->getDatabaseName()!=='haulhub_test' || DB::selectOne('SELECT current_database() AS name')->name!=='haulhub_test') throw new \RuntimeException('Use isolated PostgreSQL haulhub_test only.');
        config(['session.driver'=>'array','cache.default'=>'array','mail.default'=>'array']);
        DB::beginTransaction(); $this->transactionStarted=true;
    }
    protected function tearDown(): void { try { if($this->transactionStarted) DB::rollBack(); foreach($this->files as $key) app(\App\Domain\Organisations\OrganisationService::class)->disk()->delete($key); } finally { parent::tearDown(); } }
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
        $id=(string)Str::uuid(); $key=$org.'/'.$id; $content='%PDF-1.4 synthetic test only';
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
    public function test_registration_permissions_and_normalisation(): void {
        $c=$this->user(); $co=$this->org($c,'carrier'); $this->login($c);
        $payload=['registration_no'=>'ab 123-c','equipment_type'=>'Flatbed','capacity_kg'=>2000];
        $this->postJson($this->path($co).'/fleet/vehicle',$payload+['status'=>'approved'])->assertUnprocessable();
        $this->postJson($this->path($co).'/fleet/vehicle',$payload)->assertCreated()->assertJsonPath('data.registration_no','AB123C')->assertJsonPath('data.status','pending');
        $this->postJson($this->path($co).'/fleet/vehicle',['registration_no'=>'AB123C']+$payload)->assertConflict();
        $outsider=$this->user(); $this->postJson($this->path($co).'/fleet/driver',['user_id'=>$outsider->id])->assertUnprocessable();
        $this->member($outsider,$co,'driver'); $this->postJson($this->path($co).'/fleet/driver',['user_id'=>$outsider->id])->assertCreated();
        $this->login($outsider); $this->getJson($this->path($co).'/fleet/vehicle')->assertForbidden();
    }
    public function test_credential_approval_requires_clean_evidence_and_admin(): void {
        $c=$this->user(); $co=$this->org($c,'carrier'); [$v,$d]=$this->assets($co,$c); $doc=$this->doc($co,$c,false); $admin=$this->admin();
        $url=$this->path($co)."/fleet/vehicle/$v/credentials";
        $cid=$this->postJson($url,['kind'=>'registration','document_id'=>$doc,'expires_at'=>$this->at(240)])->assertCreated()->json('data.credential_id');
        $review="/api/v1/admin/organisations/$co/fleet/vehicle/credentials/$cid/review"; $body=['decision'=>'approved','reason'=>'Synthetic review'];
        $this->postJson($review,$body)->assertForbidden(); $this->login($admin); $this->postJson($review,$body)->assertConflict();
        DB::table('haulhub.documents')->where('id',$doc)->update(['scan_state'=>'clean','scanned_at'=>now()]);
        $this->postJson($review,$body)->assertOk()->assertJsonPath('data.asset_status','pending');
        $this->postJson($review,$body)->assertConflict();
        $this->login($c); $cid2=$this->postJson($url,['kind'=>'roadworthiness','document_id'=>$doc,'expires_at'=>$this->at(240)])->assertCreated()->json('data.credential_id');
        $this->login($admin); $this->postJson("/api/v1/admin/organisations/$co/fleet/vehicle/credentials/$cid2/review",$body)->assertOk()->assertJsonPath('data.asset_status','approved');
        $this->assertDatabaseHas('haulhub.audit_events',['resource_id'=>$cid2,'action'=>'fleet.credential.approved']);
        $this->postJson("/api/v1/admin/organisations/$co/fleet/vehicle/credentials/$cid2/review",['decision'=>'revoked','reason'=>'Synthetic revocation'])->assertOk()->assertJsonPath('data.status','revoked');
        $this->assertDatabaseHas('haulhub.vehicle_credentials',['id'=>$cid2,'status'=>'revoked']);
    }
    public function test_cross_tenant_evidence_and_asset_access(): void {
        $c=$this->user(); $co=$this->org($c,'carrier'); [$v,$d]=$this->assets($co,$c); $other=$this->org($c,'carrier');
        $doc=$this->doc($other,$c); $this->postJson($this->path($co)."/fleet/vehicle/$v/credentials",['kind'=>'registration','document_id'=>$doc,'expires_at'=>$this->at(240)])->assertUnprocessable();
        $pod=$this->doc($co,$c); DB::table('haulhub.documents')->where('id',$pod)->update(['storage_key'=>'pod/'.Str::uuid().'/'.$pod]);
        $this->postJson($this->path($co)."/fleet/vehicle/$v/credentials",['kind'=>'registration','document_id'=>$pod,'expires_at'=>$this->at(240)])->assertUnprocessable();
        $this->getJson($this->path($other)."/fleet/vehicle/$v/credentials")->assertNotFound();
        $this->getJson($this->path($other).'/fleet/vehicle')->assertOk()->assertJsonCount(0,'data.records');
    }
    public function test_assignment_and_driver_job_isolation(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d,$driver]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d); $this->login($c);
        $a=$this->assignment($co,$b['shipment_id'],$v,$d)->assertCreated()->assertJsonPath('data.status','assigned')->assertJsonPath('data.version',2)->json('data.assignment_id');
        $this->assertDatabaseHas('haulhub.assignments',['id'=>$a,'status'=>'active']); $this->assertDatabaseHas('haulhub.shipment_events',['shipment_id'=>$b['shipment_id'],'from_status'=>'booked','to_status'=>'assigned']);
        $this->getJson($this->path($co).'/dispatch/shipments')->assertOk()->assertJsonPath('data.shipments.0.assignment_id',$a);
        $this->login($driver); $this->getJson($this->path($co).'/driver/jobs')->assertOk()->assertJsonCount(1,'data.jobs')->assertJsonPath('data.jobs.0.shipment_id',$b['shipment_id']);
        $this->getJson($this->path($co).'/dispatch/shipments')->assertForbidden();
        $other=$this->user(); $this->member($other,$co,'driver'); $this->login($other); $this->getJson($this->path($co).'/driver/jobs')->assertOk()->assertJsonCount(0,'data.jobs');
        DB::table('haulhub.memberships')->where('org_id',$co)->where('user_id',$driver->id)->update(['status'=>'revoked']); $this->login($driver); $this->getJson($this->path($co).'/driver/jobs')->assertForbidden();
    }
    public function test_dispatch_capacity_equipment_credentials_and_window(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d]=$this->assets($co,$c); $this->login($c); $sh=$b['shipment_id'];
        $this->assignment($co,$sh,$v,$d)->assertConflict(); $this->seedCredentials($co,$c,$v,$d,$this->at(60));
        $this->assignment($co,$sh,$v,$d)->assertConflict();
        foreach(['vehicle','driver'] as $kind) DB::table('haulhub.'.$kind.'_credentials')->where('carrier_org_id',$co)->update(['expires_at'=>$this->at(240)]);
        DB::table('haulhub.vehicles')->where('id',$v)->update(['capacity_kg'=>500]); $this->assignment($co,$sh,$v,$d)->assertConflict();
        DB::table('haulhub.vehicles')->where('id',$v)->update(['capacity_kg'=>2000,'equipment_type'=>'Interlink']); $this->assignment($co,$sh,$v,$d)->assertConflict();
        DB::table('haulhub.vehicles')->where('id',$v)->update(['equipment_type'=>'Flatbed']); $this->assignment($co,$sh,$v,$d,['reserved_until'=>$this->at(70)])->assertUnprocessable();
        $this->assignment($co,$sh,$v,$d,['version'=>9])->assertConflict(); $this->assignment($co,$sh,$v,$d)->assertCreated();
    }
    public function test_overlapping_vehicle_and_driver_reservations(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d); $other=$this->another($s,$so,$c,$co); $this->login($c);
        $this->assignment($co,$b['shipment_id'],$v,$d)->assertCreated(); $this->assignment($co,$other['shipment_id'],$v,$d)->assertConflict();
        [$v2,$d2]=$this->assets($co,$c,null,'TEST456'); $this->seedCredentials($co,$c,$v2,$d2);
        $this->assignment($co,$other['shipment_id'],$v,$d2)->assertConflict(); $this->assignment($co,$other['shipment_id'],$v2,$d)->assertConflict();
        $this->assignment($co,$other['shipment_id'],$v2,$d2)->assertCreated();
    }
    public function test_release_preserves_history_and_allows_shipper_cancellation(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d); $this->login($c); $sh=$b['shipment_id'];
        $a=$this->assignment($co,$sh,$v,$d)->assertCreated()->json('data.assignment_id');
        $this->postJson($this->path($co)."/fleet/vehicle/$v/deactivate",['status'=>'retired','reason'=>'Synthetic'])->assertConflict();
        $url=$this->path($co)."/dispatch/shipments/$sh/release";
        $this->postJson($url,['version'=>1,'reason'=>'Stale'])->assertConflict();
        $this->postJson($url,['version'=>2,'reason'=>'Synthetic release'])->assertOk()->assertJsonPath('data.status','booked')->assertJsonPath('data.version',3);
        $this->assertDatabaseHas('haulhub.assignments',['id'=>$a,'status'=>'revoked','end_reason'=>'Synthetic release']);
        $this->assertDatabaseHas('haulhub.shipment_events',['shipment_id'=>$sh,'event_type'=>'assignment_released']);
        $this->login($s); $this->postJson($this->path($so).'/bookings/'.$b['booking_id'].'/cancel',['version'=>3,'reason'=>'Synthetic cancel'])->assertOk()->assertJsonPath('data.status','cancelled');
    }
    public function test_suspension_revocation_and_cross_carrier_dispatch_denied(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d,$driver]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d); $this->login($c);
        $other=$this->org($c,'carrier'); $this->approve($other,$s);
        $this->assignment($other,$b['shipment_id'],$v,$d)->assertNotFound();
        DB::table('haulhub.memberships')->where('org_id',$co)->where('user_id',$driver->id)->update(['status'=>'revoked']); $this->assignment($co,$b['shipment_id'],$v,$d)->assertConflict();
        DB::table('haulhub.memberships')->where('org_id',$co)->where('user_id',$driver->id)->update(['status'=>'active']);
        DB::table('haulhub.organisations')->where('id',$co)->update(['status'=>'suspended']); $this->assignment($co,$b['shipment_id'],$v,$d)->assertForbidden();
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$b['shipment_id'],'status'=>'booked']);
    }
    public function test_cross_carrier_physical_asset_overlap(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d,$driver]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d); $this->login($c);
        $this->assignment($co,$b['shipment_id'],$v,$d)->assertCreated();
        $c2=$this->user(); $co2=$this->org($c2,'carrier'); $this->approve($co2,$s); $b2=$this->another($s,$so,$c2,$co2);
        [$v2,$d2]=$this->assets($co2,$c2,null,'TEST 123'); $this->seedCredentials($co2,$c2,$v2,$d2);
        $this->assignment($co2,$b2['shipment_id'],$v2,$d2)->assertConflict();
        [$v3,$d3]=$this->assets($co2,$c2,$driver,'TEST789'); $this->seedCredentials($co2,$c2,$v3,$d3);
        $this->assignment($co2,$b2['shipment_id'],$v3,$d3)->assertConflict();
        $this->assignment($co2,$b2['shipment_id'],$v3,$d2)->assertCreated();
    }
    public function test_database_exclusion_constraint_blocks_direct_overlapping_insert(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$v,$d]=$this->assets($co,$c); $this->seedCredentials($co,$c,$v,$d); $other=$this->another($s,$so,$c,$co); $this->login($c);
        $aid=$this->assignment($co,$b['shipment_id'],$v,$d)->assertCreated()->json('data.assignment_id');
        $copy=(array)DB::table('haulhub.assignments')->where('id',$aid)->first(); $copy['id']=(string)Str::uuid(); $copy['shipment_id']=$other['shipment_id'];
        try { DB::transaction(fn()=>DB::table('haulhub.assignments')->insert($copy)); $this->fail('Overlapping reservation accepted'); }
        catch(\Illuminate\Database\QueryException $e) { $this->assertSame('23P01',(string)$e->getCode()); }
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$other['shipment_id'],'status'=>'booked']);
    }
}
