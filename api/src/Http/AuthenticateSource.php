<?php

namespace App\Configs\Content\Http;

use App\Configs\Content\Models\Source;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Авторизация поставщика по ключу источника. Тенант определяется по ключу, а не по хосту: браузерные и прокси-запросы
 * приходят под хостом API, и опора на хост дала бы чужого тенанта (docs/roadmap/CONTENT_INGEST_SPEC.md §3).
 */
class AuthenticateSource
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        if (! $plain) {
            return $this->error(401, 'unauthenticated', 'Передайте ключ в заголовке Authorization: Bearer <ключ>.');
        }

        $source = Source::findByKey($plain);
        if (! $source) {
            return $this->error(401, 'unauthenticated', 'Ключ неверен или отозван.');
        }

        $tenant = Tenant::query()->find($source->tenant_id);
        if (! $tenant || $tenant->status === 'suspended') {
            return $this->error(403, 'tenant_suspended', 'Аккаунт приостановлен.');
        }
        if (! $source->active) {
            return $this->error(403, 'source_disabled', 'Источник выключен администратором.');
        }

        app()->instance('currentTenant', $tenant);
        $request->attributes->set('contentSource', $source);

        return $next($request);
    }

    private function error(int $status, string $code, string $message): Response
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }
}
