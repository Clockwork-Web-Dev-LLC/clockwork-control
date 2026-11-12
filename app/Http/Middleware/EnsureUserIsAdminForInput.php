<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `admin.input:<field>,<value>[,<value>…]` — requires an admin only when the
 * request's `<field>` is one of the listed values.
 *
 * For endpoints that multiplex several actions through one input, where most
 * are routine operator work and one is admin-only (see EnsureUserIsAdmin for
 * the boundary): e.g. comment moderation, where approve/spam/trash are
 * routine but `delete` is permanent.
 */
class EnsureUserIsAdminForInput
{
    public function handle(Request $request, Closure $next, string $field, string ...$values): Response
    {
        $input = $request->input($field);

        if (is_scalar($input) && in_array((string) $input, $values, true)) {
            $user = $request->user();

            if (! $user instanceof User || ! $user->isAdmin()) {
                abort(403, 'This action is limited to administrators.');
            }
        }

        return $next($request);
    }
}
