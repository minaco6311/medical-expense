<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/** PWA の公開資産。個人データを含まず、認証不要。応答は常に no-store（PrivateWebResponse）。 */
final class PwaController
{
    public function manifest(): Response
    {
        $manifest = [
            'name' => config('app.name'),
            'short_name' => '医療費集計ノート',
            'lang' => 'ja',
            'id' => '/',
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#F0F4FA',
            'theme_color' => '#50759e',
            'icons' => [
                ['src' => '/icons/medical-icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/icons/medical-icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ],
        ];

        return response(json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
            ->header('Content-Type', 'application/manifest+json; charset=utf-8');
    }

    public function serviceWorker(): Response
    {
        return response(file_get_contents(resource_path('pwa/service-worker.js')))
            ->header('Content-Type', 'text/javascript; charset=utf-8')
            ->header('Service-Worker-Allowed', '/');
    }

    public function offline(): Response
    {
        return response(file_get_contents(resource_path('pwa/offline.html')))
            ->header('Content-Type', 'text/html; charset=utf-8');
    }
}
