<?php

namespace App\Configs\Content\Http;

use App\Configs\Content\Models\Node;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Авторизация узла сбора по его ключу. Тенант — по ключу, а не по хосту (как у поставщиков).
 * Версия протокола сверяется здесь: неподдерживаемая получает 426 (docs/roadmap/CONTENT_NODE_PROTOCOL.md §7).
 */
class AuthenticateNode
{
    public function handle(Request $request, Closure $next): Response
    {
        $version = $request->header('X-Content-Protocol');
        if ($version !== null && (int) $version !== 1) {
            return response()->json(['error' => 'upgrade_required', 'message' => 'Поддерживается протокол 1.'], 426);
        }

        $plain = $request->bearerToken();
        $node = $plain ? Node::findByKey($plain) : null;
        if (! $node || $node->status === 'revoked') {
            return response()->json(['error' => 'unauthenticated', 'message' => 'Ключ узла неверен или отозван.'], 401);
        }
        $tenant = Tenant::query()->find($node->tenant_id);
        if (! $tenant || $tenant->status === 'suspended') {
            return response()->json(['error' => 'tenant_suspended', 'message' => 'Аккаунт приостановлен.'], 403);
        }

        app()->instance('currentTenant', $tenant);
        $request->attributes->set('contentNode', $node);

        return $next($request);
    }
}
