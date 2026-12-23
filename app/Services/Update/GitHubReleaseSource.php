<?php

namespace App\Services\Update;

use App\Contracts\ReleaseSource;
use App\Data\ReleaseData;
use App\Exceptions\UpdateFailedException;
use Illuminate\Support\Facades\Http;

class GitHubReleaseSource implements ReleaseSource
{
    public const string LATEST_RELEASE_URL = 'https://api.github.com/repos/Jeyker-Dev/keystone-companion/releases/latest';

    public const string PHAR_ASSET_NAME = 'keystone-companion';

    public const string CHECKSUM_ASSET_NAME = 'keystone-companion.sha256';

    public function latest(): ReleaseData
    {
        $response = Http::acceptJson()
            ->timeout(15)
            ->get(self::LATEST_RELEASE_URL);

        if (! $response->successful()) {
            throw UpdateFailedException::releaseCheck("GitHub returned HTTP {$response->status()}");
        }

        $tag = $response->json('tag_name');
        $assets = collect($response->json('assets') ?? [])
            ->keyBy(static fn (mixed $asset): string => is_array($asset) && is_string($asset['name'] ?? null) ? $asset['name'] : '');

        $pharUrl = $assets[self::PHAR_ASSET_NAME]['browser_download_url'] ?? null;
        $checksumUrl = $assets[self::CHECKSUM_ASSET_NAME]['browser_download_url'] ?? null;

        if (! is_string($tag) || ! is_string($pharUrl) || ! is_string($checksumUrl)) {
            throw UpdateFailedException::releaseCheck('the latest release is missing the binary or its checksum');
        }

        return new ReleaseData(ltrim(trim($tag), 'vV'), $pharUrl, $checksumUrl);
    }
}
