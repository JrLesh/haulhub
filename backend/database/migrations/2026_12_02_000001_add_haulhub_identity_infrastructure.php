<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') { throw new RuntimeException('PostgreSQL required.'); }
        DB::unprepared(<<<'SQL'
CREATE TABLE public.haulhub_sessions (
    id varchar(255) PRIMARY KEY,
    user_id uuid REFERENCES haulhub.users(id) ON DELETE SET NULL,
    ip_address varchar(45), user_agent text, payload text NOT NULL, last_activity integer NOT NULL
);
CREATE INDEX haulhub_sessions_user_idx ON public.haulhub_sessions(user_id);
CREATE INDEX haulhub_sessions_activity_idx ON public.haulhub_sessions(last_activity);
CREATE TABLE public.haulhub_identity_tokens (
    user_id uuid NOT NULL REFERENCES haulhub.users(id) ON DELETE CASCADE,
    purpose text NOT NULL CHECK (purpose IN ('verify_email','reset_password')),
    token_hash char(64) NOT NULL CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    expires_at timestamptz NOT NULL, created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id,purpose), CHECK (expires_at > created_at)
);
SQL);
        foreach (['workspace.access','platform.access'] as $code) {
            DB::table('haulhub.permissions')->insertOrIgnore(['id'=>(string) Str::uuid(), 'code'=>$code]);
        }
        foreach (['shipper'=>'organisation','transporter'=>'organisation','driver'=>'organisation','broker'=>'organisation','administrator'=>'platform'] as $code=>$scope) {
            DB::table('haulhub.roles')->insertOrIgnore(['id'=>(string) Str::uuid(), 'code'=>$code, 'scope'=>$scope]);
            $role = DB::table('haulhub.roles')->where('code',$code)->first();
            if ($role->scope !== $scope) { throw new RuntimeException('Existing role scope conflict: '.$code); }
            $permission = DB::table('haulhub.permissions')->where('code',$scope==='platform'?'platform.access':'workspace.access')->value('id');
            DB::table('haulhub.role_permissions')->insertOrIgnore(['id'=>(string) Str::uuid(),'role_id'=>$role->id,'permission_id'=>$permission]);
        }
    }
    public function down(): void { throw new RuntimeException('Identity migration is forward-only. Use a reviewed corrective migration.'); }
};
