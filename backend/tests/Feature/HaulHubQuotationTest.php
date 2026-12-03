<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubQuotationTest extends TestCase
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
    public function test_access_and_unverified_carrier_rejected(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($s);
        $this->postJson($this->quotes($so,$load),$this->offer())->assertForbidden();
        $this->login($c); $unverified=$this->org($c,'carrier');
        $this->postJson($this->quotes($unverified,$load),$this->offer())->assertForbidden();
        $driver=$this->org($c,'carrier','driver'); $this->approve($driver,$s);
        $this->postJson($this->quotes($driver,$load),$this->offer())->assertForbidden();
        $this->getJson($this->quotes($so,$load))->assertForbidden();
    }
    public function test_precise_money_and_duplicate_thread_prevention(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $url=$this->quotes($co,$load);
        $bid=$this->postJson($url,$this->offer())->assertCreated()->assertJsonPath('data.freight_amount','1000.10')->assertJsonPath('data.platform_fee','50.01')->assertJsonPath('data.tax_amount','0.00')->assertJsonPath('data.total_amount','1050.11')->assertJsonPath('data.pricing_policy','demo-5pct-zero-tax-v1')->json('data.bid_id');
        $this->postJson($url,$this->offer())->assertConflict();
        $this->assertSame(1,DB::table('haulhub.bids')->where('load_id',$load)->count());
        $this->assertSame(1,DB::table('haulhub.bid_versions')->where('bid_id',$bid)->count());
        $this->assertDatabaseHas('haulhub.audit_events',['org_id'=>$co,'action'=>'quotation.submitted']);
    }
    public function test_invalid_amounts_forged_totals_and_expiry_rollback(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $url=$this->quotes($co,$load);
        foreach(['0.00','-1.00','1.001','1e3','100000000.00'] as $amount) $this->postJson($url,$this->offer($amount))->assertUnprocessable();
        $this->postJson($url,$this->offer()+['platform_fee'=>'0.00'])->assertUnprocessable();
        $this->postJson($url,array_replace($this->offer(),['expires_at'=>$this->at(25)]))->assertUnprocessable();
        $this->assertSame(0,DB::table('haulhub.bids')->where('load_id',$load)->count());
    }
    public function test_counteroffer_revision_and_stale_write_rejection(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $bid=$this->submit($co,$load);
        $this->login($s); $url=$this->quotes($so,$load)."/$bid/revisions";
        $this->postJson($url,$this->offer('900.00')+['revision'=>1])->assertCreated()->assertJsonPath('data.revision',2)->assertJsonPath('data.proposer_side','shipper')->assertJsonPath('data.is_carrier_offer',false);
        $this->postJson($url,$this->offer('800.00')+['revision'=>1])->assertConflict();
        $this->postJson($url,$this->offer('800.00')+['revision'=>2])->assertConflict();
        $this->login($c); $this->postJson($this->quotes($co,$load)."/$bid/revisions",$this->offer('900.00')+['revision'=>2])->assertCreated()->assertJsonPath('data.revision',3)->assertJsonPath('data.proposer_side','carrier');
        $this->assertDatabaseHas('haulhub.bid_versions',['bid_id'=>$bid,'revision'=>1,'freight_amount'=>'1000.10','status'=>'superseded']);
        $this->assertDatabaseHas('haulhub.bid_versions',['bid_id'=>$bid,'revision'=>2,'status'=>'superseded']);
        $this->assertSame(0,DB::table('haulhub.bookings')->where('load_id',$load)->count());
    }
    public function test_competitor_and_cross_tenant_privacy(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $a=$this->submit($co,$load);
        $other=$this->user(); $oc=$this->org($other,'carrier'); $this->approve($oc,$s); $this->login($other); $b=$this->submit($oc,$load,$this->offer('2000.00'));
        $this->getJson($this->quotes($oc,$load))->assertOk()->assertJsonCount(1,'data.bids')->assertJsonPath('data.bids.0.bid_id',$b)->assertJsonMissing(['bid_id'=>$a]);
        $this->getJson($this->quotes($oc,$load)."/$a")->assertNotFound();
        $this->postJson($this->quotes($oc,$load)."/$a/revisions",$this->offer()+['revision'=>1])->assertNotFound();
        $this->login($s); $this->getJson($this->quotes($so,$load))->assertOk()->assertJsonCount(2,'data.bids');
        $unrelated=$this->org($s); $this->getJson($this->quotes($unrelated,$load)."/$a")->assertNotFound();
    }
    public function test_expiry_and_suspension_prevent_negotiation(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $bid=$this->submit($co,$load);
        DB::table('haulhub.organisations')->where('id',$co)->update(['status'=>'suspended']);
        $this->login($s); $this->postJson($this->quotes($so,$load)."/$bid/revisions",$this->offer()+['revision'=>1])->assertForbidden();
        DB::table('haulhub.organisations')->where('id',$co)->update(['status'=>'active']);
        $this->travel(13)->hours();
        try {
            $this->getJson($this->quotes($so,$load))->assertOk()->assertJsonPath('data.bids.0.latest.status','expired');
            $this->postJson($this->quotes($so,$load)."/$bid/revisions",$this->offer()+['revision'=>1])->assertConflict();
        } finally { $this->travelBack(); }
    }
    public function test_reject_and_withdraw_are_terminal(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $bid=$this->submit($co,$load);
        $this->postJson($this->quotes($co,$load)."/$bid/reject",['revision'=>1,'reason'=>'Synthetic'])->assertForbidden();
        $this->postJson($this->quotes($co,$load)."/$bid/withdraw",['revision'=>1,'reason'=>'Synthetic'])->assertOk()->assertJsonPath('data.status','withdrawn');
        $this->postJson($this->quotes($co,$load)."/$bid/revisions",$this->offer()+['revision'=>1])->assertConflict();
        $other=$this->user(); $oc=$this->org($other,'carrier'); $this->approve($oc,$s); $this->login($other); $b=$this->submit($oc,$load);
        $this->login($s); $this->postJson($this->quotes($so,$load)."/$b/reject",['revision'=>1,'reason'=>'Synthetic'])->assertOk()->assertJsonPath('data.status','rejected');
    }
    public function test_database_blocks_booking_of_shipper_counteroffer(): void {
        [$s,$so,$load,$c,$co]=$this->setupMarket(); $this->login($c); $bid=$this->submit($co,$load); $this->login($s);
        $this->postJson($this->quotes($so,$load)."/$bid/revisions",$this->offer('900.00')+['revision'=>1])->assertCreated();
        $v=DB::table('haulhub.bid_versions')->where('bid_id',$bid)->where('revision',2)->first();
        try {
            DB::transaction(fn()=>DB::table('haulhub.bookings')->insert(['load_id'=>$load,'shipper_org_id'=>$so,'carrier_org_id'=>$co,'bid_id'=>$bid,'bid_version_id'=>$v->id,'accepted_by'=>$s->id,'freight_amount'=>$v->freight_amount,'platform_fee'=>$v->platform_fee,'tax_amount'=>$v->tax_amount,'currency'=>$v->currency,'terms_snapshot'=>$v->terms,'rounding_policy'=>$v->pricing_policy]));
            $this->fail('A shipper counteroffer must not be bookable.');
        } catch (\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); $this->assertStringContainsString('valid matching carrier offer',$e->getMessage()); }
        $this->assertSame(0,DB::table('haulhub.bookings')->where('load_id',$load)->count());
    }
}
