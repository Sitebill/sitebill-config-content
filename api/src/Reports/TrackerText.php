<?php

namespace App\Configs\Content\Reports;

use App\Configs\Content\Models\Story;

/**
 * Текст сообщения-трекера сюжета. В отчёт идут только заголовок нашего сюжета, название проекта и стадии: тексты материалов
 * и источников — никогда. Всё, что пришло извне (заголовок, текст ошибки), экранируется: Telegram разбирает HTML-разметку.
 */
final class TrackerText
{
    private const T = [
        'ru' => ['accepted' => 'принят', 'selected' => 'отобран', 'facts' => 'факты', 'draft' => 'черновик', 'checks' => 'проверки', 'review' => 'согласование', 'published' => 'выдача',
            'open' => 'Открыть', 'dismissed' => 'Отклонён', 'score' => 'Оценка', 'story' => 'Сюжет',
            'reason' => ['off_topic' => 'не по теме', 'advert' => 'реклама', 'already_written' => 'уже писали', 'bad_source' => 'плохой источник', 'retracted' => 'источник отозвал материал', 'other' => 'другое'],
            'linked' => 'Группа подключена: сюда будут приходить отчёты контент-фабрики.', 'test' => 'Проверка связи: отчёты приходят сюда.', 'bad_code' => 'Код не найден или истёк. Создайте новую ссылку в админке.', 'not_admin' => 'Подключить группу может только её администратор.', 'info' => 'Этот бот шлёт отчёты контент-фабрики в группы. Чтобы подключить группу, создайте ссылку в админке и отправьте в группе команду /link.'],
        'en' => ['accepted' => 'accepted', 'selected' => 'selected', 'facts' => 'facts', 'draft' => 'draft', 'checks' => 'checks', 'review' => 'approval', 'published' => 'delivery',
            'open' => 'Open', 'dismissed' => 'Dismissed', 'score' => 'Score', 'story' => 'Story',
            'reason' => ['off_topic' => 'off topic', 'advert' => 'advert', 'already_written' => 'already written', 'bad_source' => 'bad source', 'retracted' => 'the source retracted the material', 'other' => 'other'],
            'linked' => 'The group is connected: content factory reports will arrive here.', 'test' => 'Connection check: reports arrive here.', 'bad_code' => 'The code was not found or has expired. Create a new link in the admin.', 'not_admin' => 'Only a group administrator can connect the group.', 'info' => 'This bot sends content factory reports to groups. To connect a group, create a link in the admin and send the /link command in the group.'],
        'sr' => ['accepted' => 'primljeno', 'selected' => 'izabrano', 'facts' => 'činjenice', 'draft' => 'nacrt', 'checks' => 'provere', 'review' => 'odobravanje', 'published' => 'isporuka',
            'open' => 'Otvori', 'dismissed' => 'Odbačeno', 'score' => 'Ocena', 'story' => 'Priča',
            'reason' => ['off_topic' => 'van teme', 'advert' => 'reklama', 'already_written' => 'već objavljeno', 'bad_source' => 'loš izvor', 'retracted' => 'izvor je povukao materijal', 'other' => 'drugo'],
            'linked' => 'Grupa je povezana: ovde će stizati izveštaji fabrike sadržaja.', 'test' => 'Provera veze: izveštaji stižu ovde.', 'bad_code' => 'Kod nije pronađen ili je istekao. Napravite novi link u administraciji.', 'not_admin' => 'Grupu može povezati samo njen administrator.', 'info' => 'Ovaj bot šalje izveštaje fabrike sadržaja u grupe. Da biste povezali grupu, napravite link u administraciji i pošaljite komandu /link u grupi.'],
        'tg' => ['accepted' => 'қабул шуд', 'selected' => 'интихоб шуд', 'facts' => 'далелҳо', 'draft' => 'лоиҳа', 'checks' => 'санҷишҳо', 'review' => 'мувофиқа', 'published' => 'пешниҳод',
            'open' => 'Кушодан', 'dismissed' => 'Рад шуд', 'score' => 'Баҳо', 'story' => 'Сюжет',
            'reason' => ['off_topic' => 'аз мавзӯъ берун', 'advert' => 'реклама', 'already_written' => 'аллакай навишта шудааст', 'bad_source' => 'сарчашмаи бад', 'retracted' => 'сарчашма масолеҳро бозхонд', 'other' => 'дигар'],
            'linked' => 'Гурӯҳ пайваст шуд: ҳисоботҳои фабрикаи мундариҷа ба ин ҷо меоянд.', 'test' => 'Санҷиши пайваст: ҳисоботҳо ба ин ҷо меоянд.', 'bad_code' => 'Рамз ёфт нашуд ё гузашт. Дар админка пайванди нав созед.', 'not_admin' => 'Гурӯҳро танҳо маъмури он метавонад пайваст кунад.', 'info' => 'Ин бот ҳисоботҳои фабрикаи мундариҷаро ба гурӯҳҳо мефиристад. Барои пайвастани гурӯҳ дар админка пайванд созед ва дар гурӯҳ фармони /link-ро фиристед.'],
    ];

    public static function word(string $locale, string $key): string
    {
        $v = (self::T[$locale] ?? self::T['ru'])[$key] ?? self::T['ru'][$key] ?? $key;

        return is_array($v) ? '' : $v;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Стадии по состоянию сюжета: ✅ готово, ⏳ идёт или ждёт, ⚠️ есть замечания, ▫ впереди. */
    public static function stages(Story $s): array
    {
        $running = $s->ai_task && $s->ai_started_at && $s->ai_started_at->gt(now()->subMinutes(10)) ? $s->ai_task : null;
        $checks = (array) $s->checks;
        $chosen = in_array($s->status, ['selected', 'drafting', 'review', 'published'], true);

        return [
            'accepted' => '✅',
            'selected' => $chosen ? '✅' : '▫',
            'facts' => $s->facts_at ? '✅' : ($running === 'facts' ? '⏳' : '▫'),
            'draft' => $s->publication_id ? '✅' : ($running === 'draft' ? '⏳' : '▫'),
            'checks' => $checks ? (collect($checks)->every(fn ($c) => ! empty($c['ok'])) ? '✅' : '⚠️') : '▫',
            'review' => $s->status === 'published' ? '✅' : ($s->status === 'review' ? '⏳' : '▫'),
            'published' => $s->status === 'published' ? '✅' : '▫',
        ];
    }

    public static function render(Story $s, string $project, string $locale, bool $minimal, string $url): string
    {
        $title = $minimal ? self::word($locale, 'story') . ' #' . $s->id : (string) $s->title;
        $lines = ['<b>' . self::e(mb_substr($title, 0, 200)) . '</b>', self::e($project)];

        if ($s->status === 'dismissed') {
            $why = (self::T[$locale] ?? self::T['ru'])['reason'][$s->dismiss_reason] ?? '';
            $lines[] = '🚫 ' . self::word($locale, 'dismissed') . ($why !== '' ? ': ' . self::e($why) : '');
        } else {
            $lines[] = implode(' · ', array_map(fn ($k, $mark) => $mark . ' ' . self::word($locale, $k), array_keys($st = self::stages($s)), $st));
            if ($s->score !== null) {
                $lines[] = self::word($locale, 'score') . ': ' . (int) $s->score;
            }
            if ($s->ai_error) {
                $lines[] = '⚠️ ' . self::e(mb_substr($s->ai_error, 0, 200));
            }
        }
        $lines[] = '<a href="' . self::e($url) . '">' . self::word($locale, 'open') . '</a>';

        return implode("\n", $lines);
    }
}
