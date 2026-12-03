<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubBookingTest extends TestCase
{
    private bool $transactionStarted=false;
    protected function setUp(): void {
        parent::setUp();
        if(config('database.default')!=='pgsql' || DB::connection()->getDatabaseName()!=='haulhub_test' || DB::selectOne('SELECT current_database() AS name')->name!=='haulhub_test') throw new \RuntimeException('Use isolated PostgreSQL haulhub_test only.');
        config(['session.driver'=>'array','cache.default'=>'array','mail.default'=>'array']);
        DB::beginTransaction(); $this->transactionStarted=true;
    }
    protected function tearDown(): void { try { if($this->transactionStarted) DB::rollBack(); } finally { parent::tearDown(); } }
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
        DB::table('haulhub.verification_records')->insert(['org_id'=>$org,'status'=>'approved','reviewed_by'=>$reviewer->id,'reviewed_at'=>now()->subMinute(),'reason'=>'Synthetic approval','expires_at'=>now()->addDay()]);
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
    public function test_atomic_award_and_competing_offer_closure(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready();
        $other=$this->user(); $oc=$this->org($other,'carrier'); $this->approve($oc,$s); $this->login($other); $loser=$this->submit($oc,$load,$this->offer('2000.00'));
        $this->login($s); $data=$this->accept($so,$load,$bid)->assertCreated()->assertJsonPath('data.status','booked')->assertJsonPath('data.total_amount','1050.11')->assertJsonPath('data.rounding_policy','demo-5pct-zero-tax-v1')->json('data');
        $this->assertDatabaseHas('haulhub.bookings',['id'=>$data['booking_id'],'load_id'=>$load,'accepted_by'=>$s->id,'freight_amount'=>'1000.10','terms_snapshot'=>'Synthetic general freight terms']);
        $this->assertDatabaseHas('haulhub.shipments',['id'=>$data['shipment_id'],'booking_id'=>$data['booking_id'],'carrier_org_id'=>$co,'status'=>'booked','version'=>1]);
        $this->assertDatabaseHas('haulhub.loads',['id'=>$load,'status'=>'booked','version'=>3]);
        $this->assertDatabaseHas('haulhub.bid_versions',['bid_id'=>$bid,'status'=>'accepted']);
        $this->assertDatabaseHas('haulhub.bid_versions',['bid_id'=>$loser,'status'=>'rejected']);
        $this->assertDatabaseHas('haulhub.audit_events',['resource_id'=>$data['booking_id'],'action'=>'booking.created']);
        $this->accept($so,$load,$loser)->assertConflict();
        $this->assertSame(1,DB::table('haulhub.bookings')->where('load_id',$load)->count());
        $this->login($c); $this->getJson($this->path($co).'/marketplace/loads/'.$load)->assertNotFound();
    }
    public function test_idempotent_retry_and_payload_conflict(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready(); $key=(string)Str::uuid();
        $data=$this->accept($so,$load,$bid,$key)->assertCreated()->json('data');
        $this->assertEquals($data,$this->accept($so,$load,$bid,$key)->assertCreated()->json('data'));
        $this->accept($so,$load,$bid,$key,['revision'=>2])->assertConflict();
        $this->accept($so,$load,$bid)->assertConflict();
        $this->assertSame(1,DB::table('haulhub.bookings')->where('load_id',$load)->count());
        $this->assertSame(1,DB::table('haulhub.idempotency_keys')->where('org_id',$so)->where('operation','booking.accept')->count());
    }
    public function test_authorisation_and_cross_tenant_privacy(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready(); $other=$this->org($s);
        $this->accept($other,$load,$bid)->assertNotFound();
        $this->login($c); $this->accept($co,$load,$bid)->assertForbidden();
        $this->login($s); $id=$this->accept($so,$load,$bid)->assertCreated()->json('data.booking_id');
        $this->getJson($this->path($other)."/bookings/$id")->assertNotFound();
        $this->getJson($this->path($other).'/bookings')->assertOk()->assertJsonCount(0,'data.bookings');
        $this->getJson($this->path($so)."/bookings/$id")->assertOk()->assertJsonMissing(['address'=>'Synthetic pickup secret']);
        $this->login($c); $this->getJson($this->path($co)."/bookings/$id")->assertOk()->assertJsonPath('data.booking_id',$id)->assertJsonMissing(['address'=>'Synthetic pickup secret']);
        $unrelated=$this->org($c,'carrier'); $this->getJson($this->path($unrelated)."/bookings/$id")->assertNotFound();
        DB::table('haulhub.memberships')->where('org_id',$co)->where('user_id',$c->id)->update(['status'=>'revoked']);
        $this->getJson($this->path($co)."/bookings/$id")->assertForbidden();
    }
    public function test_stale_counteroffer_and_forged_commercial_fields_rejected(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready();
        $this->postJson($this->award($so,$load,$bid),['revision'=>1,'load_version'=>2])->assertUnprocessable();
        $this->accept($so,$load,$bid,null,['total_amount'=>'0.01'])->assertUnprocessable();
        $this->accept($so,$load,$bid,null,['load_version'=>1])->assertConflict();
        $this->postJson($this->quotes($so,$load)."/$bid/revisions",$this->offer('900.00')+['revision'=>1])->assertCreated();
        $this->accept($so,$load,$bid)->assertConflict();
        $this->accept($so,$load,$bid,null,['revision'=>2])->assertConflict();
        $this->login($c); $this->postJson($this->quotes($co,$load)."/$bid/revisions",$this->offer('900.00')+['revision'=>2])->assertCreated();
        $this->login($s); $this->accept($so,$load,$bid,null,['revision'=>3])->assertCreated()->assertJsonPath('data.total_amount','945.00');
    }
    public function test_expiry_and_carrier_suspension_block_award(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready();
        DB::table('haulhub.organisations')->where('id',$co)->update(['status'=>'suspended']);
        $this->accept($so,$load,$bid)->assertForbidden();
        DB::table('haulhub.organisations')->where('id',$co)->update(['status'=>'active']);
        $this->travel(13)->hours();
        try { $this->accept($so,$load,$bid)->assertConflict(); } finally { $this->travelBack(); }
        $this->assertSame(0,DB::table('haulhub.bookings')->where('load_id',$load)->count());
    }
    public function test_shipment_insert_failure_rolls_back_entire_award(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready();
        // DDL and synthetic fixtures are in the outer test transaction, so this trigger is removed on teardown.
        $fn='hh_test_failure_'.str_replace('-','',(string)Str::uuid());
        DB::unprepared("CREATE FUNCTION haulhub.$fn() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Synthetic shipment failure'; END; $$;");
        DB::unprepared("CREATE TRIGGER $fn BEFORE INSERT ON haulhub.shipments FOR EACH ROW EXECUTE FUNCTION haulhub.$fn();");
        $this->accept($so,$load,$bid)->assertStatus(500);
        $this->assertSame(0,DB::table('haulhub.bookings')->where('load_id',$load)->count());
        $this->assertDatabaseHas('haulhub.loads',['id'=>$load,'status'=>'published','version'=>2]);
        $this->assertDatabaseHas('haulhub.bid_versions',['bid_id'=>$bid,'status'=>'submitted']);
        $this->assertSame(0,DB::table('haulhub.idempotency_keys')->where('org_id',$so)->where('operation','booking.accept')->count());
        $this->assertSame(0,DB::table('haulhub.audit_events')->where('org_id',$so)->where('action','booking.created')->count());
    }
    public function test_unassigned_cancellation_preserves_award_and_history(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready(); $data=$this->accept($so,$load,$bid)->assertCreated()->json('data'); $id=$data['booking_id']; $url=$this->path($so)."/bookings/$id/cancel";
        $this->login($c); $this->postJson($this->path($co)."/bookings/$id/cancel",['version'=>1,'reason'=>'Synthetic'])->assertForbidden();
        $this->login($s); $this->postJson($url,['version'=>2,'reason'=>'Synthetic'])->assertConflict();
        $this->postJson($url,['version'=>1,'reason'=>'Synthetic cancellation'])->assertOk()->assertJsonPath('data.status','cancelled')->assertJsonPath('data.version',2)->assertJsonPath('data.total_amount','1050.11');
        $this->assertDatabaseHas('haulhub.loads',['id'=>$load,'status'=>'cancelled']);
        $this->assertDatabaseHas('haulhub.bid_versions',['bid_id'=>$bid,'status'=>'accepted']);
        $this->assertDatabaseHas('haulhub.shipment_events',['shipment_id'=>$data['shipment_id'],'event_type'=>'cancel','from_status'=>'booked','to_status'=>'cancelled','reason'=>'Synthetic cancellation']);
        $this->assertDatabaseHas('haulhub.bookings',['id'=>$id]);
        $this->postJson($url,['version'=>2,'reason'=>'Again'])->assertConflict();
        $this->accept($so,$load,$bid)->assertConflict();
    }
    public function test_assigned_or_collected_shipments_cannot_be_cancelled(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready(); $data=$this->accept($so,$load,$bid)->assertCreated()->json('data');
        $url=$this->path($so).'/bookings/'.$data['booking_id'].'/cancel';
        foreach(['assigned','collected'] as $status) {
            DB::table('haulhub.shipments')->where('id',$data['shipment_id'])->update(['status'=>$status,'version'=>2]);
            $this->postJson($url,['version'=>2,'reason'=>'Synthetic'])->assertConflict();
        }
        $this->assertDatabaseHas('haulhub.loads',['id'=>$load,'status'=>'booked']);
    }
    public function test_database_rejects_forged_snapshot_and_immutable_booking_mutation(): void {
        [$s,$so,$load,$c,$co,$bid]=$this->ready(); $v=DB::table('haulhub.bid_versions')->where('bid_id',$bid)->first();
        try {
            DB::transaction(fn()=>DB::table('haulhub.bookings')->insert(['load_id'=>$load,'shipper_org_id'=>$so,'carrier_org_id'=>$co,'bid_id'=>$bid,'bid_version_id'=>$v->id,'accepted_by'=>$s->id,'freight_amount'=>$v->freight_amount,'platform_fee'=>$v->platform_fee,'tax_amount'=>$v->tax_amount,'currency'=>$v->currency,'terms_snapshot'=>$v->terms,'rounding_policy'=>'forged']));
            $this->fail('Forged policy accepted');
        } catch(\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
        $id=$this->accept($so,$load,$bid)->assertCreated()->json('data.booking_id');
        try {
            DB::transaction(fn()=>DB::table('haulhub.bookings')->where('id',$id)->update(['freight_amount'=>'0.01']));
            $this->fail('Booking mutation accepted');
        } catch(\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
        $this->assertDatabaseHas('haulhub.bookings',['id'=>$id,'freight_amount'=>'1000.10']);
    }
}
