<?php
namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\{AccessControl,IdentityAudit,IdentityTokens};
use App\Models\HaulHubUser;
use App\Support\Http\ApiResponse;
use Illuminate\Http\{Request,JsonResponse};
use Illuminate\Support\Facades\{Auth,DB,Hash};
use Illuminate\Support\Str;

final class IdentityController
{
    public function __construct(private IdentityTokens $tokens, private AccessControl $access) {}
    private function normalize(Request $request): void
    {
        if (is_string($request->input('email'))) $request->merge(['email'=>strtolower(trim($request->input('email')))]);
    }
    private function passwordRules(): array
    {
        return ['required','string','min:12','confirmed',function ($attribute,$value,$fail) { if (is_string($value) && (strlen($value)>72 || str_contains($value,"\0"))) $fail('Password must be at most 72 bytes and contain no null characters.'); }];
    }
    public function csrf(Request $request): JsonResponse
    {
        return ApiResponse::success($request,['csrf_token'=>$request->session()->token()]);
    }
    public function register(Request $request): JsonResponse
    {
        $this->normalize($request);
        $data = $request->validate(['email'=>['required','string','email:rfc','max:254'],'full_name'=>['required','string','max:150'],'password'=>$this->passwordRules(), 'role'=>'prohibited','organisation_id'=>'prohibited','status'=>'prohibited','email_verified_at'=>'prohibited']);
        $id = (string) Str::uuid();
        $created = DB::transaction(function () use ($request,$data,$id) {
            $count = DB::table('haulhub.users')->insertOrIgnore(['id'=>$id,'email'=>$data['email'],'full_name'=>$data['full_name'],'password_hash'=>Hash::make($data['password'])]);
            if ($count) IdentityAudit::write($request,'account.registered',$id);
            return $count;
        });
        if ($created) $this->tokens->issue($data['email'],'verify_email');
        return ApiResponse::success($request,['message'=>'If eligible, an email verification code will be sent.'],202);
    }
    public function login(Request $request): JsonResponse
    {
        $this->normalize($request);
        $data = $request->validate(['email'=>['required','string','email:rfc','max:254'],'password'=>['required','string','max:72']]);
        if (strlen($data['password'])>72 || str_contains($data['password'],"\0") || !Auth::guard('web')->attempt(['email'=>$data['email'],'password'=>$data['password'],'status'=>'active'],false)) {
            IdentityAudit::write($request,'login.failed');
            return ApiResponse::error($request,'INVALID_CREDENTIALS','Invalid credentials.',401);
        }
        $user = Auth::guard('web')->user();
        $request->session()->regenerate(true);
        $request->session()->put('haulhub_password_fingerprint',hash('sha256',$user->password_hash));
        IdentityAudit::write($request,'login.succeeded',$user->id);
        return ApiResponse::success($request,$this->profile($user)+['csrf_token'=>$request->session()->token()]);
    }
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success($request,$this->profile(Auth::guard('web')->user()));
    }
    private function profile(HaulHubUser $user): array
    {
        return ['user'=>['id'=>$user->id,'email'=>$user->email,'full_name'=>$user->full_name,'email_verified'=>boolval($user->email_verified_at)],'memberships'=>$this->access->memberships($user)];
    }
    public function logout(Request $request): JsonResponse
    {
        $user = Auth::guard('web')->user();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($user instanceof HaulHubUser) IdentityAudit::write($request,'logout',$user->id);
        return ApiResponse::success($request,['message'=>'Signed out.','csrf_token'=>$request->session()->token()]);
    }
    public function resend(Request $request): JsonResponse { return $this->issue($request,'verify_email'); }
    public function resetRequest(Request $request): JsonResponse { return $this->issue($request,'reset_password'); }
    private function issue(Request $request,string $purpose): JsonResponse
    {
        $this->normalize($request);
        $data = $request->validate(['email'=>['required','string','email:rfc','max:254']]);
        $this->tokens->issue($data['email'],$purpose);
        return ApiResponse::success($request,['message'=>'If eligible, a code will be sent.'],202);
    }
    public function verify(Request $request): JsonResponse { return $this->consume($request,'verify_email'); }
    public function reset(Request $request): JsonResponse { return $this->consume($request,'reset_password'); }
    private function consume(Request $request,string $purpose): JsonResponse
    {
        $this->normalize($request);
        $rules=['email'=>['required','string','email:rfc','max:254'],'token'=>['required','string','regex:/^[a-f0-9]{64}$/D']];
        if ($purpose==='reset_password') $rules['password']=$this->passwordRules();
        $data=$request->validate($rules);
        if (!$this->tokens->consume($request,$data['email'],$purpose,$data['token'],$data['password']??null)) return ApiResponse::error($request,'INVALID_TOKEN','Invalid or expired code.',422);
        if ($purpose==='reset_password') {
            Auth::guard('web')->logout(); $request->session()->invalidate(); $request->session()->regenerateToken();
        }
        return ApiResponse::success($request,['message'=>$purpose==='verify_email'?'Email verified.':'Password reset. Sign in again.','csrf_token'=>$request->session()->token()]);
    }
    public function workspace(Request $request,string $organisation): JsonResponse
    {
        return ApiResponse::success($request,['organisation_id'=>$organisation,'permission'=>'workspace.access']);
    }
}
