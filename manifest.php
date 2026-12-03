<?php
/**
 * Dynamic Web App Manifest for PWA Installation
 */

require_once __DIR__ . '/config/config.php';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$appName = defined('APP_NAME') ? APP_NAME : 'My Kshethra Yathra';
$shortName = mb_strlen($appName) > 16 ? 'Kshethra Yathra' : $appName;

$manifest = [
    'id' => BASE_URL . '/',
    'name' => $appName,
    'short_name' => $shortName,
    'description' => 'Book sacred temple pilgrimage bus journeys, manage boarding passes, and receive instant trip updates.',
    'start_url' => BASE_URL . '/index.php',
    'scope' => BASE_URL . '/',
    'display' => 'standalone',
    'orientation' => 'portrait',
    'background_color' => '#fdf2f5',
    'theme_color' => '#881337',
    'icons' => [
        [
            'src' => BASE_URL . '/assets/images/pwa-icon-192.png',
            'sizes' => '192x192',
            'type' => 'image/png',
            'purpose' => 'any maskable'
        ],
        [
            'src' => BASE_URL . '/assets/images/pwa-icon-512.png',
            'sizes' => '512x512',
            'type' => 'image/png',
            'purpose' => 'any maskable'
        ]
    ]
];

echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
