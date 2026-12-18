<?php

namespace App\Configs\Content\Delivery;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Jobs\DeliverJob;
use App\Configs\Content\Models\Delivery;
use App\Configs\Content\Models\Destination;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\ReviewEvent;
use App\Configs\Content\Models\Story;
use App\Models\BlogPost;
use App\Models\BlogPostTranslation;
use App\Services\Media\UrlGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Доставка публикации в назначение (docs/roadmap/CONTENT_PIPELINE.md §4 шаг 14): идемпотентно, в режиме «скрытая» или «опубликованная»,
 * с возможностью снять. Отправка идёт в очереди; ошибка получателя фиксируется в доставке и в событиях, конвейер она не останавливает.
 */
final class DeliveryService
{
    public const MODES = ['draft', 'published'];

    /** Создаёт (или находит) доставку и ставит отправку в очередь. */
    public function enqueue(Publication $pub, Destination $dest, ?string $mode): Delivery
    {
        $mode ??= $dest->mode;
        if (! in_array($mode, self::MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Allowed values: draft, published.']);
        }
        if (! $dest->active) {
            throw ValidationException::withMessages(['destination_id' => 'The destination is switched off.']);
        }
        if ($dest->project_id && (int) $dest->project_id !== (int) $pub->project_id) {
            throw ValidationException::withMessages(['destination_id' => 'The destination belongs to another project.']);
        }
        if (trim((string) $pub->body) === '' || trim((string) $pub->title) === '') {
            throw ValidationException::withMessages(['publication_id' => 'The publication has no title or text.']);
        }
        // «Опубликованная» уходит только после согласования: черновик в скрытом режиме можно отправить в любой момент.
        if ($mode === 'published' && ! in_array($pub->status, ['ready', 'published'], true)) {
            throw ValidationException::withMessages(['mode' => 'Only an approved publication can be delivered as published.']);
        }

        $delivery = Delivery::query()->firstOrNew(['publication_id' => $pub->id, 'destination_id' => $dest->id]);
        // Уже отправленное не сбрасываем: повторный запрос с тем же содержимым ничего не пошлёт (см. send), с изменённым — обновит.
        $delivery->forceFill(['mode' => $mode] + ($delivery->status === 'sent' ? [] : ['status' => 'pending', 'error' => null, 'retracted_at' => null, 'retract_reason' => null]))->save();
        DeliverJob::dispatch((int) $pub->tenant_id, $delivery->id, 'send')->onQueue(config('content.reports.queue', 'default'));

        return $delivery->refresh();
    }

    /** Отправка. Повтор того же содержимого в том же режиме ничего не шлёт. Бросает исключение при сбое — job повторит. */
    public function send(Delivery $delivery): void
    {
        $pub = Publication::query()->findOrFail($delivery->publication_id);
        $dest = Destination::query()->findOrFail($delivery->destination_id);
        $vars = $this->vars($pub, $dest, $delivery);
        $hash = sha1($delivery->mode . '|' . ($vars['title'] ?? '') . '|' . ($vars['body'] ?? ''));
        if ($delivery->status === 'sent' && $delivery->body_hash === $hash) {
            return;
        }
        $delivery->attempts++;

        try {
            $ref = $dest->type === 'site_news' ? $this->sendSite($delivery, $dest, $vars) : $this->sendWebhook($delivery, $dest, $vars);
        } catch (\Throwable $e) {
            $delivery->forceFill(['status' => 'failed', 'error' => $this->safeError($e, $dest)])->save();
            PipelineEvents::record('delivery.failed', 'publication', $pub->id, ['destination_id' => $dest->id, 'attempt' => $delivery->attempts], 'warn', $pub->project_id);
            throw $e;
        }

        $delivery->forceFill([
            'status' => 'sent', 'error' => null, 'external_ref' => $ref ?? $delivery->external_ref, 'body_hash' => $hash, 'sent_at' => now(),
            'published_at' => $delivery->mode === 'published' ? now() : null,
        ])->save();
        if ($delivery->mode === 'published') {
            $pub->forceFill(['status' => 'published'])->save();
            Story::query()->where('publication_id', $pub->id)->where('status', '!=', 'published')->update(['status' => 'published']);
        }
        PipelineEvents::record('delivered', 'publication', $pub->id, ['destination_id' => $dest->id, 'mode' => $delivery->mode], 'progress', $pub->project_id);
    }

    /** Снять: у сайта — спрятать запись, у webhook — вызвать адрес снятия (если он настроен). $byUser — id редактора, если снял человек. */
    public function retract(Delivery $delivery, string $reason, ?int $byUser = null): Delivery
    {
        if (in_array($delivery->status, ['retracted'], true)) {
            return $delivery;
        }
        $pub = Publication::query()->find($delivery->publication_id);
        $dest = Destination::query()->findOrFail($delivery->destination_id);
        $wasPublished = $delivery->mode === 'published' && $delivery->status === 'sent';

        try {
            $dest->type === 'site_news' ? $this->retractSite($delivery) : $this->retractWebhook($delivery, $dest, $pub, $reason);
            $delivery->forceFill(['status' => 'retracted', 'retracted_at' => now(), 'retract_reason' => mb_substr($reason, 0, 40), 'error' => null])->save();
        } catch (\Throwable $e) {
            $delivery->forceFill(['status' => 'retract_failed', 'error' => $this->safeError($e, $dest)])->save();
            PipelineEvents::record('retract.failed', 'publication', $delivery->publication_id, ['destination_id' => $dest->id], 'critical', $pub?->project_id);

            return $delivery;
        }
        PipelineEvents::record('retracted', 'publication', $delivery->publication_id, ['destination_id' => $dest->id, 'reason' => $reason], $byUser ? 'warn' : 'critical', $pub?->project_id);
        // Редактор снял опубликованное — это сигнал для готовности автопубликации (§7.3).
        if ($byUser && $wasPublished && $pub) {
            ReviewEvent::query()->create(['project_id' => $pub->project_id, 'publication_id' => $pub->id, 'action' => 'unpublished', 'user_id' => $byUser, 'reason' => 'other']);
        }

        return $delivery;
    }

    /** Источник отозвал материал: все отправленные «опубликованные» доставки сюжета снимаются автоматически. */
    public function retractForStory(Story $story): void
    {
        if (! $story->publication_id) {
            return;
        }
        Delivery::query()->where('publication_id', $story->publication_id)->where('status', 'sent')->get()
            ->each(fn (Delivery $d) => $this->retract($d, 'source_retracted'));
    }

    /** Что будет отправлено (без отправки) — для настройки шаблона. */
    public function preview(Publication $pub, Destination $dest, ?string $mode): array
    {
        $vars = $this->vars($pub, $dest, new Delivery(['mode' => $mode ?? $dest->mode]));
        if ($dest->type === 'site_news') {
            return ['url' => null, 'method' => null, 'body' => json_encode(['title' => $vars['title'], 'slug' => $vars['slug'], 'locale' => $dest->config['locale'] ?? 'ru', 'published' => $vars['mode'] === 'published'], JSON_UNESCAPED_UNICODE)];
        }

        return ['url' => $this->expand((string) ($dest->config['url'] ?? ''), $vars), 'method' => strtoupper((string) ($dest->config['method'] ?? 'POST')), 'body' => $this->body($dest, $vars)];
    }

    // ------------------------------------------------------------------ новости сайта

    private function sendSite(Delivery $delivery, Destination $dest, array $vars): string
    {
        $locale = (string) ($dest->config['locale'] ?? 'ru');
        $locale = in_array($locale, ['ru', 'en', 'sr', 'tg'], true) ? $locale : 'ru';
        $published = $delivery->mode === 'published';

        return DB::transaction(function () use ($delivery, $dest, $vars, $locale, $published) {
            $post = $delivery->external_ref ? BlogPost::query()->find((int) $delivery->external_ref) : null;
            $post ??= new BlogPost(['slug' => $this->freeSlug((string) $vars['slug'])]);
            $post->fill([
                'category' => mb_substr((string) ($dest->config['category'] ?? 'News'), 0, 100), 'is_published' => $published,
                'published_at' => $published ? ($post->published_at ?? now()) : null,
                'reading_time' => max(1, (int) ceil(str_word_count((string) $vars['body'], 0, 'абвгдеёжзийклмнопрстуфхцчшщъыьэюяАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ') / 200)),
            ])->save();
            $label = ! empty($dest->config['ai_label_text']) ? "\n" . '<p><em>' . e((string) $dest->config['ai_label_text']) . '</em></p>' : '';
            BlogPostTranslation::query()->updateOrCreate(['blog_post_id' => $post->id, 'locale' => $locale], [
                'title' => mb_substr((string) $vars['title'], 0, 250), 'excerpt' => Str::limit((string) $vars['body'], 240), 'content' => $vars['body_html'] . $label,
            ]);

            return (string) $post->id;
        });
    }

    private function retractSite(Delivery $delivery): void
    {
        BlogPost::query()->whereKey((int) $delivery->external_ref)->update(['is_published' => false]);
    }

    private function freeSlug(string $slug): string
    {
        $base = $slug !== '' ? $slug : 'news';
        $candidate = $base;
        for ($i = 2; BlogPost::query()->where('slug', $candidate)->exists(); $i++) {
            $candidate = $base . '-' . $i;
        }

        return $candidate;
    }

    // ------------------------------------------------------------------ webhook

    private function sendWebhook(Delivery $delivery, Destination $dest, array $vars): ?string
    {
        $cfg = $dest->config;
        $url = $this->expand((string) ($cfg['url'] ?? ''), $vars + ['external_ref' => $delivery->external_ref]);
        $res = $this->request($dest, strtoupper((string) ($cfg['method'] ?? 'POST')), $url, $this->body($dest, $vars));
        if (! $res->successful()) {
            throw new \RuntimeException('HTTP ' . $res->status());
        }

        return $this->ref($res, (string) ($cfg['ref_path'] ?? '')) ?? $delivery->external_ref;
    }

    private function retractWebhook(Delivery $delivery, Destination $dest, ?Publication $pub, string $reason): void
    {
        $cfg = $dest->config;
        if (empty($cfg['retract_url'])) {
            throw new \RuntimeException('retract_not_configured');
        }
        $vars = ($pub ? $this->vars($pub, $dest, $delivery) : []);
        $vars['external_ref'] = (string) $delivery->external_ref;
        $vars['reason'] = $reason;
        $res = $this->request($dest, strtoupper((string) ($cfg['retract_method'] ?? 'DELETE')), $this->expand((string) $cfg['retract_url'], $vars),
            ! empty($cfg['retract_body']) ? Template::render((string) $cfg['retract_body'], $vars, (string) ($cfg['body_format'] ?? 'json')) : null);
        if (! $res->successful()) {
            throw new \RuntimeException('HTTP ' . $res->status());
        }
    }

    private function request(Destination $dest, string $method, string $url, ?string $body): \Illuminate\Http\Client\Response
    {
        UrlGuard::assertPublicHttpUrl($url);
        $format = (string) ($dest->config['body_format'] ?? 'json');
        $req = Http::timeout(15)->withOptions(UrlGuard::redirectOptions(0))->withHeaders((array) ($dest->config['headers'] ?? []))
            ->withBody((string) $body, $format === 'json' ? 'application/json' : 'text/plain')->acceptJson();

        return $req->send(in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? $method : 'POST', $url);
    }

    private function body(Destination $dest, array $vars): string
    {
        $tpl = trim((string) ($dest->config['body'] ?? '')) ?: '{"title":"{{title}}","body":"{{body}}","slug":"{{slug}}","mode":"{{mode}}"}';

        return Template::render($tpl, $vars, (string) ($dest->config['body_format'] ?? 'json'));
    }

    /** Подстановка в адрес: значения кодируются для URL. */
    private function expand(string $url, array $vars): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn ($m) => rawurlencode((string) ($vars[$m[1]] ?? '')), $url);
    }

    private function ref(\Illuminate\Http\Client\Response $res, string $path): ?string
    {
        if ($path === '') {
            return null;
        }
        $v = data_get($res->json(), $path);

        return is_scalar($v) ? mb_substr((string) $v, 0, 200) : null;
    }

    // ------------------------------------------------------------------ общее

    /** Подстановки шаблона. Тексты материалов-источников сюда не попадают — только наша публикация и ссылки на первоисточники. */
    private function vars(Publication $pub, Destination $dest, Delivery $delivery): array
    {
        $story = Story::query()->where('publication_id', $pub->id)->first();
        $urls = $story ? Item::query()->whereIn('id', fn ($q) => $q->select('item_id')->from('content_story_items')->where('story_id', $story->id))->whereNotNull('url')->limit(5)->pluck('url')->all() : [];
        $body = trim((string) $pub->body);
        $html = collect(preg_split('/\n{2,}/', $body) ?: [])->map(fn ($p) => '<p>' . nl2br(e(trim($p))) . '</p>')->implode("\n");

        return [
            'id' => (string) $pub->id, 'title' => trim((string) $pub->title), 'body' => $body, 'body_html' => $html, 'slug' => Str::slug(Str::limit((string) $pub->title, 80, ''), '-', 'ru') ?: 'news-' . $pub->id,
            'tags' => implode(', ', array_filter(array_map(fn ($t) => ltrim(trim($t), '#'), explode(',', str_replace([' #', '#'], [',', ''], (string) $pub->hashtags))))),
            'link' => (string) $pub->link, 'project' => (string) Project::query()->whereKey($pub->project_id)->value('name'), 'mode' => $delivery->mode ?? $dest->mode,
            'sources' => implode(', ', $urls), 'external_ref' => (string) $delivery->external_ref, 'date' => now()->toIso8601String(),
        ];
    }

    /** Текст ошибки для журнала: без адреса и заголовков (в них секреты). */
    private function safeError(\Throwable $e, Destination $dest): string
    {
        $msg = $e->getMessage();
        foreach (array_merge([(string) ($dest->config['url'] ?? ''), (string) ($dest->config['retract_url'] ?? '')], array_values((array) ($dest->config['headers'] ?? []))) as $secret) {
            if ($secret !== '') {
                $msg = str_replace($secret, '***', $msg);
            }
        }

        return mb_substr($msg, 0, 280);
    }
}
