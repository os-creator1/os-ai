<?php

namespace App\Library\GbpPublishing;

/**
 * Every URL the publishing client builds is a constant host plus one of these validated resource names, so nothing
 * user-, database- or provider-supplied can steer a request elsewhere.
 */
final class GbpResourceName
{
    private const SEGMENT = '[A-Za-z0-9_-]+';

    public static function location(string $account, string $location): ?string
    {
        $name = trim($account, '/') . '/' . trim($location, '/');

        return self::isLocation($name) ? $name : null;
    }

    public static function isLocation(string $name): bool
    {
        return preg_match('#^accounts/' . self::SEGMENT . '/locations/' . self::SEGMENT . '$#', $name) === 1;
    }

    public static function isReview(string $name): bool
    {
        return preg_match('#^accounts/' . self::SEGMENT . '/locations/' . self::SEGMENT . '/reviews/' . self::SEGMENT . '$#', $name) === 1;
    }

    /** A media upload reference returned by startUpload; only ever used as a path segment we validate here. */
    public static function isUploadRef(string $name): bool
    {
        return preg_match('#^[A-Za-z0-9_-]+$#', $name) === 1 && strlen($name) <= 512;
    }
}
