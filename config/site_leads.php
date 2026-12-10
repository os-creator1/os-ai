<?php

/*
| Static sites (sites/<key>/) whose quote form posts leads into a MotionGrove business: POST /site-leads/{key}.
| The registry is the committed file sites/site-leads.json, read once here so `config:cache` bakes it in. A missing or
| unreadable file means no site is registered, and every post is refused.
*/

$registry = [];
$path = base_path('sites/site-leads.json');

if (is_file($path)) {
    $decoded = json_decode((string) file_get_contents($path), true);
    $registry = is_array($decoded) ? $decoded : [];
}

return [
    'sites' => is_array($registry['sites'] ?? null) ? $registry['sites'] : [],
];
