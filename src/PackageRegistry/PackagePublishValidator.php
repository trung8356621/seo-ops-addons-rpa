<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SocialAutomation\PackageRegistry;

use Omnichannel\Addons\SocialAutomation\Domain\WidgetFormSchema;

/**
 * Validate Admin → SEO-OPS package publish payloads (no DB).
 *
 * Kinds:
 * - script  — immutable RPA Script release (variables/steps/assets/video demo)
 * - widget  — form layer over a Script (or legacy steps-only widget)
 * - workflow — sequential Widget composition
 */
final class PackagePublishValidator
{
    public const MAX_MANIFEST_BYTES = 1_048_576; // 1 MiB

    public const KINDS = ['script', 'widget', 'workflow'];

    /** @var list<string> */
    private const FORBIDDEN_EXECUTABLE = [
        'code', 'executable', 'eval', 'cookies', 'credentials',
        'account_switch', 'switch_account', 'change_account',
    ];

    public function __construct(
        private readonly WidgetFormSchema $widgetForms = new WidgetFormSchema,
        private readonly ?\Closure $actionTagChecker = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array{allow_missing_video_demo?: bool, allow_recovery_handler?: bool}  $options
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, errors: list<string>}
     */
    public function validate(array $input, array $options = []): array
    {
        $errors = [];

        $packageKey = trim((string) ($input['package_key'] ?? ''));
        if ($packageKey === '' || ! preg_match('/^[a-z0-9][a-z0-9._-]{1,126}[a-z0-9]$/', $packageKey)) {
            $errors[] = 'package_key_invalid';
        }

        $kind = strtolower(trim((string) ($input['kind'] ?? '')));
        if (! in_array($kind, self::KINDS, true)) {
            $errors[] = 'kind_invalid';
        }

        $isAuthentication = filter_var($input['is_authentication'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($isAuthentication && $kind !== 'script') {
            $errors[] = 'is_authentication_requires_script_kind';
        }

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            $errors[] = 'name_invalid';
        }

        $version = trim((string) ($input['version'] ?? ''));
        $scriptVersion = $kind === 'script'
            && preg_match('/^(?:[1-9][0-9]*|[1-9][0-9]*\.0\.0)$/', $version) === 1;
        if ($version === '' || ($kind === 'script'
            ? ! $scriptVersion
            : ! preg_match('/^[0-9]+\.[0-9]+\.[0-9]+([.-][A-Za-z0-9.-]+)?$/', $version))) {
            $errors[] = 'version_invalid';
        }

        $schemaVersion = (int) ($input['schema_version'] ?? 0);
        if ($schemaVersion < 1) {
            $errors[] = 'schema_version_invalid';
        }

        $manifest = $input['manifest'] ?? null;
        if (! is_array($manifest)) {
            $errors[] = 'manifest_required';
            $manifest = [];
        }

        $encoded = json_encode($manifest);
        if ($encoded === false || strlen($encoded) > self::MAX_MANIFEST_BYTES) {
            $errors[] = 'manifest_too_large';
        }

        foreach (self::FORBIDDEN_EXECUTABLE as $forbidden) {
            if (array_key_exists($forbidden, $manifest)) {
                $errors[] = 'manifest_forbidden_field:'.$forbidden;
            }
        }
        // Top-level "script" remains forbidden (executable handoff). Script kind uses script_id / variables / steps.
        if (array_key_exists('script', $manifest)) {
            $errors[] = 'manifest_forbidden_field:script';
        }

        $providedDigest = strtolower(trim((string) ($input['content_digest'] ?? '')));
        if ($providedDigest !== '' && ! PackageDigest::isValidHex($providedDigest)) {
            $errors[] = 'content_digest_invalid';
        }

        $runtime = $input['runtime_compatibility'] ?? null;
        if ($runtime !== null && ! is_array($runtime)) {
            $errors[] = 'runtime_compatibility_invalid';
        }

        $deps = $input['dependencies'] ?? [];
        if (! is_array($deps)) {
            $errors[] = 'dependencies_invalid';
            $deps = [];
        }

        $normalizedDeps = [];
        foreach ($deps as $i => $dep) {
            if (! is_array($dep)) {
                $errors[] = 'dependency_invalid:'.$i;
                continue;
            }
            $depKey = trim((string) ($dep['package_key'] ?? ''));
            $depVersion = trim((string) ($dep['version'] ?? ''));
            $depDigest = strtolower(trim((string) ($dep['content_digest'] ?? '')));
            if ($depKey === '' || $depVersion === '' || ! PackageDigest::isValidHex($depDigest)) {
                $errors[] = 'dependency_invalid:'.$i;
                continue;
            }
            if ($depKey === $packageKey) {
                $errors[] = 'dependency_self_reference:'.$i;
                continue;
            }
            $normalizedDeps[] = [
                'package_key' => $depKey,
                'version' => $depVersion,
                'content_digest' => $depDigest,
            ];
        }

        if ($kind === 'workflow') {
            foreach ($this->validateWorkflowComposition($manifest, $normalizedDeps) as $err) {
                $errors[] = $err;
            }
        } elseif ($kind === 'widget') {
            foreach ($this->validateWidgetManifest($manifest, $normalizedDeps) as $err) {
                $errors[] = $err;
            }
        } elseif ($kind === 'script') {
            $allowMissingVideoDemo = (bool) ($options['allow_missing_video_demo'] ?? false);
            $isRecoveryHandler = ($manifest['runtime_contract'] ?? null) === 'recovery_handler_v1';
            if ($isRecoveryHandler) {
                $supported = $this->isSupportedRecoveryHandler($manifest)
                    && ! $isAuthentication
                    && empty($input['action_tag_key'])
                    && empty($input['script_request_id'])
                    && $normalizedDeps === [];
                if (! $supported) {
                    $errors[] = 'recovery_handler_structure_invalid';
                }
                $allowMissingVideoDemo = $supported && ($options['allow_recovery_handler'] ?? false) === true;
            }
            foreach ($this->validateScriptManifest($manifest, $allowMissingVideoDemo) as $err) {
                $errors[] = $err;
            }
            foreach ($this->validateAndNormalizeVerifierMetadata($manifest) as $err) {
                $errors[] = $err;
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => array_values(array_unique($errors))];
        }

        $canonical = [
            'package_key' => $packageKey,
            'kind' => $kind,
            'version' => $version,
            'schema_version' => $schemaVersion,
            'manifest' => $manifest,
            'dependencies' => $normalizedDeps,
            'runtime_compatibility' => is_array($runtime) ? $runtime : [],
        ];
        $computedDigest = PackageDigest::sha256OfCanonicalJson($canonical);

        if ($providedDigest !== '' && ! PackageDigest::equals($providedDigest, $computedDigest)) {
            return ['ok' => false, 'errors' => ['content_digest_mismatch']];
        }

        return [
            'ok' => true,
            'data' => [
                'package_key' => $packageKey,
                'kind' => $kind,
                'name' => $name,
                'description' => isset($input['description']) ? trim((string) $input['description']) : null,
                'version' => $version,
                'schema_version' => $schemaVersion,
                'manifest' => $manifest,
                'runtime_compatibility' => is_array($runtime) ? $runtime : null,
                'dependencies' => $normalizedDeps,
                'content_digest' => $computedDigest,
                'is_authentication' => $isAuthentication,
            ],
        ];
    }

    /** @param array<string, mixed> $manifest */
    private function isSupportedRecoveryHandler(array $manifest): bool
    {
        $steps = $manifest['steps'] ?? null;
        $step = is_array($steps) && array_is_list($steps) && count($steps) === 1 ? $steps[0] : null;

        $outputs = [
            ['key' => 'status', 'type' => 'text'],
            ['key' => 'message', 'type' => 'text'],
            ['key' => 'runId', 'type' => 'text'],
            ['key' => 'scenarioId', 'type' => 'text'],
        ];

        return array_diff(array_keys($manifest), [
            'runtime_contract', 'script_id', 'result_type', 'variables', 'outputs', 'steps',
            'runtime_requirements', 'assets', 'zoom', 'default_pattern', 'groups', 'video_demo',
        ]) === []
            && is_array($step)
            && array_diff(array_keys($step), ['id', 'version', 'name', 'action', 'targetSource', 'target']) === []
            && is_string($step['id'] ?? null) && trim($step['id']) !== ''
            && is_int($step['version'] ?? null) && $step['version'] >= 1
            && is_string($step['name'] ?? null)
            && ($step['action'] ?? null) === 'CLICK_TARGET'
            && ($step['targetSource'] ?? null) === 'recovery_runtime'
            && ($step['target'] ?? null) === 'click_coordinates'
            && ($manifest['variables'] ?? null) === []
            && ($manifest['assets'] ?? []) === []
            && ($manifest['groups'] ?? []) === []
            && ($manifest['default_pattern'] ?? ['values' => []]) === ['values' => []]
            && in_array($manifest['outputs'] ?? [], [[], $outputs], true)
            && ($manifest['result_type'] ?? 'status') === 'status';
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    private function validateScriptManifest(array $manifest, bool $allowMissingVideoDemo = false): array
    {
        $errors = [];
        $scriptId = trim((string) ($manifest['script_id'] ?? ''));
        if ($scriptId === '' || mb_strlen($scriptId) > 128) {
            $errors[] = 'script_id_required';
        }

        $variables = $manifest['variables'] ?? null;
        if (! is_array($variables) || ! array_is_list($variables)) {
            $errors[] = 'script_variables_required';
        } else {
            $keys = [];
            $ids = [];
            foreach ($variables as $i => $variable) {
                if (! is_array($variable)) {
                    $errors[] = 'script_variable_invalid:'.$i;
                    continue;
                }
                // Stable Creator Variable id — required so Default Pattern / Step bindings survive sync.
                $id = trim((string) ($variable['id'] ?? ''));
                if ($id === '' || isset($ids[$id])) {
                    $errors[] = 'script_variable_id_invalid:'.$i;
                    continue;
                }
                $ids[$id] = true;
                $key = trim((string) ($variable['key'] ?? ''));
                $type = strtolower(trim((string) ($variable['type'] ?? '')));
                if ($key === '' || isset($keys[$key])) {
                    $errors[] = 'script_variable_key_invalid:'.$i;
                    continue;
                }
                if (! in_array($type, ['text', 'file', 'files', 'integer', 'number'], true)) {
                    $errors[] = 'script_variable_type_invalid:'.$i;
                }
                $keys[$key] = true;
            }
        }

        $steps = $manifest['steps'] ?? null;
        $knownPost = ($manifest['result_type'] ?? null) === 'collection' && ($manifest['collection_type'] ?? null) === 'known_post_v1';
        if ($knownPost && (array_key_exists('business_verification', $manifest) || array_key_exists('verification_mode', $manifest))) {
            $errors[] = 'script_collection_verifier_forbidden';
        }
        if (! is_array($steps) || ! array_is_list($steps) || (! $knownPost && $steps === [])) {
            $errors[] = 'script_steps_required';
        } elseif ($knownPost && $steps !== []) {
            $errors[] = 'script_collection_steps_forbidden';
        } else {
            foreach ($steps as $i => $step) {
                if (! is_array($step)) {
                    $errors[] = 'script_step_invalid:'.$i;
                    continue;
                }
                foreach (['code', 'executable', 'eval', 'account_switch', 'switch_account', 'change_account'] as $forbidden) {
                    if (array_key_exists($forbidden, $step)) {
                        $errors[] = 'script_step_forbidden_field:'.$forbidden;
                    }
                }
                // Never coerce Match To — reject incomplete OCR packages instead of stripping.
                $target = $step['target'] ?? null;
                if (is_array($target) && $this->matchToRequiresMissingOcr($target)) {
                    $errors[] = 'script_step_match_to_requires_ocr:'.$i;
                }
            }
        }

        // Opaque pass-through fields (default_pattern / zoom / groups / OCR) must remain on
        // the stored manifest — validator must not whitelist-strip them.

        $video = $manifest['video_demo'] ?? null;
        if ($video === null) {
            if (! $allowMissingVideoDemo) {
                $errors[] = 'script_video_demo_required';
            }
        } elseif (! is_array($video)) {
            $errors[] = 'script_video_demo_invalid';
        } else {
            $ref = trim((string) ($video['artifact_ref'] ?? $video['path'] ?? ''));
            $sha = strtolower(trim((string) ($video['sha256'] ?? '')));
            $mime = strtolower(trim((string) ($video['mime'] ?? 'video/webm')));
            $testRunId = trim((string) ($video['test_run_id'] ?? ''));
            if ($ref === '') {
                $errors[] = 'script_video_demo_ref_required';
            }
            if ($sha !== '' && ! PackageDigest::isValidHex($sha)) {
                $errors[] = 'script_video_demo_digest_invalid';
            }
            if (! in_array($mime, ['video/webm', 'video/mp4'], true)) {
                $errors[] = 'script_video_demo_mime_invalid';
            }
            if ($testRunId === '') {
                $errors[] = 'script_video_demo_test_run_required';
            }
            if (array_key_exists('audio', $video) && $video['audio'] === true) {
                $errors[] = 'script_video_demo_audio_forbidden';
            }
            if (array_key_exists('desktop_capture', $video) && $video['desktop_capture'] === true) {
                $errors[] = 'script_video_demo_desktop_forbidden';
            }
        }

        $resultTypeRaw = $manifest['result_type'] ?? 'status';
        if ($resultTypeRaw !== null && ! is_string($resultTypeRaw) && ! is_int($resultTypeRaw) && ! is_float($resultTypeRaw)) {
            $errors[] = 'script_result_type_invalid';
            $resultType = '';
        } else {
            $resultType = is_string($resultTypeRaw)
                ? strtolower(trim($resultTypeRaw))
                : strtolower(trim((string) $resultTypeRaw));
            if ($resultType === '') {
                $resultType = 'status';
            }
            if (! in_array($resultType, ['status', 'collection'], true)) {
                $errors[] = 'script_result_type_invalid';
            }
        }

        if ($resultType === 'collection') {
            $collectionType = trim((string) ($manifest['collection_type'] ?? ''));
            if ($collectionType === '') {
                $errors[] = 'script_collection_type_required';
            } elseif (! preg_match('/^[a-zA-Z0-9._-]+$/', $collectionType)) {
                $errors[] = 'script_collection_type_invalid';
            }
        }

        $actionTagKey = isset($manifest['action_tag_key']) ? trim((string) $manifest['action_tag_key']) : null;
        if ($actionTagKey !== null && $actionTagKey !== '') {
            if (! preg_match('/^[a-zA-Z0-9._-]+$/', $actionTagKey)) {
                $errors[] = 'script_action_tag_key_invalid';
            } elseif ($this->actionTagChecker !== null) {
                if (! ($this->actionTagChecker)($actionTagKey)) {
                    $errors[] = 'action_tag_not_found';
                }
            }
        }

        return $errors;
    }

    /**
     * Fail-closed verifier metadata for Script packages.
     *
     * Official fields: business_verification (primary), verification_mode (legacy alias).
     * Canonical values: wordpress_draft | status_execution | sandbox_post_presence.
     * Accepted aliases: wp_draft → wordpress_draft; status | none → status_execution;
     * sandbox_post | qa_sandbox_post | qa_sandbox_facebook_post → sandbox_post_presence.
     * Undeclared fields remain valid for legacy packages (title / default status fallbacks live on Client).
     *
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    private function validateAndNormalizeVerifierMetadata(array &$manifest): array
    {
        $errors = [];
        $primary = $this->readVerifierField($manifest, 'business_verification');
        $alias = $this->readVerifierField($manifest, 'verification_mode');

        if ($primary['bad_type'] || $alias['bad_type']) {
            $errors[] = 'script_verifier_invalid_type';
        }
        if ($primary['present'] && ! $primary['bad_type'] && $primary['canonical'] === null) {
            $errors[] = 'script_verifier_unsupported';
        }
        if ($alias['present'] && ! $alias['bad_type'] && $alias['canonical'] === null) {
            $errors[] = 'script_verifier_unsupported';
        }
        if (
            $primary['present']
            && $alias['present']
            && is_string($primary['canonical'])
            && is_string($alias['canonical'])
            && $primary['canonical'] !== $alias['canonical']
        ) {
            $errors[] = 'script_verifier_conflict';
        }

        if ($errors !== []) {
            return array_values(array_unique($errors));
        }

        if ($primary['present'] && is_string($primary['canonical'])) {
            $manifest['business_verification'] = $primary['canonical'];
        }
        if ($alias['present'] && is_string($alias['canonical'])) {
            $manifest['verification_mode'] = $alias['canonical'];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array{present: bool, canonical: ?string, bad_type: bool}
     */
    private function readVerifierField(array $manifest, string $key): array
    {
        // Presence-based: omitted key ≠ explicit null / empty string.
        if (! array_key_exists($key, $manifest)) {
            return ['present' => false, 'canonical' => null, 'bad_type' => false];
        }

        $raw = $manifest[$key];
        if ($raw === null) {
            return ['present' => true, 'canonical' => null, 'bad_type' => true];
        }

        if (! is_string($raw)) {
            return ['present' => true, 'canonical' => null, 'bad_type' => true];
        }

        $trimmed = strtolower(trim($raw));
        if ($trimmed === '') {
            // Key present with empty/whitespace — not undeclared; unsupported verifier value.
            return ['present' => true, 'canonical' => null, 'bad_type' => false];
        }

        $canonical = match ($trimmed) {
            'wordpress_draft', 'wp_draft' => 'wordpress_draft',
            'status_execution', 'status', 'none' => 'status_execution',
            'sandbox_post_presence', 'sandbox_post', 'qa_sandbox_post', 'qa_sandbox_facebook_post' => 'sandbox_post_presence',
            default => null,
        };

        return ['present' => true, 'canonical' => $canonical, 'bad_type' => false];
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function matchToRequiresMissingOcr(array $target): bool
    {
        $matchTo = $target['matchTo'] ?? null;
        if (! in_array($matchTo, ['top', 'middle', 'bottom'], true)) {
            return false;
        }
        $ocr = $target['ocr'] ?? null;
        if (! is_array($ocr)) {
            return true;
        }

        return ($ocr['confirmed'] ?? null) !== true;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<array{package_key: string, version: string, content_digest: string}>  $deps
     * @return list<string>
     */
    private function validateWidgetManifest(array $manifest, array $deps): array
    {
        $errors = [];

        $steps = $manifest['steps'] ?? null;
        if (is_array($steps)) {
            foreach ($steps as $i => $step) {
                if (! is_array($step)) {
                    $errors[] = 'widget_step_invalid:'.$i;
                    continue;
                }
                foreach (['account_switch', 'switch_account', 'change_account', 'account_id'] as $forbidden) {
                    if (array_key_exists($forbidden, $step)) {
                        $errors[] = 'widget_step_forbidden_field:'.$forbidden;
                    }
                }
            }
        }

        $parsed = $this->widgetForms->parse($manifest);
        foreach ($parsed['errors'] as $err) {
            $errors[] = $err;
        }

        $scriptRef = $parsed['script_ref'];
        if (is_array($scriptRef)) {
            $matched = false;
            foreach ($deps as $dep) {
                if (
                    $dep['package_key'] === $scriptRef['package_key']
                    && $dep['version'] === $scriptRef['version']
                    && PackageDigest::equals($dep['content_digest'], $scriptRef['content_digest'])
                ) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                $errors[] = 'widget_script_dependency_required';
            }
        }

        // New form widgets must bind a Script; legacy steps-only widgets remain valid.
        if ($parsed['fields'] !== [] && $scriptRef === null) {
            $errors[] = 'widget_script_ref_required';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<array{package_key: string, version: string, content_digest: string}>  $deps
     * @return list<string>
     */
    private function validateWorkflowComposition(array $manifest, array $deps): array
    {
        $errors = [];
        $steps = $manifest['steps'] ?? null;
        if (! is_array($steps) || $steps === [] || ! array_is_list($steps)) {
            $errors[] = 'workflow_steps_required';

            return $errors;
        }

        foreach ($steps as $i => $step) {
            if (! is_array($step)) {
                $errors[] = 'workflow_step_invalid:'.$i;
                continue;
            }
            foreach (['account_switch', 'switch_account', 'change_account', 'account_id'] as $forbidden) {
                if (array_key_exists($forbidden, $step)) {
                    $errors[] = 'workflow_step_forbidden_field:'.$forbidden;
                }
            }
            $widgetKey = trim((string) ($step['widget_key'] ?? $step['package_key'] ?? ''));
            $action = trim((string) ($step['action'] ?? ''));
            if ($widgetKey === '' && $action === '') {
                $errors[] = 'workflow_step_empty:'.$i;
            }
        }

        $refsWidgetPackages = false;
        foreach ($steps as $step) {
            if (is_array($step) && trim((string) ($step['widget_key'] ?? $step['package_key'] ?? '')) !== '') {
                $refsWidgetPackages = true;
                break;
            }
        }
        if ($refsWidgetPackages && $deps === []) {
            $errors[] = 'workflow_dependencies_required';
        }

        return $errors;
    }
}
