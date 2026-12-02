<?php
namespace App\Domain\Identity;

use App\Support\Http\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class IdentityAudit
{
    public static function write(Request $request, string $action, ?string $userId = null, ?string $orgId = null): void
    {
        DB::table('haulhub.audit_events')->insert([
            'actor_user_id'=>$userId, 'org_id'=>$orgId, 'resource_type'=>'identity',
            'resource_id'=>$userId, 'action'=>$action, 'request_id'=>ApiResponse::requestId($request),
        ]);
    }
}
