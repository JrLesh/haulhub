<?php
namespace Tests\Feature;
use App\Domain\Organisations\OrganisationService;
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{DB,Hash,Mail};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubOrganisationTest extends TestCase
{
    private bool $transactionStarted=false;
    private array $files=[];
    protected function setUp(): void {
        parent::setUp();
        if(config('database.default')!=='pgsql' || DB::connection()->getDatabaseName()!=='haulhub_test' || DB::selectOne('SELECT current_database() AS name')->name!=='haulhub_test') throw new \RuntimeException('Use isolated PostgreSQL haulhub_test only.');
        config(['session.driver'=>'array','cache.default'=>'array','mail.default'=>'array']);
        DB::beginTransaction(); $this->transactionStarted=true;
    }
    protected function tearDown(): void {
        try { foreach($this->files as $key) app(OrganisationService::class)->disk()->delete($key); }
        finally { if($this->transactionStarted) DB::rollBack(); parent::tearDown(); }
    }
    private function user(bool $verified=true): HaulHubUser {
        $u=HaulHubUser::create(['email'=>Str::uuid().'@example.test','full_name'=>'Synthetic','password_hash'=>Hash::make('ExamplePassword123!')]);
        if($verified) $u->forceFill(['email_verified_at'=>now()])->save(); return $u->fresh();
    }
    private function login(HaulHubUser $u): void { $this->actingAs($u,'web')->withSession(['haulhub_password_fingerprint'=>hash('sha256',$u->password_hash)]); }
    private function company(string $kind='carrier'): string { return $this->postJson('/api/v1/organisations',['name'=>'Synthetic company','kind'=>$kind])->assertCreated()->json('data.organisation_id'); }
    private function admin(): HaulHubUser {
        $u=$this->user(); $o=(string)Str::uuid(); $m=(string)Str::uuid();
        DB::table('haulhub.organisations')->insert(['id'=>$o,'name'=>'Synthetic platform','kind'=>'platform']);
        DB::table('haulhub.memberships')->insert(['id'=>$m,'user_id'=>$u->id,'org_id'=>$o]);
        DB::table('haulhub.membership_roles')->insert(['membership_id'=>$m,'role_id'=>DB::table('haulhub.roles')->where('code','administrator')->value('id')]); return $u;
    }
    private function doc(string $org,HaulHubUser $u,string $state='quarantined'): string {
        $id=(string)Str::uuid(); $key=$org.'/'.$id; $contents='Synthetic file fixture';
        $this->files[]=$key; app(OrganisationService::class)->disk()->put($key,$contents);
        DB::table('haulhub.documents')->insert(['id'=>$id,'owner_org_id'=>$org,'uploaded_by'=>$u->id,'storage_key'=>$key,'mime_type'=>'application/pdf','size_bytes'=>strlen($contents),'sha256'=>hash('sha256',$contents),'scan_state'=>$state,'scanned_at'=>$state==='quarantined'?null:now()]); return $id;
    }
    public function test_only_verified_accounts_can_create_non_platform_organisations(): void {
        $this->postJson('/api/v1/organisations',['name'=>'Synthetic','kind'=>'carrier'])->assertUnauthorized();
        $this->login($this->user(false)); $this->postJson('/api/v1/organisations',['name'=>'Synthetic','kind'=>'carrier'])->assertForbidden();
        $u=$this->user(); $this->login($u); $this->postJson('/api/v1/organisations',['name'=>'Synthetic','kind'=>'platform'])->assertUnprocessable();
        $org=$this->company(); $this->assertDatabaseHas('haulhub.organisation_owners',['org_id'=>$org]); $this->assertFalse(app(OrganisationService::class)->eligible($org));
    }
    public function test_owner_isolation_and_no_owner_revocation(): void {
        $owner=$this->user(); $this->login($owner); $org=$this->company(); $m=DB::table('haulhub.organisation_owners')->where('org_id',$org)->value('membership_id');
        $this->deleteJson("/api/v1/organisations/$org/members/$m")->assertConflict();
        $this->login($this->user()); $this->getJson("/api/v1/organisations/$org")->assertForbidden(); $this->getJson("/api/v1/organisations/$org/members")->assertForbidden();
    }
    public function test_invitation_email_binding_one_use_and_member_revocation(): void {
        $owner=$this->user(); $member=$this->user(); $this->login($owner); $org=$this->company();
        $this->postJson("/api/v1/organisations/$org/invitations",['email'=>$member->email,'role'=>'administrator'])->assertUnprocessable();
        // Use fixture token to exercise acceptance independently of mail transport.
        $token=bin2hex(random_bytes(32)); $i=(string)Str::uuid();
        DB::table('haulhub.invitations')->insert(['id'=>$i,'org_id'=>$org,'email'=>$member->email,'role_id'=>DB::table('haulhub.roles')->where('code','driver')->value('id'),'invited_by'=>$owner->id,'token_hash'=>hash('sha256',$token),'expires_at'=>now()->addDay()]);
        $this->login($this->user()); $this->postJson("/api/v1/invitations/$i/accept",['token'=>$token])->assertForbidden();
        $this->login($member); $m=$this->postJson("/api/v1/invitations/$i/accept",['token'=>$token])->assertCreated()->json('data.membership_id');
        $this->postJson("/api/v1/invitations/$i/accept",['token'=>$token])->assertForbidden();
        $this->postJson("/api/v1/organisations/$org/invitations",['email'=>$owner->email,'role'=>'driver'])->assertForbidden();
        $this->login($owner); $this->deleteJson("/api/v1/organisations/$org/members/$m")->assertOk();
        $this->login($member); $this->getJson("/api/v1/organisations/$org")->assertForbidden();
    }
    public function test_cross_tenant_documents_and_unscanned_approval_denied(): void {
        $owner=$this->user(); $this->login($owner); $org=$this->company(); $other=$this->company();
        $foreign=$this->doc($other,$owner); $doc=$this->doc($org,$owner);
        $this->postJson("/api/v1/organisations/$org/verifications",['document_ids'=>[$foreign]])->assertUnprocessable();
        $v=$this->postJson("/api/v1/organisations/$org/verifications",['document_ids'=>[$doc]])->assertCreated()->json('data.verification_id');
        $this->postJson("/api/v1/organisations/$org/verifications",['document_ids'=>[$doc]])->assertConflict();
        $url="/api/v1/admin/organisations/$org/verifications/$v/review"; $payload=['decision'=>'approved','reason'=>'Synthetic review','valid_days'=>30];
        $this->postJson($url,$payload)->assertForbidden();
        $this->login($this->admin()); $this->postJson($url,$payload)->assertConflict();
        $this->getJson("/api/v1/admin/organisations/$org/documents/$doc/download")->assertNotFound();
    }
    public function test_clean_evidence_approval_and_suspension_change_eligibility(): void {
        $owner=$this->user(); $this->login($owner); $org=$this->company(); $doc=$this->doc($org,$owner,'clean');
        $v=$this->postJson("/api/v1/organisations/$org/verifications",['document_ids'=>[$doc]])->assertCreated()->json('data.verification_id');
        $this->login($this->admin()); $this->postJson("/api/v1/admin/organisations/$org/verifications/$v/review",['decision'=>'approved','reason'=>'Synthetic review','valid_days'=>30])->assertOk();
        $this->assertTrue(app(OrganisationService::class)->eligible($org));
        $this->postJson("/api/v1/admin/organisations/$org/suspend",['reason'=>'Synthetic suspension'])->assertOk();
        $this->assertFalse(app(OrganisationService::class)->eligible($org));
        $this->login($owner); $this->getJson("/api/v1/organisations/$org")->assertForbidden();
    }
    public function test_upload_is_quarantined_and_private(): void {
        $u=$this->user(); $this->login($u); $org=$this->company();
        $bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII=');
        $file=\Illuminate\Http\UploadedFile::fake()->createWithContent('synthetic.png',$bytes);
        $id=$this->post("/api/v1/organisations/$org/documents",['document'=>$file],['Accept'=>'application/json'])->assertCreated()->assertJsonPath('data.scan_state','quarantined')->json('data.document_id');
        $key=$org.'/'.$id; $this->files[]=$key;
        $this->assertTrue(app(OrganisationService::class)->disk()->exists($key));
        $this->assertDatabaseHas('haulhub.documents',['id'=>$id,'scan_state'=>'quarantined','sha256'=>hash('sha256',$bytes)]);
        $this->getJson("/api/v1/admin/organisations/$org/documents/$id/download")->assertForbidden();
    }
    public function test_compliance_evidence_purpose_and_integrity(): void {
        $owner=$this->user(); $this->login($owner); $org=$this->company();
        $pod=$this->doc($org,$owner,'clean');
        DB::table('haulhub.documents')->where('id',$pod)->update(['storage_key'=>'pod/'.Str::uuid().'/'.$pod]);
        $this->postJson("/api/v1/organisations/$org/verifications",['document_ids'=>[$pod]])->assertUnprocessable();
        $doc=$this->doc($org,$owner,'clean');
        $v=$this->postJson("/api/v1/organisations/$org/verifications",['document_ids'=>[$doc]])->assertCreated()->json('data.verification_id');
        $this->login($this->admin());
        $this->getJson("/api/v1/admin/organisations/$org/documents/$pod/download")->assertNotFound();
        $url="/api/v1/admin/organisations/$org/documents/$doc/download";
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options','nosniff')->assertHeader('Referrer-Policy','no-referrer');
        DB::table('haulhub.documents')->where('id',$doc)->increment('size_bytes');
        $this->getJson($url)->assertConflict();
        $this->postJson("/api/v1/admin/organisations/$org/verifications/$v/review",['decision'=>'approved','reason'=>'Synthetic review','valid_days'=>30])->assertConflict();
        $this->assertDatabaseHas('haulhub.verification_records',['id'=>$v,'status'=>'pending']);
    }
    public function test_invitation_issuance_stores_hash_not_plaintext(): void {
        $u=$this->user(); $this->login($u); $org=$this->company(); $email=Str::uuid().'@example.test';
        $id=$this->postJson("/api/v1/organisations/$org/invitations",['email'=>$email,'role'=>'driver'])->assertStatus(202)->assertJsonMissingPath('data.token')->json('data.invitation_id');
        $i=DB::table('haulhub.invitations')->where('id',$id)->first();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/',$i->token_hash);
        $this->assertSame($email,$i->email);
        $this->deleteJson("/api/v1/organisations/$org/invitations/$id")->assertOk();
        $this->assertDatabaseMissing('haulhub.invitations',['id'=>$id]);
    }
    public function test_trusted_scan_clears_only_matching_quarantined_evidence(): void {
        $u=$this->user(); $this->login($u); $org=$this->company();
        $service=app(\App\Support\Documents\TrustedDocumentScan::class);
        $id=$this->doc($org,$u); $disk=app(OrganisationService::class)->disk(); $key=$org.'/'.$id;
        $deny=function(callable $operation): void {
            try { $operation(); $this->fail('Expected scanner failure.'); }
            catch (\RuntimeException $e) { $this->assertNotEmpty($e->getMessage()); }
        };
        $deny(fn()=>$service->scan($id,fn()=>throw new \RuntimeException('Scanner offline')));
        $deny(fn()=>$service->scan($id,fn()=>'unknown'));
        $deny(fn()=>$service->scan($id,function($bytes) use($disk,$key){ $disk->put($key,$bytes.'changed'); return 'clean'; }));
        $this->assertDatabaseHas('haulhub.documents',['id'=>$id,'scan_state'=>'quarantined','scanned_at'=>null]);
        $this->assertDatabaseMissing('haulhub.audit_events',['resource_id'=>$id,'action'=>'document.scan.clean']);
        $deny(fn()=>$service->scan($id,fn()=>$this->fail('Corrupt bytes must not reach scanner.')));
        $disk->put($key,'Synthetic file fixture');
        $this->assertSame('clean',$service->scan($id,function($bytes){ $this->assertSame('Synthetic file fixture',$bytes); return 'clean'; }));
        $this->assertDatabaseHas('haulhub.documents',['id'=>$id,'scan_state'=>'clean']);
        $audit=DB::table('haulhub.audit_events')->where('resource_id',$id)->where('action','document.scan.clean')->first();
        $this->assertSame(hash('sha256','Synthetic file fixture'),json_decode($audit->metadata,true)['sha256']);
        $deny(fn()=>$service->scan($id,fn()=>'rejected'));
        $bad=$this->doc($org,$u);
        $this->assertSame('rejected',$service->scan($bad,fn()=>'rejected'));
        $this->assertDatabaseHas('haulhub.documents',['id'=>$bad,'scan_state'=>'rejected']);
        $this->assertDatabaseHas('haulhub.audit_events',['resource_id'=>$bad,'action'=>'document.scan.rejected']);
        $this->login($this->admin());
        $this->getJson("/api/v1/admin/organisations/$org/documents/$bad/download")->assertNotFound();
    }
}
