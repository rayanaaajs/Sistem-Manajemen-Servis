<?php

function kontenIcons(): array
{
    return [
        'map-pin' => [
            'label' => 'Lokasi',
            'path' => '<path d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>'
        ],

        'message-square' => [
            'label' => 'Pesan',
            'path' => '<path d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/>'
        ],

        'clock' => [
            'label' => 'Waktu',
            'path' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v4l3 3"/>'
        ],

        'settings' => [
            'label' => 'Layanan',
            'path' => '<path d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37a1.724 1.724 0 002.572-1.065z"/><circle cx="12" cy="12" r="3"/>'
        ],

        'phone' => [
            'label' => 'Telepon',
            'path' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2A18 18 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7l.5 3a2 2 0 0 1-.6 2L7.7 10a14 14 0 0 0 6.3 6.3l1.3-1.3a2 2 0 0 1 2-.6l3 .5a2 2 0 0 1 1.7 2Z"/>'
        ],

        'wrench' => [
            'label' => 'Perbaikan',
            'path' => '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4L15 12l-3-3 2.7-2.7Z"/>'
        ],

        'laptop' => [
            'label' => 'Laptop',
            'path' => '<rect x="4" y="3" width="16" height="13" rx="2"/><path d="M4 16 2 20h20l-2-4"/>'
        ],

        'monitor' => [
            'label' => 'Komputer',
            'path' => '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M12 17v4m-4 0h8"/>'
        ],

        'printer' => [
            'label' => 'Printer',
            'path' => '<path d="M6 9V3h12v6M6 17H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6zM18 12h.01"/>'
        ],

        'shield-check' => [
            'label' => 'Garansi',
            'path' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>'
        ],

        'calendar-days' => [
            'label' => 'Jadwal',
            'path' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 15h.01M12 15h.01M16 15h.01"/>'
        ],

        'info' => [
            'label' => 'Informasi',
            'path' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/>'
        ],

        'mail' => [
            'label' => 'Email',
            'path' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>'
        ],

        'store' => [
            'label' => 'Toko',
            'path' => '<path d="M3 10 5 4h14l2 6v2a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0Zm2 5v6h14v-6M10 21v-5h4v5"/>'
        ],

        'headphones' => [
            'label' => 'Bantuan',
            'path' => '<path d="M3 14v-2a9 9 0 0 1 18 0v2M3 14h4v6H5a2 2 0 0 1-2-2Zm18 0h-4v6h2a2 2 0 0 0 2-2Z"/>'
        ],

        'package' => [
            'label' => 'Barang',
            'path' => '<path d="m12 3 9 5v8l-9 5-9-5V8Zm-9 5 9 5 9-5m-9 5v8M7.5 5.5l9 5"/>'
        ],
    ];
}

function kontenIcon(?string $name): string
{
    $icons = kontenIcons();
    $path = $icons[$name]['path'] ?? $icons['info']['path'];

    return '<svg
                width="24"
                height="24"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true">'
                . $path .
            '</svg>';
}

function kontenAktif($value): bool
{
    return in_array($value, [
        true, 1, '1', 't', 'true'
    ], true);
}