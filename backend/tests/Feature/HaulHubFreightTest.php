<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubFreightTest extends TestCase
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
    public function test_authentication_and_role_scope(): void {
        $u=$this->user(); $o=$this->org($u); $path=$this->path($o).'/loads';
        $this->getJson($path)->assertUnauthorized(); $this->login($this->user()); $this->getJson($path)->assertForbidden();
        $this->login($u); $carrier=$this->org($u,'carrier'); $this->postJson($this->path($carrier).'/loads',$this->payload())->assertForbidden();
    }
    public function test_create_is_atomic_and_idempotent(): void {
        $u=$this->user(); $this->login($u); $o=$this->org($u); $path=$this->path($o).'/loads'; $d=$this->payload(); $headers=['Idempotency-Key'=>(string)Str::uuid()];
        $this->postJson($path,$d)->assertUnprocessable();
        $id=$this->postJson($path,$d,$headers)->assertCreated()->assertJsonPath('data.version',1)->json('data.load_id');
        $this->postJson($path,$d,$headers)->assertCreated()->assertJsonPath('data.load_id',$id);
        $d['weight_kg']=1001; $this->postJson($path,$d,$headers)->assertConflict();
        $this->assertSame(1,DB::table('haulhub.loads')->where('shipper_org_id',$o)->count());
        $this->assertSame(2,DB::table('haulhub.load_stops')->where('load_id',$id)->count());
        $this->assertDatabaseHas('haulhub.audit_events',['org_id'=>$o,'action'=>'freight.created','resource_id'=>$id]);
    }
    public function test_invalid_windows_and_forged_fields_rejected(): void {
        $u=$this->user(); $this->login($u); $o=$this->org($u); $path=$this->path($o).'/loads'; $h=['Idempotency-Key'=>(string)Str::uuid()];
        $d=$this->payload(); $d['delivery']['window_start']=$this->at(49); $this->postJson($path,$d,$h)->assertUnprocessable();
        $d=$this->payload(); $d['shipper_org_id']=(string)Str::uuid(); $this->postJson($path,$d,$h)->assertUnprocessable();
        $d=$this->payload(); $d['weight_kg']=34001; $this->postJson($path,$d,$h)->assertUnprocessable();
        $this->assertSame(0,DB::table('haulhub.loads')->where('shipper_org_id',$o)->count());
    }
    public function test_draft_edits_are_versioned_and_published_loads_are_immutable(): void {
        $u=$this->user(); $this->login($u); $o=$this->org($u); $id=$this->draft($o); $path=$this->path($o)."/loads/$id";
        $d=$this->payload()+['version'=>1]; $d['weight_kg']=2000;
        $this->putJson($path,$d)->assertOk()->assertJsonPath('data.version',2);
        $this->putJson($path,$d)->assertConflict();
        $this->postJson($path.'/publish',['version'=>2,'expires_at'=>$this->at(60)])->assertUnprocessable();
        $this->publish($o,$id,2); $d['version']=3; $this->putJson($path,$d)->assertConflict();
        $this->postJson($path.'/publish',['version'=>3,'expires_at'=>$this->at(24)])->assertConflict();
    }
    public function test_shipper_tenant_isolation_and_revocation(): void {
        $u=$this->user(); $this->login($u); $o=$this->org($u); $id=$this->draft($o); $other=$this->org($u);
        $this->getJson($this->path($other)."/loads/$id")->assertNotFound();
        $this->getJson($this->path($other).'/loads')->assertOk()->assertJsonPath('data.total',0);
        $this->getJson($this->path($o)."/loads/$id")->assertOk()->assertJsonPath('data.stops.0.address','Synthetic pickup secret');
        DB::table('haulhub.memberships')->where('org_id',$o)->where('user_id',$u->id)->update(['status'=>'revoked']);
        $this->getJson($this->path($o)."/loads/$id")->assertForbidden();
    }
    public function test_marketplace_eligibility_filters_and_private_fields(): void {
        $u=$this->user(); $this->login($u); $o=$this->org($u); $id=$this->draft($o); $this->publish($o,$id);
        $carrier=$this->user(); $this->login($carrier); $c=$this->org($carrier,'carrier'); $path=$this->path($c).'/marketplace/loads';
        $this->getJson($path)->assertForbidden(); $this->approve($c,$u);
        $this->getJson($path.'?pickup_city=midrand&equipment_type=Flatbed&max_weight_kg=1000')->assertOk()->assertJsonFragment(['id'=>$id]);
        $this->getJson($path.'?max_weight_kg=999')->assertOk()->assertJsonMissing(['id'=>$id]);
        $this->getJson($path."/$id")->assertOk()->assertJsonPath('data.id',$id)->assertJsonMissingPath('data.address')->assertJsonMissingPath('data.cargo_description')->assertJsonMissingPath('data.stops')->assertDontSee('Synthetic pickup secret')->assertDontSee('Synthetic private contact');
        $driver=$this->org($carrier,'carrier','driver'); $this->approve($driver,$u); $this->getJson($this->path($driver).'/marketplace/loads')->assertForbidden();
        DB::table('haulhub.organisations')->where('id',$c)->update(['status'=>'suspended']); $this->getJson($path)->assertForbidden();
    }
    public function test_expired_cancelled_and_suspended_shipper_loads_are_hidden(): void {
        $u=$this->user(); $this->login($u); $o=$this->org($u); $id=$this->draft($o); $this->publish($o,$id);
        $expired=$this->draft($o); $this->publish($o,$expired); $cancelled=$this->draft($o); $this->publish($o,$cancelled);
        DB::table('haulhub.loads')->where('id',$expired)->update(['published_at'=>now()->subDays(2),'expires_at'=>now()->subDay()]);
        $this->getJson($this->path($o)."/loads/$expired")->assertOk()->assertJsonPath('data.status','expired');
        $this->postJson($this->path($o)."/loads/$cancelled/cancel",['version'=>2,'reason'=>'Synthetic cancellation'])->assertOk()->assertJsonPath('data.status','cancelled');
        $carrier=$this->user(); $this->login($carrier); $c=$this->org($carrier,'carrier'); $this->approve($c,$u); $path=$this->path($c).'/marketplace/loads';
        $this->getJson($path."/$expired")->assertNotFound(); $this->getJson($path."/$cancelled")->assertNotFound(); $this->getJson($path."/$id")->assertOk();
        DB::table('haulhub.organisations')->where('id',$o)->update(['status'=>'suspended']); $this->getJson($path."/$id")->assertNotFound();
    }
    public function test_cancellation_rejects_load_with_existing_bid(): void {
        $u=$this->user(); $this->login($u); $o=$this->org($u); $id=$this->draft($o); $this->publish($o,$id); $carrier=$this->org($this->user(),'carrier');
        DB::table('haulhub.bids')->insert(['load_id'=>$id,'carrier_org_id'=>$carrier]);
        $this->postJson($this->path($o)."/loads/$id/cancel",['version'=>2,'reason'=>'Synthetic cancellation'])->assertConflict();
        $this->assertDatabaseHas('haulhub.loads',['id'=>$id,'status'=>'published','version'=>2]);
    }
}
