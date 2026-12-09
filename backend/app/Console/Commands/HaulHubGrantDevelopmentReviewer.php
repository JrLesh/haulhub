<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class HaulHubGrantDevelopmentReviewer extends Command
{
    protected $signature = 'haulhub:development-reviewer';
    protected $description = 'Provision or convert the synthetic reviewer to finance-only access in the local development database only';

    public function handle(): int
    {
        if (!app()->environment('local')
            || DB::connection()->getDriverName() !== 'pgsql'
            || DB::connection()->getDatabaseName() !== 'haulhub_dev'
            || !in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)
            || DB::selectOne('SELECT current_database() AS name')->name !== 'haulhub_dev') {
            $this->error('Local PostgreSQL development database only.');
            return self::FAILURE;
        }

        $email = 'reviewer@example.test';
        if ($this->option('no-interaction') || !$this->confirm('Grant finance-only reviewer access to '.$email.' and remove existing DEV15 administrator role if present?', false)) {
            return self::FAILURE;
        }

        try {
            $membershipId = DB::transaction(function () use ($email) {
                DB::statement('LOCK TABLE haulhub.organisations IN SHARE ROW EXCLUSIVE MODE');
                $platforms = DB::table('haulhub.organisations')->where('kind', 'platform')->lockForUpdate()->get();
                if ($platforms->count() !== 1 || $platforms->first()->status !== 'active') {
                    throw new RuntimeException('Exactly one active existing platform organisation is required.');
                }
                $platform = $platforms->first();
                $user = DB::table('haulhub.users')->where('email', $email)->where('status', 'active')->whereNotNull('email_verified_at')->lockForUpdate()->first();
                if (!$user) {
                    throw new RuntimeException('Verified active synthetic reviewer account required.');
                }
                $role = DB::table('haulhub.roles')->where('code', 'administrator')->where('scope', 'platform')->first();
                if (!$role) {
                    throw new RuntimeException('Platform administrator role missing.');
                }
                $hasExistingAdmin = DB::table('haulhub.memberships as m')
                    ->join('haulhub.membership_roles as mr', 'mr.membership_id', '=', 'm.id')
                    ->join('haulhub.users as u', 'u.id', '=', 'm.user_id')
                    ->where('m.org_id', $platform->id)->where('m.status', 'active')
                    ->where('mr.role_id', $role->id)->where('u.status', 'active')
                    ->whereNotNull('u.email_verified_at')->where('u.id', '<>', $user->id)->exists();
                if (!$hasExistingAdmin) {
                    throw new RuntimeException('A different verified active platform administrator must already exist.');
                }
                $reviewer = DB::table('haulhub.roles')->where('code', 'financial_reviewer')->where('scope', 'platform')->first();
                if (!$reviewer) throw new RuntimeException('Apply DEV16-B migration first.');
                // Do not re-grant revoked memberships or mix this reviewer with commercial roles.
                DB::statement('LOCK TABLE haulhub.memberships IN SHARE ROW EXCLUSIVE MODE');
                $memberships = DB::table('haulhub.memberships')->where('user_id', $user->id)->lockForUpdate()->get();
                $converted = false;
                if ($memberships->isEmpty()) {
                    $membership = (string) Str::uuid();
                    DB::table('haulhub.memberships')->insert(['id' => $membership, 'org_id' => $platform->id, 'user_id' => $user->id, 'status' => 'active']);
                } else {
                    if ($memberships->count() !== 1 || $memberships->first()->org_id !== $platform->id || $memberships->first()->status !== 'active') {
                        throw new RuntimeException('Unexpected membership state; no changes made.');
                    }
                    $membership = $memberships->first()->id;
                    $roles = DB::table('haulhub.membership_roles')->where('membership_id', $membership)->lockForUpdate()->pluck('role_id')->all();
                    if ($roles === [$reviewer->id]) return $membership;
                    if ($roles !== [$role->id] || !DB::table('haulhub.audit_events')->where('org_id', $platform->id)->where('resource_id', $membership)->where('action', 'administrator.development_reviewer_granted')->exists()) {
                        throw new RuntimeException('Only the original DEV15 synthetic reviewer grant may be converted.');
                    }
                    DB::table('haulhub.membership_roles')->where('membership_id', $membership)->where('role_id', $role->id)->delete();
                    $converted = true;
                }
                DB::table('haulhub.membership_roles')->insert(['membership_id' => $membership, 'role_id' => $reviewer->id]);
                // Existing sessions still re-check database grants on each request.
                DB::table('public.haulhub_sessions')->where('user_id', $user->id)->delete();
                DB::table('haulhub.audit_events')->insert([
                    'org_id' => $platform->id,
                    'resource_type' => 'membership',
                    'resource_id' => $membership,
                    'action' => $converted ? 'administrator.development_reviewer_restricted' : 'administrator.finance_reviewer_granted',
                    'reason' => 'Local operator provisioning of synthetic finance-only reviewer',
                    'request_id' => (string) Str::uuid(),
                    'metadata' => json_encode(['user_id' => $user->id, 'email' => $email, 'source' => 'local_cli', 'role' => 'financial_reviewer'], JSON_THROW_ON_ERROR),
                ]);
                return $membership;
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info('Development reviewer has finance-only access.');
        $this->line('Membership UUID: '.$membershipId);
        return self::SUCCESS;
    }
}
