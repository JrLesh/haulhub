<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HaulHubGrantInitialAdmin extends Command
{
    protected $signature='haulhub:initial-admin {email}';
    protected $description='Grant the first platform administrator to an existing verified local account';
    public function handle(): int {
        if(!app()->environment('local') || DB::connection()->getDatabaseName()!=='haulhub_dev' || DB::selectOne('SELECT current_database() AS name')->name!=='haulhub_dev') { $this->error('Local development database only.'); return self::FAILURE; }
        $email=strtolower(trim($this->argument('email')));
        if(!$this->confirm('Grant full platform permissions to the verified account '.$email.'?')) return self::FAILURE;
        DB::transaction(function() use($email) {
            DB::statement('LOCK TABLE haulhub.organisations IN SHARE ROW EXCLUSIVE MODE');
            if(DB::table('haulhub.organisations')->where('kind','platform')->exists()) throw new \RuntimeException('Platform already exists; initial bootstrap refused.');
            $u=DB::table('haulhub.users')->where('email',$email)->where('status','active')->whereNotNull('email_verified_at')->lockForUpdate()->first();
            if(!$u) throw new \RuntimeException('Verified active account required.');
            $role=DB::table('haulhub.roles')->where('code','administrator')->where('scope','platform')->value('id');
            if(!$role) throw new \RuntimeException('DEV05 administrator role missing.');
            $org=(string)Str::uuid(); $m=(string)Str::uuid();
            DB::table('haulhub.organisations')->insert(['id'=>$org,'name'=>'HaulHub Platform','kind'=>'platform']);
            DB::table('haulhub.memberships')->insert(['id'=>$m,'org_id'=>$org,'user_id'=>$u->id]);
            DB::table('haulhub.membership_roles')->insert(['membership_id'=>$m,'role_id'=>$role]);
            DB::table('haulhub.audit_events')->insert(['org_id'=>$org,'resource_type'=>'membership','resource_id'=>$m,'action'=>'administrator.bootstrapped','reason'=>'Local operator bootstrap','request_id'=>(string)Str::uuid()]);
        });
        $this->info('Initial platform administrator granted.'); return self::SUCCESS;
    }
}
