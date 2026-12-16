<?php

namespace App\Support;

use App\Models\ClientMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Settings > WhatsApp "Spend": what Meta charged for the company number (pricing_analytics of the WABA, by category and
 * free / paid; Meta is 1-2 days late; cached 3 hours) and the app's own automatic client messages per client (an estimate:
 * Meta does not split the bill per number).
 */
class WhatsAppSpend
{
    /** Used for the per-client estimate when Meta has no Utility price for the month yet (India, per message, before GST) */
    public const UTILITY_RATE = 0.115;

    /**
     * @return array{currency: string, cost: float, paid: int, free: int, categories: array<string, array{paid: int, free: int, cost: float}>}
     */
    public static function month(CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = min($month->endOfMonth()->addSecond(), CarbonImmutable::now());

        return Cache::remember('whatsapp-spend-'.$start->format('Y-m'), 3 * 3600, function () use ($start, $end) {
            $response = WhatsApp::graph()->get(WhatsApp::url('/'.config('services.whatsapp.waba_id')), [
                'fields' => 'currency,pricing_analytics.start('.$start->timestamp.').end('.$end->timestamp.').granularity(DAILY)'
                    .'.dimensions(["PRICING_CATEGORY","PRICING_TYPE"])',
            ]);
            WhatsApp::fail($response);

            $out = ['currency' => (string) ($response->json('currency') ?: 'INR'), 'cost' => 0.0, 'paid' => 0, 'free' => 0, 'categories' => []];
            foreach ($response->json('pricing_analytics.data') ?? [] as $set) {
                foreach ($set['data_points'] ?? [] as $point) {
                    $category = ucfirst(strtolower(str_replace('_', ' ', (string) ($point['pricing_category'] ?? 'other'))));
                    $free = ($point['pricing_type'] ?? 'REGULAR') !== 'REGULAR';
                    $volume = (int) ($point['volume'] ?? 0);
                    $cost = (float) ($point['cost'] ?? 0);
                    $out['categories'][$category] ??= ['paid' => 0, 'free' => 0, 'cost' => 0.0];
                    $out['categories'][$category][$free ? 'free' : 'paid'] += $volume;
                    $out['categories'][$category]['cost'] += $cost;
                    $out[$free ? 'free' : 'paid'] += $volume;
                    $out['cost'] += $cost;
                }
            }
            ksort($out['categories']);

            return $out;
        });
    }

    /**
     * The app's automatic messages sent to each client this month, with an estimate at the month's Utility price per message.
     *
     * @return \Illuminate\Support\Collection<int, array{client: string, count: int, kinds: array<string, int>, cost: float}>
     */
    public static function perClient(CarbonImmutable $month, ?array $spend): \Illuminate\Support\Collection
    {
        $utility = $spend['categories']['Utility'] ?? null;
        $rate = $utility && $utility['paid'] > 0 ? $utility['cost'] / $utility['paid'] : self::UTILITY_RATE;

        return ClientMessage::with('client:id,name')->where('status', 'sent')
            ->whereBetween('sent_at', [$month->startOfMonth(), $month->endOfMonth()])->get()
            ->groupBy('client_id')
            ->map(fn ($rows) => ['client' => $rows->first()->client?->name ?? '-', 'count' => $rows->count(),
                'kinds' => $rows->countBy('kind')->all(), 'cost' => round($rows->count() * $rate, 2)])
            ->sortByDesc('count')->values();
    }
}
