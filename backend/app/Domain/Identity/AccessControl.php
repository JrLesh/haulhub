<?php
namespace App\Domain\Identity;

use App\Models\HaulHubUser;
use Illuminate\Support\Facades\DB;

final class AccessControl
{
    // Organisation kind and role scope must agree; no implicit cross-tenant access.
    private function grants(HaulHubUser $user)
    {
        return DB::table('haulhub.memberships as m')
            ->join('haulhub.organisations as o','o.id','=','m.org_id')
            ->join('haulhub.membership_roles as mr','mr.membership_id','=','m.id')
            ->join('haulhub.roles as r','r.id','=','mr.role_id')
            ->join('haulhub.role_permissions as rp','rp.role_id','=','r.id')
            ->join('haulhub.permissions as p','p.id','=','rp.permission_id')
            ->where('m.user_id',$user->id)->where('m.status','active')->where('o.status','active')
            ->whereRaw("((r.scope = 'organisation' AND ((o.kind = 'shipper' AND r.code = 'shipper') OR (o.kind = 'carrier' AND r.code IN ('transporter','driver')) OR (o.kind = 'broker' AND r.code = 'broker'))) OR (r.scope = 'platform' AND o.kind = 'platform' AND r.code IN ('administrator','financial_reviewer')))");
    }
    public function memberships(HaulHubUser $user): array
    {
        if ($user->status !== 'active' || !$user->email_verified_at) return [];
        return $this->grants($user)->select('o.id as organisation_id','o.name as organisation_name','o.kind','r.code as role','p.code as permission')->distinct()->orderBy('o.id')->orderBy('r.code')->orderBy('p.code')->get()->all();
    }
    public function allows(HaulHubUser $user, string $orgId, string $permission): bool
    {
        if ($user->status !== 'active' || !$user->email_verified_at) return false;
        return $this->grants($user)->where('m.org_id',$orgId)->where('p.code',$permission)->exists();
    }
}
