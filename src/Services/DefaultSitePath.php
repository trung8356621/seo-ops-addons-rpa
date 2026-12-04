<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SocialAutomation\Services;

use Omnichannel\Addons\SocialAutomation\Models\SaPath;
use Omnichannel\Addons\SocialAutomation\Models\SaSite;

final class DefaultSitePath
{
    public static function ensure(SaSite $site): void
    {
        $paths = SaPath::query()->where('site_id', $site->id);
        if ((clone $paths)->where('is_default', true)->exists()) {
            return;
        }

        $root = (clone $paths)->where('url_pattern', '/')
            ->orderBy('is_authentication')
            ->orderBy('id')
            ->first();
        if ($root !== null) {
            // Preserve every existing field on the reused Path, including timestamps.
            (clone $paths)->whereKey($root->id)->toBase()->update(['is_default' => true]);

            return;
        }

        $key = 'default';
        for ($suffix = 2; (clone $paths)->where('key', $key)->exists(); $suffix++) {
            $key = 'default_'.$suffix;
        }

        SaPath::query()->create([
            'site_id' => $site->id,
            'site_key' => $site->key,
            'key' => $key,
            'name' => 'Default',
            'url_pattern' => '/',
            'is_default' => true,
        ]);
    }
}
