<?php
namespace Tests\Feature;

use App\Domain\Identity\{AccessControl,IdentityMail};
use App\Models\HaulHubUser;
use Illuminate\Support\Facades\{Auth,DB,Hash};
use Illuminate\Support\Str;
use Tests\TestCase;

final class HaulHubIdentityTest extends TestCase
{
    private bool $transactionStarted = false;
    protected function setUp(): void
    {
        parent::setUp();
        // Fail closed before any writes. No RefreshDatabase or destructive reset.
        if (config('database.default') !== 'pgsql' || DB::connection()->getDatabaseName() !== 'haulhub_test' || DB::selectOne('SELECT current_database() AS name')->name !== 'haulhub_test') {
            throw new \RuntimeException('Identity tests require the isolated PostgreSQL haulhub_test database.');
        }
        config(['session.driver'=>'array','cache.default'=>'array']);
        DB::beginTransaction();
        $this->transactionStarted = true;
    }
    protected function tearDown(): void
    {
        if ($this->transactionStarted) DB::rollBack();
        parent::tearDown();
    }
    private function account(bool $verified = true): HaulHubUser
    {
        $user = HaulHubUser::create(['email'=>Str::uuid().'@example.test','full_name'=>'Synthetic account','password_hash'=>Hash::make('ExamplePassword123!')]);
        if ($verified) $user->forceFill(['email_verified_at'=>now()])->save();
        return $user->fresh();
    }
    private function authenticated(HaulHubUser $user): void
    {
        $this->actingAs($user,'web')->withSession(['haulhub_password_fingerprint'=>hash('sha256',$user->password_hash)]);
    }
    private function organisation(string $kind = 'shipper'): string
    {
        $id=(string)Str::uuid();
        DB::table('haulhub.organisations')->insert(['id'=>$id,'name'=>'Synthetic organisation','kind'=>$kind]);
        return $id;
    }
    private function grant(HaulHubUser $user,string $org,string $role): string
    {
        $id=(string)Str::uuid();
        DB::table('haulhub.memberships')->insert(['id'=>$id,'user_id'=>$user->id,'org_id'=>$org]);
        DB::table('haulhub.membership_roles')->insert(['membership_id'=>$id,'role_id'=>DB::table('haulhub.roles')->where('code',$role)->value('id')]);
        return $id;
    }
    public function test_registration_hashes_password_and_verification_is_single_use(): void
    {
        $token=null;
        $this->mock(IdentityMail::class,function ($mock) use (&$token) {
            $mock->shouldReceive('deliver')->once()->andReturnUsing(function ($user,$purpose,$code) use (&$token) { $this->assertSame('verify_email',$purpose); $token=$code; });
        });
        $email=Str::uuid().'@example.test';
        $payload=['email'=>strtoupper($email),'full_name'=>'Synthetic account','password'=>'ExamplePassword123!','password_confirmation'=>'ExamplePassword123!'];
        $this->postJson('/api/v1/auth/register',$payload)->assertStatus(202);
        $user=HaulHubUser::where('email',$email)->firstOrFail();
        $this->assertTrue(Hash::check($payload['password'],$user->password_hash));
        $this->assertNull($user->email_verified_at);
        $this->assertSame(0,DB::table('haulhub.memberships')->where('user_id',$user->id)->count());
        $this->assertSame(hash('sha256',$token),DB::table('haulhub_identity_tokens')->where('user_id',$user->id)->value('token_hash'));
        $this->postJson('/api/v1/auth/email/verify',['email'=>$email,'token'=>$token])->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->postJson('/api/v1/auth/email/verify',['email'=>$email,'token'=>$token])->assertStatus(422);
    }
    public function test_public_registration_cannot_assign_role(): void
    {
        $this->postJson('/api/v1/auth/register',['email'=>Str::uuid().'@example.test','full_name'=>'Synthetic','password'=>'ExamplePassword123!','password_confirmation'=>'ExamplePassword123!','role'=>'administrator'])->assertStatus(422);
    }
    public function test_valid_login_returns_safe_profile(): void
    {
        $user=$this->account();
        $this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'ExamplePassword123!'])->assertOk()->assertJsonPath('data.user.id',$user->id)->assertJsonMissingPath('data.user.password_hash');
        $this->assertAuthenticatedAs($user,'web');
        $this->assertSame(hash('sha256',$user->password_hash),session('haulhub_password_fingerprint'));
    }
    public function test_invalid_and_suspended_login_are_denied(): void
    {
        $user=$this->account();
        $this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'wrong'])->assertUnauthorized();
        $user->forceFill(['status'=>'suspended'])->save();
        $this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'ExamplePassword123!'])->assertUnauthorized();
    }
    public function test_anonymous_and_revoked_sessions_are_denied(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $user=$this->account();
        $this->actingAs($user,'web')->withSession(['haulhub_password_fingerprint'=>'old']);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }
    public function test_membership_access_is_tenant_scoped_and_revocation_is_immediate(): void
    {
        $user=$this->account(); $own=$this->organisation(); $other=$this->organisation();
        $membership=$this->grant($user,$own,'shipper');
        $this->authenticated($user);
        $this->getJson('/api/v1/organisations/'.$own.'/workspace-access')->assertOk();
        $this->getJson('/api/v1/organisations/'.$other.'/workspace-access')->assertForbidden();
        DB::table('haulhub.memberships')->where('id',$membership)->update(['status'=>'revoked']);
        $this->getJson('/api/v1/organisations/'.$own.'/workspace-access')->assertForbidden();
    }
    public function test_unverified_and_wrong_scope_memberships_are_denied(): void
    {
        $user=$this->account(false); $org=$this->organisation();
        $this->grant($user,$org,'shipper');
        $this->assertFalse(app(AccessControl::class)->allows($user,$org,'workspace.access'));
        $user->forceFill(['email_verified_at'=>now()])->save();
        $bad=$this->organisation('carrier'); $this->grant($user,$bad,'administrator');
        $this->assertFalse(app(AccessControl::class)->allows($user,$bad,'platform.access'));
    }
    public function test_password_reset_consumes_token_and_revokes_sessions(): void
    {
        $user=$this->account(); $token=null;
        $this->mock(IdentityMail::class,function ($mock) use (&$token) {
            $mock->shouldReceive('deliver')->once()->andReturnUsing(function ($user,$purpose,$code) use (&$token) { $this->assertSame('reset_password',$purpose); $token=$code; });
        });
        DB::table('haulhub_sessions')->insert(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'payload'=>'synthetic','last_activity'=>time()]);
        $this->postJson('/api/v1/auth/password/reset-request',['email'=>$user->email])->assertStatus(202);
        $payload=['email'=>$user->email,'token'=>$token,'password'=>'NewExamplePassword123!','password_confirmation'=>'NewExamplePassword123!'];
        $this->postJson('/api/v1/auth/password/reset',$payload)->assertOk();
        $this->assertTrue(Hash::check($payload['password'],$user->fresh()->password_hash));
        $this->assertSame(0,DB::table('haulhub_sessions')->where('user_id',$user->id)->count());
        $this->postJson('/api/v1/auth/password/reset',$payload)->assertStatus(422);
    }
    public function test_logout_invalidates_session(): void
    {
        $user=$this->account(); $this->authenticated($user);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertGuest('web');
        $this->assertNull(session('haulhub_password_fingerprint'));
    }
}
