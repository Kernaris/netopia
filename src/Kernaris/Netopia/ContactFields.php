<?php

declare(strict_types=1);

namespace Kernaris\Netopia;

use function filter_var;
use function is_array;
use function parse_url;
use function preg_match;
use function trim;

use const FILTER_VALIDATE_URL;

/** @internal */
final class ContactFields
{
    public function isReference(string $reference): bool
    {
        return $reference !== ''
            && $reference === trim($reference)
            && preg_match('/[\x00-\x1f\x7f]/', $reference) === 0;
    }

    public function isHttpsUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && isset($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }
}
