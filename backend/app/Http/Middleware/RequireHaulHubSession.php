<?php
namespace App\Http\Middleware;

use App\Models\HaulHubUser;
use App\Support\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class RequireHaulHubSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        $fingerprint = $request->session()->get('haulhub_password_fingerprint');
        if (!$user instanceof HaulHubUser || $user->status !== 'active' || !is_string($fingerprint) || !hash_equals(hash('sha256',$user->password_hash),$fingerprint)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return ApiResponse::error($request,'UNAUTHENTICATED','Authentication required.',401);
        }
        return $next($request);
    }
}
