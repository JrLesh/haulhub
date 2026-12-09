<?php

namespace Tests\Feature;

use App\Domain\Identity\AccessControl;
use App\Models\HaulHubUser;
use App\Support\Deployment\PrivilegedProvisioning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use DomainException;
use Tests\TestCase;

final class HaulHubProductionProvisioningTest extends TestCase
{
    private bool $transactionStarted = false;
    protected function setUp(): void
    {
        parent::setUp();
        if (!app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
            || DB::connection()->getDatabaseName() !== 'haulhub_test' || DB::selectOne('SELECT current_database() AS name')->name !== 'haulhub_test') {
            throw new \RuntimeException('Use isolated PostgreSQL haulhub_test only.');
        }
        DB::beginTransaction(); $this->transactionStarted = true;
        if (DB::table('haulhub.organisations')->where('kind','platform')->exists()) throw new \RuntimeException('Isolated test database must have no pre-existing platform.');
    }
    protected function tearDown(): void
    {
        try { if ($this->transactionStarted) DB::rollBack(); } finally { parent::tearDown(); }
    }
    private function user(bool $verified = true): HaulHubUser
    {
        $user = HaulHubUser::create(['email'=>Str::uuid().'@example.test','full_name'=>'Synthetic privileged fixture','password_hash'=>Hash::make('ExamplePassword123!')]);
        if ($verified) $user->forceFill(['email_verified_at'=>now()])->save();
        return $user->fresh();
    }
    private function deny(callable $operation): void
    {
        try { $operation(); $this->fail('Unexpected successful grant.'); }
        catch (DomainException $e) { $this->assertNotEmpty($e->getMessage()); }
    }
    public function test_bootstrap_and_reviewer_grants_are_audited_and_restricted(): void
    {
        $service = app(PrivilegedProvisioning::class); $admin = $this->user(); $reviewer = $this->user();
        $this->deny(fn ()=>$service->grant($reviewer->email,'financial_reviewer','CHG-001'));
        $a = $service->grant($admin->email,'administrator','CHG-001');
        $org = DB::table('haulhub.memberships')->where('id',$a)->value('org_id');
        $r = $service->grant($reviewer->email,'financial_reviewer','CHG-002');
        $this->assertDatabaseHas('haulhub.audit_events',['resource_id'=>$a,'action'=>'administrator.production_bootstrapped']);
        $this->assertDatabaseHas('haulhub.audit_events',['resource_id'=>$r,'action'=>'administrator.production_reviewer_granted']);
        $this->assertSame('CHG-002',json_decode(DB::table('haulhub.audit_events')->where('resource_id',$r)->value('metadata'),true)['change_reference']);
        $access = app(AccessControl::class);
        $this->assertTrue($access->allows($admin,$org,'platform.access'));
        $this->assertTrue($access->allows($reviewer,$org,'finance.review'));
        $this->assertFalse($access->allows($reviewer,$org,'finance.propose'));
        $this->assertFalse($access->allows($reviewer,$org,'platform.access'));
        $this->deny(fn ()=>$service->grant($this->user()->email,'administrator','CHG-003'));
        $this->deny(fn ()=>$service->grant($reviewer->email,'financial_reviewer','CHG-003'));
        $this->assertSame(1,DB::table('haulhub.membership_roles')->where('membership_id',$r)->count());
    }
    public function test_unverified_suspended_existing_and_revoked_accounts_are_denied(): void
    {
        $service = app(PrivilegedProvisioning::class);
        $this->deny(fn ()=>$service->grant($this->user(false)->email,'administrator','CHG-001'));
        $suspended = $this->user(); $suspended->forceFill(['status'=>'suspended'])->save();
        $this->deny(fn ()=>$service->grant($suspended->email,'administrator','CHG-001'));
        $this->assertSame(0,DB::table('haulhub.organisations')->where('kind','platform')->count());
        $admin = $this->user(); $a = $service->grant($admin->email,'administrator','CHG-001');
        $commercial = $this->user(); $org = (string) Str::uuid();
        DB::table('haulhub.organisations')->insert(['id'=>$org,'kind'=>'shipper','name'=>'Synthetic company']);
        DB::table('haulhub.memberships')->insert(['org_id'=>$org,'user_id'=>$commercial->id]);
        $this->deny(fn ()=>$service->grant($commercial->email,'financial_reviewer','CHG-002'));
        $reviewer = $this->user(); $r = $service->grant($reviewer->email,'financial_reviewer','CHG-002');
        DB::table('haulhub.memberships')->where('id',$r)->update(['status'=>'revoked']);
        $this->deny(fn ()=>$service->grant($reviewer->email,'financial_reviewer','CHG-003'));
        $this->assertDatabaseHas('haulhub.memberships',['id'=>$r,'status'=>'revoked']);
        DB::table('haulhub.memberships')->where('id',$a)->update(['status'=>'revoked']);
        $this->deny(fn ()=>$service->grant($this->user()->email,'financial_reviewer','CHG-004'));
    }
    public function test_command_refuses_testing_environment(): void
    {
        $this->artisan('haulhub:production-provision',['email'=>'example@example.test','role'=>'administrator','--database'=>'haulhub_test','--reference'=>'CHG-001'])
            ->expectsOutputToContain('Interactive production operator session required.')
            ->assertExitCode(1);
        $this->assertSame(0,DB::table('haulhub.organisations')->where('kind','platform')->count());
    }
}
