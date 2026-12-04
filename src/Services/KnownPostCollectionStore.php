<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SocialAutomation\Services;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SocialAutomation\Models\SaAccount;
use Omnichannel\Addons\SocialAutomation\Models\SaJob;
use Omnichannel\Addons\SocialAutomation\Models\SaPackageRelease;
use Omnichannel\Addons\SocialAutomation\Support\SocialAutomationServiceConfig;

final class KnownPostCollectionStore
{
    /** Validate the observation against the fenced Campaign and pinned Collector release. */
    public function validate(SaJob $job, array $pin, array $output, bool $succeeded): ?array
    {
        $data = $output['collection'];
        $manifest = SaPackageRelease::query()->find($pin['release_id'] ?? null)?->manifest;
        $input = $job->payload['input'] ?? [];
        $status = $succeeded ? 'complete' : 'partial';
        $post = $data['post'] ?? null;
        $rows = $data['comments'] ?? null;
        $url = is_string($data['permalink'] ?? null) ? parse_url($data['permalink']) : false;
        $expectedUrl = is_string($input['target_permalink'] ?? null) ? parse_url($input['target_permalink']) : false;
        $siteUrl = SaAccount::query()->find($job->account_id)?->site_url;
        $site = is_string($siteUrl) ? parse_url($siteUrl) : false;
        if (! is_array($data) || ($manifest['result_type'] ?? null) !== 'collection'
            || ($manifest['collection_type'] ?? null) !== 'known_post_v1'
            || ($output['execution_digest'] ?? null) !== ($pin['execution_digest'] ?? null)
            || ($data['version'] ?? null) !== 1 || ($data['platform'] ?? null) !== 'facebook'
            || ($data['status'] ?? null) !== $status || ($data['coverage']['comments'] ?? null) !== $status
            || ! is_string($data['site_key'] ?? null) || $data['site_key'] !== ($job->payload['site_key'] ?? null)
            || ! $this->identifier($data['group'] ?? null) || ! $this->identifier($data['post_id'] ?? null)
            || $data['post_id'] !== ($input['target_post'] ?? null)
            || ! is_array($url) || ! is_array($expectedUrl) || ! is_array($site)
            || ($url['scheme'] ?? null) !== 'http' || ($url['host'] ?? null) !== '127.0.0.1'
            || ! isset($url['port']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || ($url['path'] ?? null) !== '/facebook/groups/'.$data['group'].'/posts/'.$data['post_id']
            || array_diff_assoc($url, $expectedUrl) !== []
            || ($site['scheme'] ?? null) !== $url['scheme'] || ($site['host'] ?? null) !== $url['host']
            || ($site['port'] ?? null) !== $url['port']
            || ! preg_match('~^/facebook/groups/'.preg_quote($data['group'], '~').'(?:/|$)~', $site['path'] ?? '')
            || ! $this->timestamp($data['observed_at'] ?? null)
            || ! is_array($post) || ! is_array($rows) || ! array_is_list($rows) || count($rows) > 250) {
            return null;
        }

        $comments = [];
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['comment_id'] ?? null;
            $parent = $row['parent_comment_id'] ?? null;
            if (! $this->identifier($id) || isset($seen[$id])
                || ($parent !== null && (! $this->identifier($parent) || ! isset($seen[$parent])))) {
                return null;
            }
            $seen[$id] = true;
            $comments[] = ['comment_id' => $id, 'parent_comment_id' => $parent, 'content' => $this->text($row['content'] ?? null, 8000)];
        }

        $metrics = [];
        foreach (['comment_count', 'reaction_count', 'share_count'] as $field) {
            $v = $post['metrics'][$field] ?? null;
            $metrics[$field] = is_int($v) && $v >= 0 ? $v : null;
        }

        return [
            'version' => 1, 'platform' => 'facebook', 'site_key' => $data['site_key'], 'group' => $data['group'],
            'post_id' => $data['post_id'], 'permalink' => $data['permalink'], 'observed_at' => $data['observed_at'],
            'status' => $status,
            'coverage' => ['comments' => $status, 'stop_reason' => $this->text($data['coverage']['stop_reason'] ?? null, 100)],
            'post' => [
                'content' => $this->text($post['content'] ?? null, 32000),
                'author' => $this->text($post['author'] ?? null, 500),
                'published_at' => $this->timestamp($post['published_at'] ?? null) ? $post['published_at'] : null,
                'metrics' => $metrics,
            ],
            'comments' => $comments,
        ];
    }

    /** Called inside the same transaction that persists the terminal attempt. */
    public function store(string $installationId, int $ownerId, array $observation): void
    {
        $key = hash('sha256', json_encode([$installationId, $ownerId, $observation['platform'],
            $observation['site_key'], $observation['group'], $observation['post_id']], JSON_THROW_ON_ERROR));
        $table = DB::connection(SocialAutomationServiceConfig::CONNECTION)->table('sa_collected_posts');
        $table->insertOrIgnore(['scope_key' => $key, 'snapshot' => json_encode($observation, JSON_THROW_ON_ERROR)]);
        $stored = $table->where('scope_key', $key)->lockForUpdate()->value('snapshot');
        $current = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        if (new \DateTimeImmutable($current['observed_at']) > new \DateTimeImmutable($observation['observed_at'])) {
            return;
        }
        foreach ($observation['post']['metrics'] as $name => $value) {
            $observation['post']['metrics'][$name] = $value ?? $current['post']['metrics'][$name];
        }
        foreach (['content', 'author', 'published_at'] as $name) {
            $observation['post'][$name] ??= $current['post'][$name];
        }
        $comments = array_column($current['comments'], null, 'comment_id');
        foreach ($observation['comments'] as $row) {
            $id = $row['comment_id'];
            $row['content'] ??= $comments[$id]['content'] ?? null;
            $comments[$id] = $row;
        }
        $observation['comments'] = array_values($comments);
        $table->where('scope_key', $key)->update(['snapshot' => json_encode($observation, JSON_THROW_ON_ERROR)]);
    }

    private function identifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    private function timestamp(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/D', $value) === 1
            && strtotime($value) !== false;
    }

    private function text(mixed $value, int $limit): ?string
    {
        return is_string($value) ? mb_substr($value, 0, $limit) : null;
    }
}
