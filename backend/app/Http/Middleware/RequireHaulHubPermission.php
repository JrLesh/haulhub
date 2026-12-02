<?php
namespace App\Http\Middleware;

use App\Domain\Identity\AccessControl;
use App\Models\HaulHubUser;
use App\Support\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class RequireHaulHubPermission
{
    public function __construct(private AccessControl $access) {}
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = Auth::guard('web')->user();
        $org = $request->route('organisation');
        if (!$user instanceof HaulHubUser || !is_string($org) || !Str::isUuid($org) || !$this->access->allows($user,$org,$permission)) {
            return ApiResponse::error($request,'FORBIDDEN','Access denied.',403);
        }
        return $next($request);
    }
}
