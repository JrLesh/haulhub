<?php
namespace Tests\Feature;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubFinanceTest extends TestCase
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
    public function test_issue_requires_closed_shipment_and_independent_reviewer(): void {
        [$s,$so,$load,$c,$co,$b]=$this->booked(); [$a,$r,$p]=$this->financeUsers(); $this->login($a); $this->requestIssue($p,$b['booking_id'])->assertConflict();
        [$s,$so,$c,$co,$id]=$this->closed(); $this->login($a); $req=$this->requestIssue($p,$id)->assertCreated()->json('data.request_id'); $this->review($p,$req)->assertForbidden();
        $this->assertSame(0,DB::table('haulhub.invoices')->where('booking_id',$id)->count()); $this->login($r); $pair=$this->review($p,$req)->assertOk()->json('data.result');
        $this->assertDatabaseHas('haulhub.invoices',['id'=>$pair['receivable'],'freight_amount'=>'1000.10','platform_fee'=>'50.01','tax_amount'=>'0.00','total_amount'=>'1050.11']);
        $this->assertDatabaseHas('haulhub.invoices',['id'=>$pair['payable'],'total_amount'=>'1000.10']); $this->requestIssue($p,$id)->assertConflict();
    }
    
public function test_idempotent_proposal_and_approval_no_duplicate_invoices(): void
{
    $normalize = function (array $data) use (&$normalize): array {
        if (!array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $normalize($value);
            }
        }

        return $data;
    };

    [$s, $so, $c, $co, $b] = $this->closed();
    [$a, $r, $p] = $this->financeUsers();

    $this->login($a);
    $key = (string) Str::uuid();

    $first = $this->requestIssue($p, $b, $key)
        ->assertCreated()
        ->json('data');

    $replayed = $this->requestIssue($p, $b, $key)
        ->assertCreated()
        ->json('data');

    $this->assertSame(
        $normalize($first),
        $normalize($replayed)
    );

    $this->write(
        $this->base($p)."/bookings/$b/issue",
        ['reason' => 'Different payload'],
        $key
    )->assertConflict();

    $this->login($r);
    $key = (string) Str::uuid();

    $result = $this->review(
        $p, $first['request_id'], 'approved', $key
    )->assertOk()->json('data');

    $replayedResult = $this->review(
        $p, $first['request_id'], 'approved', $key
    )->assertOk()->json('data');

    $this->assertSame(
        $normalize($result),
        $normalize($replayedResult)
    );

    $this->review(
        $p, $first['request_id']
    )->assertConflict();

    $this->assertSame(
        2,
        DB::table('haulhub.invoices')
            ->where('booking_id', $b)
            ->count()
    );
}

    public function test_partial_payment_duplicate_reference_and_overallocation(): void {
        [$s,$so,$c,$co,$b]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $i=$this->issuePair($p,$b,$a,$r)['receivable'];
        $req=$this->payment($p,$i,'300.00',$a,'SYN-'.Str::uuid()); $this->login($r); $this->review($p,$req)->assertOk()->assertJsonPath('data.result.outstanding_amount','750.11');
        $ref=DB::table('haulhub.settlement_entries')->where('invoice_id',$i)->value('external_reference'); $dup=$this->payment($p,$i,'100.00',$a,strtolower($ref)); $this->login($r); $this->review($p,$dup)->assertConflict();
        $over=$this->payment($p,$i,'750.12',$a); $this->login($r); $this->review($p,$over)->assertConflict();
        $this->login($s); $this->getJson($this->invoiceUrl($so,$i))->assertOk()->assertJsonPath('data.status','part_paid')->assertJsonPath('data.outstanding_amount','750.11');
    }
    public function test_settlement_requires_receipt_and_reversal_order(): void {
        [$s,$so,$c,$co,$b]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $pair=$this->issuePair($p,$b,$a,$r); $ar=$pair['receivable']; $ap=$pair['payable'];
        $early=$this->payment($p,$ap,'1000.10',$a); $this->login($r); $this->review($p,$early)->assertConflict();
        $req=$this->payment($p,$ar,'1050.11',$a); $this->login($r); $arEntry=$this->review($p,$req)->assertOk()->json('data.result.entry_id');
        $apEntry=$this->review($p,$early)->assertOk()->json('data.result.entry_id');
        $rev=$this->propose($p,$ar,'reversals',['entry_id'=>$arEntry],$a); $this->login($r); $this->review($p,$rev)->assertConflict();
        $undo=$this->propose($p,$ap,'reversals',['entry_id'=>$apEntry],$a); $this->login($r); $this->review($p,$undo)->assertOk()->assertJsonPath('data.result.outstanding_amount','1000.10');
        $this->review($p,$rev)->assertOk()->assertJsonPath('data.result.outstanding_amount','1050.11');
    }
    public function test_credit_debit_and_immutable_original_invoice(): void {
        [$s,$so,$c,$co,$b]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $i=$this->issuePair($p,$b,$a,$r)['receivable'];
        $credit=$this->propose($p,$i,'adjustments',['kind'=>'credit','amount'=>'50.01'],$a); $this->login($r); $this->review($p,$credit)->assertOk()->assertJsonPath('data.result.outstanding_amount','1000.10');
        $debit=$this->propose($p,$i,'adjustments',['kind'=>'debit','amount'=>'10.00'],$a); $this->login($r); $this->review($p,$debit)->assertOk()->assertJsonPath('data.result.outstanding_amount','1010.10');
        $tooMuch=$this->propose($p,$i,'adjustments',['kind'=>'credit','amount'=>'1010.11'],$a); $this->login($r); $this->review($p,$tooMuch)->assertConflict();
        $this->assertDatabaseHas('haulhub.invoices',['id'=>$i,'total_amount'=>'1050.11']);
        try { DB::transaction(fn()=>DB::table('haulhub.invoices')->where('id',$i)->update(['freight_amount'=>'1.00'])); $this->fail('Invoice mutation should fail.'); } catch(\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
    }
    public function test_participant_and_broker_delegation_privacy(): void {
        [$s,$so,$c,$co,$b]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $pair=$this->issuePair($p,$b,$a,$r); $ar=$pair['receivable']; $ap=$pair['payable'];
        $this->login($s); $this->getJson($this->invoiceUrl($so,$ar))->assertOk(); $this->getJson($this->invoiceUrl($so,$ap))->assertNotFound(); $this->requestIssue($p,$b)->assertForbidden();
        $this->login($c); $this->getJson($this->invoiceUrl($co,$ap))->assertOk(); $this->getJson($this->invoiceUrl($co,$ar))->assertNotFound();
        $broker=$this->user(); $bo=$this->org($broker,'broker'); $this->login($broker); $url=$this->invoiceUrl($bo,$ar).'?client='.$so; $this->getJson($url)->assertForbidden();
        $this->login($s); $grant=$this->path($so).'/finance/delegations'; $d=['broker_org_id'=>$bo,'expires_at'=>$this->at(24)]; $this->write($grant,$d)->assertForbidden();
        DB::table('haulhub.organisation_owners')->insert(['org_id'=>$so,'membership_id'=>DB::table('haulhub.memberships')->where('org_id',$so)->where('user_id',$s->id)->value('id')]);
        $id=$this->write($grant,$d)->assertCreated()->json('data.delegation_id'); $this->login($broker); $this->getJson($url)->assertOk(); $this->getJson($this->invoiceUrl($bo,$ap).'?client='.$so)->assertNotFound(); $this->requestIssue($p,$b)->assertForbidden();
        $this->login($s); $this->write($grant."/$id/revoke")->assertOk(); $this->login($broker); $this->getJson($url)->assertForbidden();
    }
    public function test_delegation_expiry_preserves_supplied_sast_instant(): void {
        $shipper=$this->user(); $so=$this->org($shipper,'shipper');
        $broker=$this->user(); $bo=$this->org($broker,'broker');
        DB::table('haulhub.organisation_owners')->insert(['org_id'=>$so,'membership_id'=>DB::table('haulhub.memberships')->where('org_id',$so)->where('user_id',$shipper->id)->value('id')]);
        $this->login($shipper);
        $instant=now()->addDay()->utc()->startOfSecond();
        $sast=$instant->copy()->setTimezone('Africa/Johannesburg')->format('Y-m-d\TH:i:sP');
        $id=$this->write($this->path($so).'/finance/delegations',['broker_org_id'=>$bo,'expires_at'=>$sast])->assertCreated()->json('data.delegation_id');
        $stored=DB::table('haulhub.broker_delegations')->where('id',$id)->value('expires_at');
        $this->assertSame($instant->getTimestamp(),\Illuminate\Support\Carbon::parse($stored)->getTimestamp());
    }
    public function test_open_finance_dispute_and_revoked_reviewer_block_approval(): void {
        [$s,$so,$c,$co,$b,$shipment]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $this->login($a); $req=$this->requestIssue($p,$b)->assertCreated()->json('data.request_id');
        DB::table('haulhub.disputes')->insert(['shipment_id'=>$shipment,'raised_by'=>$s->id,'kind'=>'finance','reason'=>'Synthetic dispute']); $this->login($r); $this->review($p,$req)->assertConflict();
        $this->review($p,$req,'rejected')->assertOk(); $this->assertDatabaseHas('haulhub.finance_requests',['id'=>$req,'status'=>'rejected']);
        DB::table('haulhub.disputes')->where('shipment_id',$shipment)->update(['status'=>'resolved','resolution'=>'Synthetic resolution','resolved_at'=>now()]); $this->login($a); $req=$this->requestIssue($p,$b)->assertCreated()->json('data.request_id');
        DB::table('haulhub.memberships')->where('org_id',$p)->where('user_id',$r->id)->update(['status'=>'revoked']); $this->login($r); $this->review($p,$req)->assertForbidden();
    }
    public function test_forged_amounts_direct_db_balance_guard_and_reporting(): void {
        [$s,$so,$c,$co,$b]=$this->closed(); [$a,$r,$p]=$this->financeUsers(); $this->login($a); $this->write($this->base($p)."/bookings/$b/issue",['platform_fee'=>'0.00'])->assertUnprocessable();
        $i=$this->issuePair($p,$b,$a,$r)['receivable']; $this->getJson($this->base($p).'/report')->assertOk()->assertJsonCount(2,'data.balances');
        $this->write($this->base($p)."/invoices/$i/payments",['amount'=>1.23,'external_reference'=>'SYN','occurred_at'=>now()->format('Y-m-d\TH:i:sP')])->assertUnprocessable();
        try { DB::transaction(fn()=>DB::table('haulhub.settlement_entries')->insert(['invoice_id'=>$i,'kind'=>'payment','amount'=>'1050.12','recorded_by'=>$a->id,'approved_by'=>$r->id,'occurred_at'=>now()])); $this->fail('Over-allocation must fail.'); } catch(\Illuminate\Database\QueryException $e) { $this->assertSame('23514',(string)$e->getCode()); }
        $this->assertSame(0,DB::table('haulhub.settlement_entries')->where('invoice_id',$i)->count());
    }

    public function test_finance_only_reviewer_can_review_but_not_propose_or_administer(): void {
        [$s,$so,$c,$co,$b]=$this->closed();
        $a=$this->user(); $p=$this->org($a,'platform','administrator');
        $r=$this->user(); $this->member($r,$p,'financial_reviewer');
        $access=app(\App\Domain\Identity\AccessControl::class);
        $this->assertTrue($access->allows($r,$p,'finance.review'));
        foreach (['finance.propose','platform.access','command.manage','workspace.access'] as $permission) {
            $this->assertFalse($access->allows($r,$p,$permission));
        }
        $this->login($a); $req=$this->requestIssue($p,$b)->assertCreated()->json('data.request_id');
        $this->review($p,$req)->assertForbidden();
        $this->login($r); $this->getJson($this->base($p).'/requests')->assertOk();
        $this->getJson($this->base($p).'/report')->assertOk();
        $this->getJson('/api/v1/admin/command/'.$p.'/overview')->assertForbidden();
        $this->getJson('/api/v1/admin/verifications')->assertForbidden();
        $this->requestIssue($p,$b)->assertForbidden();
        $pair=$this->review($p,$req)->assertOk()->json('data.result');
        $this->getJson($this->base($p).'/invoices/'.$pair['receivable'])->assertOk();
        $this->write($this->base($p).'/invoices/'.$pair['receivable'].'/payments',[
            'amount'=>'10.00','external_reference'=>'SYN-DENIED','occurred_at'=>now()->subMinute()->format('Y-m-d\TH:i:sP')
        ])->assertForbidden();
        DB::table('haulhub.memberships')->where('org_id',$p)->where('user_id',$r->id)->update(['status'=>'revoked']);
        $this->getJson($this->base($p).'/report')->assertForbidden();
    }

    public function test_pending_issue_is_unique_across_actors_and_platforms_and_rejection_allows_retry(): void {
        [$s,$so,$c,$co,$b]=$this->closed(); [$a,$r,$p]=$this->financeUsers();
        $other=$this->user(); $otherPlatform=$this->org($other,'platform','administrator');
        $this->login($a); $key=(string)Str::uuid();
        $req=$this->requestIssue($p,$b,$key)->assertCreated()->json('data.request_id');
        $this->requestIssue($p,$b,$key)->assertCreated()->assertJsonPath('data.request_id',$req);
        $this->requestIssue($p,$b)->assertConflict()->assertJsonPath('error.message','An invoice issuance request is already pending for this booking.');
        $this->login($r); $this->requestIssue($p,$b)->assertConflict();
        $this->login($other); $this->requestIssue($otherPlatform,$b)->assertConflict();
        try {
            // Nested transaction creates a savepoint so the expected constraint failure does not poison the test transaction.
            DB::transaction(fn()=>DB::table('haulhub.finance_requests')->insert([
                'platform_org_id'=>$otherPlatform,'booking_id'=>$b,'kind'=>'issue',
                'payload'=>json_encode(['reason'=>'Synthetic duplicate'],JSON_THROW_ON_ERROR),'requested_by'=>$other->id,
            ]));
            $this->fail('Database must reject a second pending issuance request.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame('23505',(string)$e->getCode());
            $this->assertStringContainsString('ux_finance_pending_issue_booking',$e->getMessage());
        }
        $this->assertSame(1,DB::table('haulhub.finance_requests')->where('booking_id',$b)->where('kind','issue')->where('status','pending')->count());
        $this->login($r); $this->review($p,$req,'rejected')->assertOk();
        $this->login($a); $next=$this->requestIssue($p,$b)->assertCreated()->json('data.request_id');
        $this->assertNotSame($req,$next);
        $this->login($r); $this->review($p,$next)->assertOk();
        $this->login($a); $this->requestIssue($p,$b)->assertConflict()->assertJsonPath('error.message','Invoice records already exist.');
        $this->assertDatabaseHas('haulhub.finance_requests',['id'=>$req,'status'=>'rejected']);
        $this->assertDatabaseHas('haulhub.finance_requests',['id'=>$next,'status'=>'approved']);
        $this->assertSame(2,DB::table('haulhub.invoices')->where('booking_id',$b)->count());
        $this->assertSame(0,DB::table('haulhub.finance_requests')->where('booking_id',$b)->where('kind','issue')->where('status','pending')->count());
    }
}
