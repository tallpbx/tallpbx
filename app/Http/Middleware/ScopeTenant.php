<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\TenantContext;
use App\Support\PanelActor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware that detects the current tenant from the session or
 * authenticated user's default tenant and sets the scoped tenant
 * context on TenantManager.
 *
 * Verifies the user has access to the detected tenant before
 * applying the scope. Uses TenantContext for three-tier resolution:
 * session → authenticated user's default → single-tenant fallback.
 */
class ScopeTenant
{
    /**
     * Handle an incoming request and apply the tenant scope.
     */
    public function handle(Request $request, Closure $next, bool $preserveSelection = false): Response
    {
        $context = app(TenantContext::class);
        $tenant = $context->resolve();

        if ($preserveSelection && $request->session()->has('selected_tenant_id')) {
            abort_if(
                $tenant === null || (string) $tenant->id !== (string) $request->session()->get('selected_tenant_id'),
                403,
                'The selected tenant is unavailable.',
            );
        }

        if ($tenant !== null) {
            if (! $this->verifyTenantAccess($request, (string) $tenant->id)) {
                abort(403, 'You do not have access to the requested tenant.');
            }

            $context->apply($tenant);
        } elseif (Auth::guard('web')->check()) {
            abort(403, 'No enabled tenant is available for this account.');
        } else {
            $context->apply(null);
        }

        return $next($request);
    }

    /**
     * Verify that the authenticated user has access to the given tenant.
     */
    protected function verifyTenantAccess(Request $request, string $tenantId): bool
    {
        if (PanelActor::isAdmin()) {
            return true;
        }

        $actor = PanelActor::resolve();

        if ($actor instanceof User) {
            return $actor->isInTenant((int) $tenantId);
        }

        return false;
    }
}
