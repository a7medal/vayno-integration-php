<?php

declare(strict_types=1);

namespace Vayno\Integration\Laravel;

use Closure;
use Illuminate\Http\Request;
use Vayno\Integration\SignatureException;
use Vayno\Integration\Webhook;

/**
 * Put it on the route that receives VAYNO's notifications (in routes/api.php, which has no CSRF
 * check). The checked notification is then `$request->attributes->get('vayno_event')`.
 */
final class VerifyVaynoSignature
{
    public function handle(Request $request, Closure $next): mixed
    {
        try {
            $event = Webhook::verify(
                $request->getContent(),
                $request->header('Vayno-Signature'),
                (string) config('vayno.webhook_secret'),
            );
        } catch (SignatureException) {
            return response('', 400);
        }
        $request->attributes->set('vayno_event', $event);

        return $next($request);
    }
}
