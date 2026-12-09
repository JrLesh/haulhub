<?php

namespace App\Support\Deployment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use DomainException;

/** Internal CLI operation; the command owns environment and operator confirmation checks. */
final class PrivilegedProvisioning
{
    public function grant(string $email, string $role, string $reference): string
    {
        if (!in_array($role, ['administrator', 'financial_reviewer'], true)
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || $email !== strtolower(trim($email))
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{2,79}\z/D', $reference)) {
            throw new DomainException('Invalid role, account or change reference.');
        }
        return DB::transaction(function () use ($email, $role, $reference) {
            // Serialise CLI bootstrap and membership writes. Any conflict rolls back the entire grant.
            DB::statement('LOCK TABLE haulhub.organisations IN SHARE ROW EXCLUSIVE MODE');
            DB::statement('LOCK TABLE haulhub.memberships IN SHARE ROW EXCLUSIVE MODE');
            $platforms = DB::table('haulhub.organisations')->where('kind', 'platform')->lockForUpdate()->get();
            $user = DB::table('haulhub.users')->where('email', $email)->where('status', 'active')->whereNotNull('email_verified_at')->lockForUpdate()->first();
            if (!$user) throw new DomainException('An existing verified active account is required.');
            if (DB::table('haulhub.memberships')->where('user_id', $user->id)->exists()) {
                throw new DomainException('Existing memberships are not modified or reactivated by this command.');
            }
            $roleId = DB::table('haulhub.roles')->where('scope', 'platform')->where('code', $role)->value('id');
            if (!$roleId) throw new DomainException('Required platform role is missing; apply reviewed migrations first.');
            if ($role === 'administrator') {
                if ($platforms->isNotEmpty()) throw new DomainException('Platform already exists; initial administrator bootstrap refused.');
                $org = (string) Str::uuid();
                DB::table('haulhub.organisations')->insert(['id'=>$org,'kind'=>'platform','name'=>'HaulHub Platform','status'=>'active']);
            } else {
                if ($platforms->count() !== 1 || $platforms->first()->status !== 'active') {
                    throw new DomainException('Exactly one active platform is required.');
                }
                $org = $platforms->first()->id;
                $admin = DB::table('haulhub.memberships as m')
                    ->join('haulhub.membership_roles as mr','mr.membership_id','=','m.id')
                    ->join('haulhub.roles as r','r.id','=','mr.role_id')
                    ->join('haulhub.users as u','u.id','=','m.user_id')
                    ->where('m.org_id',$org)->where('m.status','active')->where('r.scope','platform')->where('r.code','administrator')
                    ->where('u.status','active')->whereNotNull('u.email_verified_at')->where('u.id','<>',$user->id)
                    ->select('u.id')->lockForUpdate()->first();
                if (!$admin) throw new DomainException('A different active verified administrator is required.');
            }
            $membership = (string) Str::uuid();
            DB::table('haulhub.memberships')->insert(['id'=>$membership,'org_id'=>$org,'user_id'=>$user->id,'status'=>'active']);
            DB::table('haulhub.membership_roles')->insert(['membership_id'=>$membership,'role_id'=>$roleId]);
            DB::table('public.haulhub_sessions')->where('user_id',$user->id)->delete();
            DB::table('haulhub.audit_events')->insert([
                'org_id'=>$org,'resource_type'=>'membership','resource_id'=>$membership,
                'action'=>$role === 'administrator' ? 'administrator.production_bootstrapped' : 'administrator.production_reviewer_granted',
                'reason'=>'Controlled production CLI grant','request_id'=>(string) Str::uuid(),
                'metadata'=>json_encode(['user_id'=>$user->id,'role'=>$role,'change_reference'=>$reference,'source'=>'production_cli'], JSON_THROW_ON_ERROR),
            ]);
            return $membership;
        });
    }
}
