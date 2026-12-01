<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Store;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SitemapController extends Controller
{
    public function index(): Response
    {
        $xml = Cache::remember('kova_sitemap_xml', now()->addMinutes(15), function (): string {
            return $this->buildXml();
        });

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=900',
        ]);
    }

    protected function buildXml(): string
    {
        $configured = rtrim((string) config('services.frontend.url', env('FRONTEND_URL', 'https://www.kovashops.store')), '/');
        if (app()->environment('production') && ($configured === '' || str_contains($configured, 'localhost') || str_contains($configured, '127.0.0.1'))) {
            $configured = 'https://www.kovashops.store';
        }
        $baseUrl = $configured;
        $today = now()->toAtomString();

        $entries = [
            ['loc' => $baseUrl.'/', 'lastmod' => $today, 'changefreq' => 'daily', 'priority' => '1.0'],
            ['loc' => $baseUrl.'/products', 'lastmod' => $today, 'changefreq' => 'daily', 'priority' => '0.9'],
            ['loc' => $baseUrl.'/promotion', 'lastmod' => $today, 'changefreq' => 'daily', 'priority' => '0.8'],
            ['loc' => $baseUrl.'/free-delivery', 'lastmod' => $today, 'changefreq' => 'daily', 'priority' => '0.8'],
            ['loc' => $baseUrl.'/stores', 'lastmod' => $today, 'changefreq' => 'daily', 'priority' => '0.8'],
            ['loc' => $baseUrl.'/about', 'lastmod' => $today, 'changefreq' => 'monthly', 'priority' => '0.5'],
            ['loc' => $baseUrl.'/become-a-seller', 'lastmod' => $today, 'changefreq' => 'monthly', 'priority' => '0.6'],
            ['loc' => $baseUrl.'/help', 'lastmod' => $today, 'changefreq' => 'monthly', 'priority' => '0.5'],
        ];

        try {
            Store::query()
                ->where('status', 'approved')
                ->whereNotNull('slug')
                ->select(['slug', 'updated_at'])
                ->orderByDesc('updated_at')
                ->chunk(500, function ($stores) use (&$entries, $baseUrl, $today): void {
                    foreach ($stores as $store) {
                        $entries[] = [
                            'loc' => $baseUrl.'/store/'.rawurlencode((string) $store->slug),
                            'lastmod' => $store->updated_at?->toAtomString() ?? $today,
                            'changefreq' => 'weekly',
                            'priority' => '0.7',
                        ];
                    }
                });

            Product::query()
                ->where('status', 'published')
                ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
                ->whereNotNull('slug')
                ->select(['slug', 'updated_at'])
                ->orderByDesc('updated_at')
                ->chunk(500, function ($products) use (&$entries, $baseUrl, $today): void {
                    foreach ($products as $product) {
                        $entries[] = [
                            'loc' => $baseUrl.'/product/'.rawurlencode((string) $product->slug),
                            'lastmod' => $product->updated_at?->toAtomString() ?? $today,
                            'changefreq' => 'weekly',
                            'priority' => '0.8',
                        ];
                    }
                });
        } catch (Throwable) {
        }

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($entries as $entry) {
            $lines[] = '  <url>';
            $lines[] = '    <loc>'.htmlspecialchars($entry['loc'], ENT_XML1 | ENT_COMPAT, 'UTF-8').'</loc>';
            $lines[] = '    <lastmod>'.htmlspecialchars($entry['lastmod'], ENT_XML1 | ENT_COMPAT, 'UTF-8').'</lastmod>';
            $lines[] = '    <changefreq>'.$entry['changefreq'].'</changefreq>';
            $lines[] = '    <priority>'.$entry['priority'].'</priority>';
            $lines[] = '  </url>';
        }

        $lines[] = '</urlset>';

        return implode("\n", $lines)."\n";
    }
}
