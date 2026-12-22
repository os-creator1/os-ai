<?php

namespace App\Http\Middleware;

use App\Library\AgencySeo\Sites\SiteOverlay;
use App\Library\SiteLeads\StaticSiteHosts;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a registered static site (sites/<key>/site) at the root of its own hostname, with the site's clean folder URLs.
 *
 * GLOBAL and early, like ResolveCustomDomainWebsite: a hostname listed in sites/site-leads.json under `hosts`
 * (see App\Library\SiteLeads\StaticSiteHosts) is answered here and never reaches the platform router, so none of the
 * platform's own routes exist on it. For any other host this does nothing.
 *
 * What a registered host can reach: GET and HEAD for files inside its own site folder, nothing else.
 *   - `/` and any `folder/` serve the folder's index.html; `folder` and `folder/index.html` redirect to `folder/` (301).
 *   - robots.txt, sitemap.xml, CSS, JS, images, fonts and video are served as files (video with Range support).
 *   - everything else, including dotfiles, traversal attempts and symlinks leaving the folder, is the site's own 404.html.
 *   - any other method is 405.
 *   - `www.<host>` redirects to the apex (nginx normally answers this first; this keeps the app consistent behind it).
 *
 * Files that exist in the platform's public/ folder are served by the web server before PHP runs, so this only ever
 * sees paths that are not such files. tests/Feature/SiteLeads/StaticSiteHostTest has a collision guard that keeps a
 * registered site's top-level names out of public/.
 */
class ServeStaticSiteHost
{
    private const TYPES = [
        'html' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'xml' => 'application/xml',
        'txt' => 'text/plain; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'pdf' => 'application/pdf',
    ];

    public function __construct(private readonly StaticSiteHosts $hosts) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $host = strtolower((string) $request->getHost());
        } catch (SuspiciousOperationException) {
            return $next($request);
        }

        $site = $this->hosts->resolve($host);

        if ($site === null) {
            return $next($request);
        }

        if ($site['www']) {
            return $this->redirect('https://'.$site['host'].$request->getRequestUri());
        }

        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return new Response('Method Not Allowed', 405, ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8']);
        }

        $path = rawurldecode($request->getPathInfo());

        if ($this->unsafe($path)) {
            return $this->notFound($site['root'], $request);
        }

        $relative = ltrim($path, '/');
        $query = $request->getQueryString();
        $suffix = $query === null || $query === '' ? '' : '?'.$query;

        if ($relative === '' || str_ends_with($relative, '/')) {
            $relative .= 'index.html';
        } elseif ($relative === 'index.html' || str_ends_with($relative, '/index.html')) {
            // One address per page: /services/index.html is /services/.
            return $this->redirect($this->encoded(substr($relative, 0, -strlen('index.html'))).$suffix);
        } elseif (is_dir($site['root'].DIRECTORY_SEPARATOR.$relative)) {
            return $this->redirect($this->encoded($relative.'/').$suffix);
        }

        $file = $this->inside($site['root'], $relative);

        if (($overlaid = $this->overlaid($site, $relative, $file, $request)) !== null) {
            return $overlaid;
        }

        return $file === null ? $this->notFound($site['root'], $request) : $this->file($file, $request);
    }

    /**
     * Approved SEO changes (App\Library\AgencySeo\Sites) applied on the way out. Returns null when there is nothing to
     * apply, or when anything at all goes wrong: the site must keep serving its own files without the database.
     */
    private function overlaid(array $site, string $relative, ?string $file, Request $request): ?Response
    {
        $sitemap = $relative === 'sitemap.xml';
        $page = $relative === 'index.html' || str_ends_with($relative, '/index.html');
        // A new page has no folder yet, so "/blog/topic" arrives without the trailing slash.
        $bare = $file === null && ! str_contains(basename($relative), '.');
        if (! $sitemap && ! $page && ! $bare) {
            return null;
        }

        try {
            $changes = SiteOverlay::published($site['key']);
            if ($changes->isEmpty()) {
                return null;
            }

            if ($sitemap) {
                $urls = $changes->where('kind', 'page')->map(fn ($c) => '<url><loc>'.e('https://'.$site['host'].$c->path.'/').'</loc></url>')->implode('');
                if ($file === null || $urls === '') {
                    return null;
                }

                return $this->content(str_replace('</urlset>', $urls.'</urlset>', (string) file_get_contents($file)), self::TYPES['xml'], $request);
            }

            $path = SiteOverlay::normalize('/'.$relative);
            if ($file !== null) {
                $original = (string) file_get_contents($file);
                $html = SiteOverlay::apply($original, $path, $changes);

                return $html === $original ? null : $this->content($html, self::TYPES['html'], $request);
            }

            $virtual = $changes->where('kind', 'page')->where('path', $path)->last();
            if ($virtual === null) {
                return null;
            }
            if ($bare) {
                return $this->redirect($this->encoded(trim($relative, '/').'/'));
            }
            $html = SiteOverlay::page((string) file_get_contents($site['root'].DIRECTORY_SEPARATOR.'index.html'), $virtual, 'https://'.$site['host']);

            return $html === null ? null : $this->content(SiteOverlay::apply($html, $path, $changes), self::TYPES['html'], $request);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private function content(string $body, string $type, Request $request): Response
    {
        $response = new Response($body, 200, ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=300']);
        $response->setEtag(sha1($body));
        $response->isNotModified($request);

        return $response;
    }

    /** Control characters (NUL included), backslashes, any ".." segment and any dotfile or dot-folder segment are never served. */
    private function unsafe(string $path): bool
    {
        if ($path === '' || $path[0] !== '/' || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return true;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment !== '' && $segment[0] === '.') {
                return true;
            }
        }

        return false;
    }

    /** The real file for $relative when it is a regular file that stays inside $root (symlinks resolved), else null. */
    private function inside(string $root, string $relative): ?string
    {
        $real = realpath($root.DIRECTORY_SEPARATOR.$relative);

        if ($real === false || ! is_file($real) || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $real;
    }

    private function notFound(string $root, Request $request): Response
    {
        $page = $this->inside($root, '404.html');

        if ($page === null) {
            return new Response('Not Found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        // A plain Response, not BinaryFileResponse: Symfony sends no file body for a non-2xx binary response.
        return new Response((string) file_get_contents($page), 404, [
            'Content-Type' => self::TYPES['html'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-cache',
        ]);
    }

    private function file(string $path, Request $request): Response
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $response = new BinaryFileResponse($path, 200, [], false);
        $response->headers->set('Content-Type', self::TYPES[$extension] ?? 'application/octet-stream');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', $extension === 'html' ? 'public, max-age=300' : 'public, max-age=86400');
        $response->setAutoEtag();
        $response->setAutoLastModified();

        return $response;
    }

    /** "/" + the relative path with each segment percent-encoded, so a redirect can never carry raw characters. */
    private function encoded(string $relative): string
    {
        return '/'.implode('/', array_map('rawurlencode', explode('/', $relative)));
    }

    private function redirect(string $location): Response
    {
        return new RedirectResponse($location, 301);
    }
}
