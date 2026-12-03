<?php
namespace App\Domain\Organisations;

use App\Domain\Identity\AccessControl;
use App\Models\HaulHubUser;
use App\Support\Http\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Auth,Storage};
use Illuminate\Support\Str;
use Illuminate\Filesystem\FilesystemAdapter;

final class OrganisationService
{
    public const ROLE = ['shipper'=>'shipper','carrier'=>'transporter','broker'=>'broker'];
    public function actor(): HaulHubUser {
        $user=Auth::guard('web')->user();
        abort_unless($user instanceof HaulHubUser,401);
        $fresh=$user->fresh();
        abort_unless($fresh && $fresh->status==='active' && $fresh->email_verified_at && hash_equals(hash('sha256',$fresh->password_hash),(string)request()->session()->get('haulhub_password_fingerprint')),403);
        return $fresh;
    }
    public function organisation(string $id, bool $lock=false): object {
        abort_unless(Str::isUuid($id),404);
        $q=DB::table('haulhub.organisations')->where('id',$id);
        $org=($lock?$q->lockForUpdate():$q)->first();
        abort_unless($org && isset(self::ROLE[$org->kind]),404);
        return $org;
    }
    public function owner(HaulHubUser $user, object $org): void {
        abort_unless($org->status==='active' && DB::table('haulhub.organisation_owners as o')->join('haulhub.memberships as m','m.id','=','o.membership_id')->where('o.org_id',$org->id)->where('m.user_id',$user->id)->where('m.status','active')->exists() && app(AccessControl::class)->allows($user,$org->id,'workspace.access'),403);
    }
    public function admin(HaulHubUser $user): void {
        $ids=DB::table('haulhub.organisations')->where('kind','platform')->pluck('id');
        abort_unless($ids->contains(fn($id)=>app(AccessControl::class)->allows($user,$id,'platform.access')),403);
    }
    public function role(string $code): string {
        $id=DB::table('haulhub.roles')->where('code',$code)->where('scope','organisation')->value('id');
        if (!$id) throw new \RuntimeException('Required organisation role missing.');
        return $id;
    }
    public function audit(Request $r, string $actor, string $org, string $action, string $type, string $resource, ?string $reason=null): void {
        DB::table('haulhub.audit_events')->insert(['actor_user_id'=>$actor,'org_id'=>$org,'action'=>$action,'resource_type'=>$type,'resource_id'=>$resource,'reason'=>$reason,'request_id'=>ApiResponse::requestId($r)]);
    }
    public function latest(string $org): ?object {
        return DB::table('haulhub.verification_records')->where('org_id',$org)->orderByDesc('created_at')->orderByDesc('id')->first();
    }
    // Future freight mutations must call this inside their transaction after locking the organisation.
    public function eligible(string $id): bool {
        if (!Str::isUuid($id)) return false;
        $org=DB::table('haulhub.organisations')->where('id',$id)->first();
        if (!$org || $org->kind!=='carrier' || $org->status!=='active') return false;
        $v=$this->latest($id);
        return $v && $v->status==='approved' && $v->expires_at && now()->lt(\Illuminate\Support\Carbon::parse($v->expires_at));
    }
    public function disk(): FilesystemAdapter {
        return Storage::build(['driver'=>'local','root'=>storage_path(app()->environment('testing') ? 'app/private/haulhub-compliance-test' : 'app/private/haulhub-compliance'),'throw'=>true]);
    }
}
