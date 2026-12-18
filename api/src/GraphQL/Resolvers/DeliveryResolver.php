<?php

namespace App\Configs\Content\GraphQL\Resolvers;

use App\Configs\Content\Delivery\DeliveryService;
use App\Configs\Content\Jobs\DeliverJob;
use App\Configs\Content\Models\Delivery;
use App\Configs\Content\Models\Destination;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Publication;
use App\Services\Media\UrlGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Назначения доставки и сама доставка публикаций. Значения заголовков наружу не отдаются, только их имена. */
class DeliveryResolver
{
    public function __construct(private readonly DeliveryService $service) {}

    public function destinations(): array
    {
        return Destination::query()->orderBy('name')->get()->map(fn ($d) => $this->row($d))->all();
    }

    public function save(mixed $root, array $args): array
    {
        $in = $args['input'];
        $dest = ! empty($args['id']) ? Destination::query()->findOrFail($args['id']) : new Destination(['type' => $in['type'] ?? '']);
        if (! $dest->exists && ! in_array($in['type'] ?? '', Destination::TYPES, true)) {
            throw ValidationException::withMessages(['input.type' => 'Allowed values: site_news, webhook.']);
        }
        if (! empty($in['project_id']) && ! Project::query()->whereKey($in['project_id'])->exists()) {
            throw ValidationException::withMessages(['input.project_id' => 'Project not found.']);
        }
        $cfg = (array) $dest->config;
        $text = fn (string $k, int $max) => array_key_exists($k, $in) ? mb_substr(trim((string) $in[$k]), 0, $max) : null;
        foreach (['url' => 500, 'method' => 8, 'body' => 4000, 'body_format' => 5, 'ref_path' => 100, 'retract_url' => 500, 'retract_method' => 8, 'retract_body' => 2000, 'locale' => 2, 'category' => 100, 'ai_label_text' => 200] as $k => $max) {
            if (($v = $text($k, $max)) !== null) {
                $cfg[$k] = $v;
            }
        }
        if (! empty($cfg['method']) && ! in_array(strtoupper($cfg['method']), ['POST', 'PUT', 'PATCH'], true)) {
            throw ValidationException::withMessages(['input.method' => 'Allowed values: POST, PUT, PATCH.']);
        }
        if (! empty($cfg['retract_method']) && ! in_array(strtoupper($cfg['retract_method']), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw ValidationException::withMessages(['input.retract_method' => 'Allowed values: POST, PUT, PATCH, DELETE.']);
        }
        if (! empty($cfg['body_format']) && ! in_array($cfg['body_format'], ['json', 'text'], true)) {
            throw ValidationException::withMessages(['input.body_format' => 'Allowed values: json, text.']);
        }
        if (($dest->type ?? $in['type']) === 'webhook') {
            // Шаблонные адреса проверяются после подстановки; здесь — что схема и хост вообще похожи на http(s) к публичному адресу.
            foreach (['url', 'retract_url'] as $k) {
                if (! empty($cfg[$k]) && ! preg_match('~^https?://[^\s{}]+~i', $cfg[$k])) {
                    throw ValidationException::withMessages(["input.$k" => 'An http(s) address is expected.']);
                }
                if (! empty($cfg[$k]) && ! UrlGuard::isPublicHttpUrl(preg_replace('/\{\{[^}]*\}\}/', 'x', $cfg[$k]))) {
                    throw ValidationException::withMessages(["input.$k" => 'The address points to a local or internal network.']);
                }
            }
            if (empty($cfg['url'])) {
                throw ValidationException::withMessages(['input.url' => 'The address is required.']);
            }
        }
        // Заголовки заменяются целиком, если пришли; не пришли — остаются прежние (значения наружу не отдаются).
        if (array_key_exists('headers', $in) && $in['headers'] !== null) {
            $cfg['headers'] = collect($in['headers'])->filter(fn ($h) => preg_match('/^[A-Za-z0-9-]{1,60}$/', (string) ($h['name'] ?? '')) && (string) ($h['value'] ?? '') !== '')
                ->mapWithKeys(fn ($h) => [$h['name'] => mb_substr((string) $h['value'], 0, 500)])->all();
        }
        $dest->fill([
            'name' => mb_substr(trim((string) ($in['name'] ?? $dest->name)), 0, 120), 'project_id' => array_key_exists('project_id', $in) ? $in['project_id'] : $dest->project_id,
            'mode' => in_array($in['mode'] ?? $dest->mode ?? 'draft', DeliveryService::MODES, true) ? ($in['mode'] ?? $dest->mode ?? 'draft') : 'draft',
            'allow_auto_publish' => $in['allow_auto_publish'] ?? $dest->allow_auto_publish ?? false, 'active' => $in['active'] ?? $dest->active ?? true, 'config' => $cfg,
        ]);
        if ($dest->name === '') {
            throw ValidationException::withMessages(['input.name' => 'The name is required.']);
        }
        if (Destination::query()->where('name', $dest->name)->when($dest->exists, fn ($q) => $q->where('id', '!=', $dest->id))->exists()) {
            throw ValidationException::withMessages(['input.name' => 'A destination with this name already exists.']);
        }
        $dest->save();

        return $this->row($dest);
    }

    /** С доставками не удаляем (журнал нужен для снятия) — такое назначение выключается. */
    public function delete(mixed $root, array $args): bool
    {
        $dest = Destination::query()->findOrFail($args['id']);
        if (Delivery::query()->where('destination_id', $dest->id)->exists()) {
            $dest->forceFill(['active' => false])->save();

            return false;
        }

        return (bool) $dest->delete();
    }

    public function deliveries(mixed $root, array $args): array
    {
        $names = Destination::query()->pluck('name', 'id');

        return Delivery::query()->where('publication_id', $args['publication_id'])->orderBy('id')->get()->map(fn ($d) => $this->deliveryRow($d, $names))->all();
    }

    public function deliver(mixed $root, array $args): array
    {
        $pub = Publication::query()->findOrFail($args['publication_id']);
        $dest = Destination::query()->findOrFail($args['destination_id']);
        $delivery = $this->service->enqueue($pub, $dest, $args['mode'] ?? null);

        return $this->deliveryRow($delivery->refresh(), [$dest->id => $dest->name]);
    }

    public function retract(mixed $root, array $args): array
    {
        $delivery = Delivery::query()->findOrFail($args['id']);
        if (! in_array($delivery->status, ['sent', 'retract_failed'], true)) {
            throw ValidationException::withMessages(['id' => 'Only a delivered publication can be retracted.']);
        }
        $this->service->retract($delivery, 'manual', Auth::id());

        return $this->deliveryRow($delivery->refresh(), Destination::query()->pluck('name', 'id'));
    }

    public function preview(mixed $root, array $args): array
    {
        return $this->service->preview(Publication::query()->findOrFail($args['publication_id']), Destination::query()->findOrFail($args['destination_id']), $args['mode'] ?? null);
    }

    private function row(Destination $d): array
    {
        $c = (array) $d->config;

        return [
            'id' => $d->id, 'project_id' => $d->project_id, 'name' => $d->name, 'type' => $d->type, 'mode' => $d->mode, 'allow_auto_publish' => $d->allow_auto_publish, 'active' => $d->active,
            'url' => $c['url'] ?? null, 'method' => $c['method'] ?? null, 'body' => $c['body'] ?? null, 'body_format' => $c['body_format'] ?? 'json', 'ref_path' => $c['ref_path'] ?? null,
            'retract_url' => $c['retract_url'] ?? null, 'retract_method' => $c['retract_method'] ?? null, 'retract_body' => $c['retract_body'] ?? null,
            'locale' => $c['locale'] ?? null, 'category' => $c['category'] ?? null, 'ai_label_text' => $c['ai_label_text'] ?? null, 'header_names' => array_keys((array) ($c['headers'] ?? [])),
        ];
    }

    private function deliveryRow(Delivery $d, $names): array
    {
        return [
            'id' => $d->id, 'destination_id' => $d->destination_id, 'destination_name' => (string) ($names[$d->destination_id] ?? ''), 'mode' => $d->mode, 'status' => $d->status,
            'external_ref' => $d->external_ref, 'error' => $d->error, 'attempts' => $d->attempts, 'sent_at' => $d->sent_at?->toIso8601String(),
            'published_at' => $d->published_at?->toIso8601String(), 'retracted_at' => $d->retracted_at?->toIso8601String(), 'retract_reason' => $d->retract_reason,
        ];
    }
}
