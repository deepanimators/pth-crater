<?php

namespace Crater\Space;

use Crater\Models\Setting;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

// Implementation taken from Akaunting - https://github.com/akaunting/akaunting
trait SiteApi
{
    protected static function getRemote($url, $data = [], $token = null)
    {
        $client = new Client(['verify' => true, 'allow_redirects' => false, 'base_uri' => config('marketplace.url').'/']);

        $headers['headers'] = [
            'Accept' => 'application/json',
            'Referer' => url('/'),
            'crater' => \Crater\Support\Updates\AppVersion::current(),
            'Authorization' => 'Bearer '.($token ?: app(\Crater\Support\Modules\MarketplaceSettings::class)->installToken()),
        ];

        $data['http_errors'] = false;

        $data = array_merge($data, $headers);

        try {
            $result = $client->get($url, $data);
        } catch (RequestException $e) {
            $result = $e;
        }

        return $result;
    }
}
