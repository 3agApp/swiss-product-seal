<?php

namespace App\Http\Middleware;

use App\Concerns\ResolvesRouteOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a distributor out of its workspace until the platform has approved
 * its application.
 *
 * Runs after the membership check, so the organization is known to be the
 * member's own. Managers are sent to the application they still have to
 * finish or wait on; anybody else is told plainly that the organization is
 * not open yet, since there is nothing they can do about it.
 */
class EnsureOrganizationIsActive
{
    use ResolvesRouteOrganization;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $organization = $this->routeOrganization($request);

        if ($organization === null || $organization->isActive()) {
            return $next($request);
        }

        abort_unless($request->user()?->can('viewApplication', $organization), 403, __('This organization is waiting for approval.'));

        return to_route('organizations.application.show', ['organization' => $organization->slug]);
    }
}
