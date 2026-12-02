<?php

namespace App\Support;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;

class ShowcaseLinks
{
    public static function isExternal(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && strcasecmp($host, request()->getHost()) !== 0;
    }

    public static function markdown(string $body): HtmlString
    {
        $host = preg_quote(request()->getHost(), '/');

        return new HtmlString(Str::markdown($body, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'external_link' => [
                'internal_hosts' => "/^{$host}$/i",
                'open_in_new_window' => true,
            ],
        ], [new ExternalLinkExtension]));
    }
}
