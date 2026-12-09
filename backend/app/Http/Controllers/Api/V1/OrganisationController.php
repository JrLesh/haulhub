<?php
namespace App\Http\Controllers\Api\V1;

use App\Domain\Organisations\OrganisationService as Orgs;
use App\Domain\Identity\AccessControl;
use App\Support\Documents\DocumentIntegrity;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Mail,Log};
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class OrganisationController
{
    public function __construct(private Orgs $orgs) {}
    public function create(Request $r) {
        $u=$this->orgs->actor();
        $d=$r->validate(['name'=>'required|string|max:180','kind'=>['required',Rule::in(array_keys(Orgs::ROLE))],'registration_no'=>'nullable|string|max:80','role'=>'prohibited','status'=>'prohibited','owner_id'=>'prohibited']);
        $id=(string)Str::uuid(); $m=(string)Str::uuid();
        DB::transaction(function() use($r,$u,$d,$id,$m) {
            DB::table('haulhub.organisations')->insert(['id'=>$id,'name'=>$d['name'],'kind'=>$d['kind'],'registration_no'=>$d['registration_no']??null]);
            DB::table('haulhub.memberships')->insert(['id'=>$m,'user_id'=>$u->id,'org_id'=>$id]);
            DB::table('haulhub.membership_roles')->insert(['membership_id'=>$m,'role_id'=>$this->orgs->role(Orgs::ROLE[$d['kind']]),'assigned_by'=>$u->id]);
            DB::table('haulhub.organisation_owners')->insert(['org_id'=>$id,'membership_id'=>$m]);
            $this->orgs->audit($r,$u->id,$id,'organisation.created','organisation',$id);
        });
        return Api::success($r,['organisation_id'=>$id,'kind'=>$d['kind'],'verification_status'=>'not_submitted'],201);
    }
    public function show(Request $r,string $organisation) {
        $u=$this->orgs->actor(); $o=$this->orgs->organisation($organisation);
        abort_unless(app(AccessControl::class)->allows($u,$o->id,'workspace.access'),403);
        $v=$this->orgs->latest($o->id);
        return Api::success($r,['organisation'=>$o,'verification_status'=>$v?->status??'not_submitted','verification_expires_at'=>$v?->expires_at,'carrier_eligible'=>$this->orgs->eligible($o->id)]);
    }
    public function invite(Request $r,string $organisation) {
        $u=$this->orgs->actor();
        if(is_string($r->input('email'))) $r->merge(['email'=>strtolower(trim($r->input('email')))]);
        $d=$r->validate(['email'=>'required|string|email:rfc|max:254','role'=>'required|string|max:32']);
        abort_unless(app()->environment('local','testing') || !in_array(config('mail.default'),['log','array'],true),503);
        $token=bin2hex(random_bytes(32)); $id=(string)Str::uuid();
        DB::transaction(function() use($r,$u,$organisation,$d,$token,$id) {
            $o=$this->orgs->organisation($organisation,true); $this->orgs->owner($this->orgs->actor(),$o);
            abort_unless(in_array($d['role'],$o->kind==='carrier'?['transporter','driver']:[Orgs::ROLE[$o->kind]],true),422);
            abort_if(DB::table('haulhub.invitations')->where('org_id',$o->id)->where('email',$d['email'])->whereNull('used_at')->where('expires_at','>',now())->exists(),409);
            DB::table('haulhub.invitations')->insert(['id'=>$id,'org_id'=>$o->id,'email'=>$d['email'],'role_id'=>$this->orgs->role($d['role']),'invited_by'=>$u->id,'token_hash'=>hash('sha256',$token),'expires_at'=>now()->addDays(2)]);
            $this->orgs->audit($r,$u->id,$o->id,'invitation.created','invitation',$id);
        });
        try { Mail::raw("HaulHub invitation ID: $id\nOne-time code: $token\nExpires in 48 hours.",fn($m)=>$m->to($d['email'])->subject('HaulHub organisation invitation')); }
        catch(\Throwable $e) { Log::warning('HaulHub invitation delivery failed'); return Api::error($r,'MAIL_UNAVAILABLE','Invitation created but delivery failed. Ask the owner to revoke and reissue.',503); }
        return Api::success($r,['invitation_id'=>$id,'message'=>'Invitation created.'],202);
    }
    public function accept(Request $r,string $invitation) {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($invitation),404);
        $d=$r->validate(['token'=>'required|string|regex:/^[a-f0-9]{64}$/D']);
        $stub=DB::table('haulhub.invitations')->where('id',$invitation)->first(); abort_unless($stub,404);
        return DB::transaction(function() use($r,$u,$invitation,$d,$stub) {
            $o=$this->orgs->organisation($stub->org_id,true);
            $i=DB::table('haulhub.invitations')->where('id',$invitation)->lockForUpdate()->first();
            abort_unless($o->status==='active' && $i && $i->email===$u->email && !$i->used_at && now()->lt(\Illuminate\Support\Carbon::parse($i->expires_at)) && hash_equals($i->token_hash,hash('sha256',$d['token'])),403);
            $owner=DB::table('haulhub.organisation_owners as oo')->join('haulhub.memberships as m','m.id','=','oo.membership_id')->join('haulhub.users as u','u.id','=','m.user_id')->where('oo.org_id',$o->id)->where('m.status','active')->where('u.status','active')->whereNotNull('u.email_verified_at')->where('u.id',$i->invited_by)->exists();
            abort_unless($owner,403);
            $allowed=$o->kind==='carrier'?['transporter','driver']:[Orgs::ROLE[$o->kind]];
            abort_unless(DB::table('haulhub.roles')->where('id',$i->role_id)->where('scope','organisation')->whereIn('code',$allowed)->exists(),403);
            $m=DB::table('haulhub.memberships')->where('org_id',$o->id)->where('user_id',$u->id)->first();
            // No automatic reactivation of revoked memberships or elevation of existing members.
            abort_if($m,409);
            $id=(string)Str::uuid();
            DB::table('haulhub.memberships')->insert(['id'=>$id,'org_id'=>$o->id,'user_id'=>$u->id]);
            DB::table('haulhub.membership_roles')->insert(['membership_id'=>$id,'role_id'=>$i->role_id,'assigned_by'=>$i->invited_by]);
            DB::table('haulhub.invitations')->where('id',$invitation)->update(['used_at'=>now()]);
            $this->orgs->audit($r,$u->id,$o->id,'invitation.accepted','membership',$id);
            return Api::success($r,['membership_id'=>$id,'organisation_id'=>$o->id],201);
        });
    }
    public function revokeInvitation(Request $r,string $organisation,string $invitation) {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($invitation),404);
        return DB::transaction(function() use($r,$u,$organisation,$invitation) {
            $o=$this->orgs->organisation($organisation,true); $this->orgs->owner($this->orgs->actor(),$o);
            $count=DB::table('haulhub.invitations')->where('org_id',$o->id)->where('id',$invitation)->whereNull('used_at')->delete(); abort_unless($count,404);
            $this->orgs->audit($r,$u->id,$o->id,'invitation.revoked','invitation',$invitation);
            return Api::success($r,['message'=>'Invitation revoked.']);
        });
    }
    public function members(Request $r,string $organisation) {
        $u=$this->orgs->actor(); $o=$this->orgs->organisation($organisation); $this->orgs->owner($this->orgs->actor(),$o);
        $rows=DB::table('haulhub.memberships as m')->join('haulhub.users as u','u.id','=','m.user_id')->leftJoin('haulhub.membership_roles as mr','mr.membership_id','=','m.id')->leftJoin('haulhub.roles as role','role.id','=','mr.role_id')->where('m.org_id',$o->id)->select('m.id','m.status','u.full_name','u.email','role.code as role')->orderBy('m.id')->orderBy('role.code')->paginate(50);
        return Api::success($r,['members'=>$rows->items(),'page'=>$rows->currentPage(),'total'=>$rows->total()]);
    }
    public function revokeMember(Request $r,string $organisation,string $membership) {
        $u=$this->orgs->actor(); abort_unless(Str::isUuid($membership),404);
        return DB::transaction(function() use($r,$u,$organisation,$membership) {
            $o=$this->orgs->organisation($organisation,true); $this->orgs->owner($this->orgs->actor(),$o);
            abort_if(DB::table('haulhub.organisation_owners')->where('org_id',$o->id)->where('membership_id',$membership)->exists(),409);
            $n=DB::table('haulhub.memberships')->where('org_id',$o->id)->where('id',$membership)->where('status','active')->update(['status'=>'revoked']); abort_unless($n,404);
            $this->orgs->audit($r,$u->id,$o->id,'membership.revoked','membership',$membership);
            return Api::success($r,['message'=>'Membership revoked.']);
        });
    }
    public function upload(Request $r,string $organisation) {
        $u=$this->orgs->actor(); $o=$this->orgs->organisation($organisation); $this->orgs->owner($this->orgs->actor(),$o);
        $d=$r->validate(['document'=>'required|file|mimetypes:application/pdf,image/jpeg,image/png|max:10240','scan_state'=>'prohibited','storage_key'=>'prohibited','sha256'=>'prohibited','owner_org_id'=>'prohibited']);
        $f=$d['document']; $id=(string)Str::uuid(); $key=$o->id.'/'.$id; $disk=$this->orgs->disk();
        [$sha,$mime,$size]=DocumentIntegrity::inspect($f);
        try {
            DB::transaction(function() use($r,$u,$o,$id,$key,$disk,$f,$sha,$mime,$size) {
                $locked=$this->orgs->organisation($o->id,true); $this->orgs->owner($this->orgs->actor(),$locked);
                abort_if(DB::table('haulhub.documents')->where('owner_org_id',$o->id)->count()>=100,409);
                $stream=fopen($f->getRealPath(),'rb'); if(!$stream) throw new \RuntimeException('Upload stream unavailable.');
                try { if(!$disk->put($key,$stream)) throw new \RuntimeException('Upload storage failed.'); } finally { if(is_resource($stream)) fclose($stream); }
                if(!DocumentIntegrity::matches($disk,$key,$sha,$size)) throw new \RuntimeException('Upload integrity verification failed.');
                DB::table('haulhub.documents')->insert(['id'=>$id,'owner_org_id'=>$o->id,'uploaded_by'=>$u->id,'storage_key'=>$key,'mime_type'=>$mime,'size_bytes'=>$size,'sha256'=>$sha,'scan_state'=>'quarantined']);
                $this->orgs->audit($r,$u->id,$o->id,'document.quarantined','document',$id);
            });
        } catch(\Throwable $e) { try { $disk->delete($key); } catch(\Throwable $ignored) { Log::warning('HaulHub document cleanup failed'); } throw $e; }
        return Api::success($r,['document_id'=>$id,'scan_state'=>'quarantined'],201);
    }
    public function submit(Request $r,string $organisation) {
        $u=$this->orgs->actor(); $d=$r->validate(['document_ids'=>'required|array|min:1|max:20','document_ids.*'=>'required|uuid|distinct']);
        return DB::transaction(function() use($r,$u,$organisation,$d) {
            $o=$this->orgs->organisation($organisation,true); $this->orgs->owner($this->orgs->actor(),$o);
            abort_if(DB::table('haulhub.verification_records')->where('org_id',$o->id)->where('status','pending')->exists(),409);
            $docs=DB::table('haulhub.documents')->where('owner_org_id',$o->id)->whereIn('id',$d['document_ids'])->where('scan_state','!=','rejected')->get();
            abort_unless($docs->count()===count($d['document_ids']) && $docs->every(fn($doc)=>DocumentIntegrity::complianceKey($doc)),422);
            $id=(string)Str::uuid(); DB::table('haulhub.verification_records')->insert(['id'=>$id,'org_id'=>$o->id]);
            foreach($d['document_ids'] as $doc) DB::table('haulhub.verification_documents')->insert(['verification_id'=>$id,'org_id'=>$o->id,'document_id'=>$doc]);
            $this->orgs->audit($r,$u->id,$o->id,'verification.submitted','verification',$id);
            return Api::success($r,['verification_id'=>$id,'status'=>'pending'],201);
        });
    }
    public function queue(Request $r) {
        $this->orgs->admin($this->orgs->actor());
        $p=DB::table('haulhub.verification_records as v')->join('haulhub.organisations as o','o.id','=','v.org_id')->where('v.status','pending')->select('v.id','v.org_id','v.created_at','o.name','o.kind','o.registration_no')->orderBy('v.created_at')->orderBy('v.id')->paginate(50);
        return Api::success($r,['verifications'=>$p->items(),'page'=>$p->currentPage(),'total'=>$p->total()]);
    }
    public function evidence(Request $r,string $organisation,string $verification) {
        $this->orgs->admin($this->orgs->actor()); $o=$this->orgs->organisation($organisation); abort_unless(Str::isUuid($verification),404);
        abort_unless(DB::table('haulhub.verification_records')->where('id',$verification)->where('org_id',$o->id)->exists(),404);
        $docs=DB::table('haulhub.verification_documents as vd')->join('haulhub.documents as d','d.id','=','vd.document_id')->where('vd.org_id',$o->id)->where('vd.verification_id',$verification)->select('d.id','d.mime_type','d.size_bytes','d.scan_state','d.scanned_at')->get();
        return Api::success($r,['documents'=>$docs]);
    }
    public function download(Request $r,string $organisation,string $document) {
        $this->orgs->admin($this->orgs->actor()); $o=$this->orgs->organisation($organisation); abort_unless(Str::isUuid($document),404);
        $d=DB::table('haulhub.documents')->where('id',$document)->where('owner_org_id',$o->id)->where('scan_state','clean')->first(); abort_unless($d && DocumentIntegrity::complianceKey($d),404);
        $disk=$this->orgs->disk(); abort_unless($disk->exists($d->storage_key),404);
        abort_unless(DocumentIntegrity::stored($disk,$d),409);
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$d->mime_type];
        $this->orgs->audit($r,$this->orgs->actor()->id,$o->id,'document.downloaded','document',$d->id);
        return $disk->download($d->storage_key,$d->id.'.'.$ext,['Content-Type'=>'application/octet-stream','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer']);
    }
    public function review(Request $r,string $organisation,string $verification) {
        $u=$this->orgs->actor(); $this->orgs->admin($u); abort_unless(Str::isUuid($verification),404);
        $d=$r->validate(['decision'=>'required|in:approved,rejected','reason'=>'required|string|max:1000','valid_days'=>'required_if:decision,approved|integer|min:1|max:365']);
        return DB::transaction(function() use($r,$u,$organisation,$verification,$d) {
            $o=$this->orgs->organisation($organisation,true); $u=$this->orgs->actor(); $this->orgs->admin($u);
            abort_if(DB::table('haulhub.memberships')->where('org_id',$o->id)->where('user_id',$u->id)->exists(),403);
            abort_unless($o->status==='active',409);
            $v=DB::table('haulhub.verification_records')->where('org_id',$o->id)->where('id',$verification)->lockForUpdate()->first(); abort_unless($v && $v->status==='pending',409);
            if($d['decision']==='approved') {
                $docs=DB::table('haulhub.verification_documents as vd')->join('haulhub.documents as d','d.id','=','vd.document_id')->where('vd.org_id',$o->id)->where('vd.verification_id',$v->id)->select('d.*')->get();
                abort_if($docs->isEmpty() || $docs->contains(fn($doc)=>$doc->scan_state!=='clean'),409);
                $disk=$this->orgs->disk();
                foreach($docs as $doc) abort_unless(DocumentIntegrity::complianceKey($doc) && DocumentIntegrity::stored($disk,$doc),409);
            }
            DB::table('haulhub.verification_records')->where('id',$v->id)->update(['status'=>$d['decision'],'reviewed_by'=>$u->id,'reviewed_at'=>now(),'reason'=>$d['reason'],'expires_at'=>$d['decision']==='approved'?now()->addDays($d['valid_days']):null]);
            $this->orgs->audit($r,$u->id,$o->id,'verification.'.$d['decision'],'verification',$v->id,$d['reason']);
            return Api::success($r,['status'=>$d['decision']]);
        });
    }
    public function suspend(Request $r,string $organisation) {
        $u=$this->orgs->actor(); $this->orgs->admin($u); $d=$r->validate(['reason'=>'required|string|max:1000']);
        return DB::transaction(function() use($r,$u,$organisation,$d) {
            $o=$this->orgs->organisation($organisation,true); $this->orgs->admin($u); abort_unless($o->status==='active',409);
            DB::table('haulhub.organisations')->where('id',$o->id)->update(['status'=>'suspended']);
            $this->orgs->audit($r,$u->id,$o->id,'organisation.suspended','organisation',$o->id,$d['reason']);
            return Api::success($r,['status'=>'suspended']);
        });
    }
}
