<?php

namespace App\Library\Marketing;

use ArrayAccess;
use Illuminate\Http\Request;
use LogicException;

/**
 * One marketing niche of the shared MotionGrove outreach website (photo booths, photographers, ...).
 *
 * The design, routes, controllers and behaviour are shared. A niche is ONLY: the hostnames that serve it, a few
 * identifiers (the booking-form industry, the analytics niche key), and a content dictionary under resources/niches/<key>.php
 * holding every niche-specific customer-facing string. Adding a niche = one dictionary + one hosts env var (config/marketing.php
 * `landing.niches`); nothing else in the website is duplicated.
 *
 * Views read copy as `$n['landing.eyebrow']` (dot path into the dictionary). A missing key throws, so a niche can never
 * silently show another niche's wording or an empty string; tests assert every niche defines exactly the same keys.
 */
final class Niche implements ArrayAccess
{
    public const DEFAULT = 'photobooth';

    /** @var array<string, self> */
    private static array $loaded = [];

    /** @param array<string, mixed> $copy */
    private function __construct(public readonly string $key, private readonly array $copy) {}

    public static function find(string $key): ?self
    {
        $key = strtolower($key);

        // No container needed: the dictionaries are plain files, so the pure Free Tools logic can read them in a unit test.
        if (preg_match('/\A[a-z0-9_]{1,40}\z/', $key) !== 1 || ! is_file(self::path($key))) {
            return null;
        }

        return self::$loaded[$key] ??= new self($key, require self::path($key));
    }

    public static function get(string $key = self::DEFAULT): self
    {
        return self::find($key) ?? throw new LogicException('Unknown marketing niche: '.$key);
    }

    /** Every niche that has a dictionary. @return list<string> */
    public static function keys(): array
    {
        $keys = array_map(fn (string $file) => basename($file, '.php'), glob(self::path('*')) ?: []);
        sort($keys);

        return $keys;
    }

    private static function path(string $key): string
    {
        return dirname(__DIR__, 3).'/resources/niches/'.$key.'.php';
    }

    /** Exact, lower-case hostnames (without www) that serve this niche's landing site. @return list<string> */
    public function hosts(): array
    {
        // The original photo booth list keeps its own key, read at request time exactly as before.
        $configured = $this->key === self::DEFAULT
            ? config('marketing.landing.photobooth_hosts', [])
            : config('marketing.landing.niches.'.$this->key, []);

        return array_values(array_filter(array_map(fn ($host) => strtolower(trim((string) $host)), (array) $configured)));
    }

    /** The niche that serves this request's host (apex or www), or null when no niche host matches. */
    public static function forRequest(Request $request): ?self
    {
        return self::forHost($request->getHost());
    }

    public static function forHost(string $host): ?self
    {
        $host = strtolower($host);

        foreach (self::keys() as $key) {
            foreach (self::get($key)->hosts() as $served) {
                if ($host === $served || $host === 'www.'.$served) {
                    return self::get($key);
                }
            }
        }

        return null;
    }

    /** Every niche host plus its www form: what the landing pages answer on. @return list<string> */
    public static function allHosts(): array
    {
        $hosts = [];
        foreach (self::keys() as $key) {
            foreach (self::get($key)->hosts() as $host) {
                $hosts[] = $host;
                $hosts[] = 'www.'.$host;
            }
        }

        return array_values(array_unique($hosts));
    }

    /** Forget the dictionaries read so far (tests that change config). */
    public static function flush(): void
    {
        self::$loaded = [];
    }

    /** The copy at a dot path; arrays (lists, groups) come back as arrays. */
    public function t(string $path): mixed
    {
        $value = $this->copy;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                throw new LogicException('Niche "'.$this->key.'" has no copy for "'.$path.'".');
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /** @return array<string, mixed> the whole dictionary */
    public function all(): array
    {
        return $this->copy;
    }

    /** Replace {name} placeholders in a copy string. @param array<string, scalar> $replace */
    public function fill(string $path, array $replace): string
    {
        $text = (string) $this->t($path);

        foreach ($replace as $name => $value) {
            $text = str_replace('{'.$name.'}', (string) $value, $text);
        }

        return $text;
    }

    public function offsetExists(mixed $offset): bool
    {
        try {
            $this->t((string) $offset);

            return true;
        } catch (LogicException) {
            return false;
        }
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->t((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Niche copy is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Niche copy is read-only.');
    }
}
