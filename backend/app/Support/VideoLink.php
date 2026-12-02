<?php

namespace App\Support;

class VideoLink
{
    public static function parse(?string $url): ?array
    {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);
        $id = null;

        if ($host === 'youtu.be' && preg_match('~^/([A-Za-z0-9_-]{11})/?$~D', $path, $match)) {
            $id = $match[1];
        } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'www.youtube-nocookie.com'], true)) {
            if ($path === '/watch' && is_string($query['v'] ?? null)) {
                $id = $query['v'];
            } elseif (preg_match('~^/(?:embed|shorts|live)/([A-Za-z0-9_-]{11})/?$~D', $path, $match)) {
                $id = $match[1];
            }
        }

        if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $id)) {
            // Build our own player URL. Never accept iframe HTML or forward arbitrary parameters.
            return ['provider' => 'youtube', 'url' => 'https://www.youtube.com/watch?v='.$id,
                'embed_url' => 'https://www.youtube-nocookie.com/embed/'.$id];
        }

        if (in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true)
            && preg_match('~^/(?:video/)?([1-9][0-9]{0,14})(?:/([a-fA-F0-9]{10}))?/?$~D', $path, $match)) {
            $hash = $match[2] ?? $query['h'] ?? null;
            if ($hash !== null && (! is_string($hash) || ! preg_match('/^[a-fA-F0-9]{10}$/D', $hash))) {
                return null;
            }
            $id = $match[1];

            return ['provider' => 'vimeo', 'url' => 'https://vimeo.com/'.$id.($hash ? '/'.$hash : ''),
                'embed_url' => 'https://player.vimeo.com/video/'.$id.($hash ? '?h='.$hash : '')];
        }

        return null;
    }
}
