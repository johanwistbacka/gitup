<?php

declare(strict_types=1);

final class GitupLocalPolicyTest extends GitupTestCase
{
    private function installInfo(): void
    {
        $GLOBALS['gitup_test_installed_plugins']['managed/main.php'] = [
            'Name' => 'Managed', 'Version' => '1.0', 'UpdateURI' => 'https://github.com/synthetic/managed',
        ];
    }

    private function cache(): object
    {
        return (object) ['checked' => ['managed/main.php' => '1.0'], 'response' => [
            'managed/main.php' => (object) ['slug' => 'managed', 'new_version' => '2.0', 'package' => 'https://codeload.github.com/synthetic/managed/zip/refs/tags/2.0'],
            'other/main.php' => (object) ['slug' => 'other', 'plugin' => 'other/main.php', 'package' => 'https://downloads.wordpress.org/other.zip'],
        ]];
    }

    public function test_local_imported_cache_is_filtered_without_network_and_keeps_foreign(): void
    {
        $this->installInfo();
        $GLOBALS['gitup_test_environment'] = 'local';
        $input = $this->cache();
        $input->no_update = $input->response;
        $output = gitup_filter_update_cache($input, 'plugin');
        $this->assertFalse(isset($output->response['managed/main.php']));
        $this->assertFalse(isset($output->no_update['managed/main.php']));
        $this->assertSame($input->response['other/main.php'], $output->response['other/main.php']);
        $this->assertTrue(isset($input->response['managed/main.php']), 'Filtering must not mutate shared input.');
        $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
        GitUpUpdater::get_instance()->check_for_update($input);
        GitUpUpdater::get_instance()->check_for_theme_update((object)['checked' => []]);
        $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
    }

    public function test_legacy_production_metadata_gets_exact_basename_without_changing_package(): void
    {
        $this->installInfo();
        $input = $this->cache();
        $output = gitup_filter_update_cache($input, 'plugin');
        $this->assertSame('managed/main.php', $output->response['managed/main.php']->plugin);
        $this->assertSame('https://github.com/synthetic/managed', $output->response['managed/main.php']->id);
        $this->assertSame($input->response['managed/main.php']->package, $output->response['managed/main.php']->package);
        $this->assertFalse(isset($input->response['managed/main.php']->plugin));
    }

    public function test_foreign_package_for_same_managed_component_is_not_claimed(): void
    {
        $this->installInfo();
        $GLOBALS['gitup_test_environment'] = 'local';
        $input = $this->cache();
        $input->response['managed/main.php']->package = 'https://example.test/other.zip';
        $output = gitup_filter_update_cache($input, 'plugin');
        $this->assertSame($input->response['managed/main.php'], $output->response['managed/main.php']);
        $options = ['destination' => '/original', 'hook_extra' => ['plugin' => 'managed/main.php']];
        $this->assertSame($options, apply_filters('upgrader_package_options', $options));
    }

    public function test_existing_theme_is_blocked_in_local_and_linked_theme_in_production(): void
    {
        $root = sys_get_temp_dir() . '/gitup-policy-theme-' . uniqid();
        mkdir($root);
        mkdir($root . '/managed');
        file_put_contents($root . '/managed/style.css', 'uncommitted fixture');
        $GLOBALS['gitup_test_theme_root'] = $root;
        $GLOBALS['gitup_test_installed_themes']['managed'] = new GitupTestTheme([
            'UpdateURI' => 'https://github.com/synthetic/managed',
        ]);
        try {
            $GLOBALS['gitup_test_environment'] = 'local';
            $blocked = apply_filters('upgrader_pre_install', true, ['theme' => 'managed']);
            $this->assertSame('gitup_local_target', $blocked->get_error_code());
            $GLOBALS['gitup_test_environment'] = 'production';
            $this->assertSame(true, apply_filters('upgrader_pre_install', true, ['theme' => 'managed']));
            rename($root . '/managed', $root . '/checkout');
            symlink($root . '/checkout', $root . '/managed');
            $blocked = apply_filters('upgrader_pre_install', true, ['theme' => 'managed']);
            $this->assertSame('gitup_linked_target', $blocked->get_error_code());
            $this->assertSame('uncommitted fixture', file_get_contents($root . '/checkout/style.css'));
            $this->assertSame(true, apply_filters('upgrader_pre_install', true, ['theme' => 'foreign']));
            $this->assertFalse(gitup_target_error('theme', 'new-component', true));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function test_internal_and_parent_links_block_mutation_without_following_external_tree(): void
    {
        $root = sys_get_temp_dir() . '/gitup-policy-nested-' . uniqid();
        mkdir($root);
        mkdir($root . '/managed');
        mkdir($root . '/outside');
        file_put_contents($root . '/outside/dirty', 'uncommitted');
        $GLOBALS['gitup_test_theme_root'] = $root;
        $GLOBALS['gitup_test_installed_themes']['managed'] = new GitupTestTheme([
            'UpdateURI' => 'https://github.com/synthetic/managed',
        ]);
        try {
            symlink($root . '/outside', $root . '/managed/shared');
            $this->assertSame('gitup_linked_target', gitup_guard_upgrader_target(true, ['theme' => 'managed'])->get_error_code());
            $this->assertSame('uncommitted', file_get_contents($root . '/outside/dirty'));
            unlink($root . '/managed/shared');
            symlink($root . '/missing', $root . '/managed/shared');
            $this->assertTrue(gitup_tree_is_unsafe($root . '/managed'));
            symlink($root, $root . '/alias');
            $this->assertTrue(gitup_target_is_linked([$root . '/alias/managed', 'child', 'child/file.php']));
            $this->assertSame('uncommitted', file_get_contents($root . '/outside/dirty'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function test_final_destination_change_is_rejected_before_backup_and_foreign_mapping_is_preserved(): void
    {
        $extra = ['plugin' => 'managed/main.php', 'gitup_package' => true, 'gitup_destination' => '/wrong-destination'];
        $result = apply_filters('upgrader_source_selection', '/source', '/source', new stdClass(), $extra);
        $this->assertSame('gitup_destination_mismatch', $result->get_error_code());
        $options = ['package' => 'https://downloads.wordpress.org/other.zip', 'destination' => '/foreign', 'hook_extra' => ['type' => 'plugin']];
        $mapped = apply_filters('upgrader_package_options', $options);
        $this->assertSame('/foreign', $mapped['destination']);
        $this->assertFalse(isset($mapped['clear_destination']));
        $this->assertFalse(isset($mapped['hook_extra']['gitup_package']));
    }

    public function test_debug_log_does_not_dump_unknown_upgrader_extras(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'gitup-log-policy-');
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        update_option('gitup_debug_mode', '1');
        $sentinel = 'synthetic-private-extra-sentinel';
        try {
            $foreign = ['license' => $sentinel, 'package' => 'https://example.invalid/' . $sentinel];
            apply_filters('upgrader_source_selection', '/source', '/source', new stdClass(), $foreign);
            apply_filters('upgrader_install_package_result', ['destination' => '/foreign'], $foreign);
            apply_filters('upgrader_post_install', true, $foreign, ['destination' => '/foreign']);
            $themeOptions = gitup_build_theme_package_options_filter('managed');
            $themeOptions(['hook_extra' => $foreign]);
            $owned = $foreign + ['gitup_package' => true];
            apply_filters('upgrader_source_selection', '/source', '/source', new stdClass(), $owned);
            apply_filters('upgrader_install_package_result', [], $owned);
            $this->assertFalse(strpos((string) file_get_contents($log), $sentinel) !== false);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    public function test_provider_decisions_on_same_key_survive_new_checks_without_http(): void
    {
        $this->installInfo();
        $GLOBALS['gitup_test_installed_themes']['managed'] = new GitupTestTheme([
            'UpdateURI' => 'https://github.com/synthetic/managed', 'Version' => '1.0',
        ]);
        foreach (['production', 'development', 'staging'] as $environment) {
            $GLOBALS['gitup_test_environment'] = $environment;
            foreach (['response', 'no_update'] as $bucket) {
                foreach (['plugin' => 'managed/main.php', 'theme' => 'managed'] as $type => $key) {
                    $foreign = ['slug' => 'managed', 'new_version' => '1.0', 'package' => 'https://example.invalid/vendor.zip', 'provider' => 'other'];
                    $entry = $type === 'plugin' ? (object) $foreign : $foreign;
                    $value = (object) ['checked' => [$key => '1.0'], $bucket => [$key => $entry]];
                    $updater = GitUpUpdater::get_instance();
                    $result = $type === 'plugin' ? $updater->check_for_update($value) : $updater->check_for_theme_update($value);
                    $this->assertSame($entry, $result->{$bucket}[$key]);
                    $this->assertFalse(isset($result->rg_releases['managed']));
                }
            }
        }
        $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
        $this->assertFalse(gitup_has_foreign_update($this->cache(), 'plugin', 'managed/main.php'));
        $owned = $this->cache();
        $owned->no_update = $owned->response;
        unset($owned->response);
        $this->assertFalse(gitup_has_foreign_update($owned, 'plugin', 'managed/main.php'));
    }

    public function test_unknown_bucket_shapes_are_preserved_without_network_or_mutation(): void
    {
        $this->installInfo();
        $bucket = (object) ['managed/main.php' => 'unknown'];
        $value = (object) ['checked' => ['managed/main.php' => '1.0'], 'response' => $bucket];
        $result = GitUpUpdater::get_instance()->check_for_update($value);
        $this->assertSame($bucket, $result->response);
        $side = (object) ['unknown' => 'preserve'];
        $theme = (object) ['checked' => ['managed' => '1.0'], 'rg_releases' => $side];
        $result = GitUpUpdater::get_instance()->check_for_theme_update($theme);
        $this->assertSame($side, $result->rg_releases);
        $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
    }

    public function test_backup_and_staging_links_are_blocked_before_mutation(): void
    {
        $this->installInfo();
        $content = WP_CONTENT_DIR;
        $root = sys_get_temp_dir() . '/gitup-backup-sentinel-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/dirty', 'uncommitted sentinel');
        mkdir($content . '/upgrade-temp-backup', 0777, true);
        $extra = ['plugin' => 'managed/main.php', 'temp_backup' => ['src' => WP_PLUGIN_DIR, 'slug' => 'managed', 'dir' => 'plugins']];
        try {
            symlink($root, $content . '/upgrade-temp-backup/plugins');
            $this->assertSame('gitup_linked_backup', gitup_guard_upgrader_target(true, $extra)->get_error_code());
            unlink($content . '/upgrade-temp-backup/plugins');
            mkdir($content . '/upgrade-temp-backup/plugins');
            symlink($root, $content . '/upgrade-temp-backup/plugins/managed');
            $this->assertSame('gitup_linked_backup', gitup_guard_upgrader_target(true, $extra)->get_error_code());
            unlink($content . '/upgrade-temp-backup/plugins/managed');
            mkdir($content . '/upgrade-temp-backup/plugins/managed');
            symlink($root . '/missing', $content . '/upgrade-temp-backup/plugins/managed/broken');
            $this->assertSame('gitup_linked_backup', gitup_guard_upgrader_target(true, $extra)->get_error_code());
            unlink($content . '/upgrade-temp-backup/plugins/managed/broken');
            $this->assertSame(true, gitup_guard_upgrader_target(true, $extra));
            $wrongBackup = $extra;
            $wrongBackup['temp_backup']['src'] = $root;
            $this->assertSame('gitup_backup_target', gitup_guard_upgrader_target(true, $wrongBackup)->get_error_code());
            symlink($root, $content . '/upgrade');
            $this->assertSame('gitup_linked_staging', apply_filters('upgrader_pre_download', false, '/fixture.zip', new stdClass(), $extra)->get_error_code());
            $this->assertSame('uncommitted sentinel', file_get_contents($root . '/dirty'));
        } finally {
            $this->removeDirectory($content);
            $this->removeDirectory($root);
        }
    }

    public function test_foreign_cleanup_alias_is_detected_but_unrelated_alias_is_allowed(): void
    {
        $root = sys_get_temp_dir() . '/gitup-reachable-' . uniqid();
        mkdir($root);mkdir($root . '/managed');mkdir($root . '/unrelated');mkdir($root . '/transitive');
        file_put_contents($root . '/managed/dirty', 'uncommitted');
        $GLOBALS['gitup_test_theme_root'] = $root;
        $GLOBALS['gitup_test_installed_themes']['managed'] = new GitupTestTheme(['UpdateURI' => 'https://github.com/synthetic/managed']);
        try {
            $roots = gitup_managed_target_roots();
            symlink($root . '/managed', $root . '/staging');
            $seen = [];
            $this->assertTrue(gitup_cleanup_reaches_managed_target($root . '/staging', $roots, $seen, true));
            unlink($root . '/staging');
            symlink($root . '/managed', $root . '/transitive/inner');
            symlink($root . '/transitive', $root . '/staging');
            $seen = [];
            $this->assertTrue(gitup_cleanup_reaches_managed_target($root . '/staging', $roots, $seen, true));
            unlink($root . '/staging');
            symlink($root . '/unrelated', $root . '/staging');
            $seen = [];
            $this->assertFalse(gitup_cleanup_reaches_managed_target($root . '/staging', $roots, $seen, true));
            $this->assertSame('uncommitted', file_get_contents($root . '/managed/dirty'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function test_headless_cached_target_preflight_blocks_without_authorizing_package(): void
    {
        $root = sys_get_temp_dir() . '/gitup-headless-preflight-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/dirty', 'uncommitted sentinel');
        if (!is_dir(WP_PLUGIN_DIR)) mkdir(WP_PLUGIN_DIR, 0777, true);
        $link = WP_PLUGIN_DIR . '/headless-preflight';
        symlink($root, $link);
        $key = 'headless-preflight/main.php';
        $package = 'https://codeload.github.com/synthetic/headless/zip/refs/tags/2.0';
        try {
            foreach ([false, true] as $marked) {
                $row = (object) ['slug' => 'headless-preflight', 'new_version' => '2.0', 'package' => $package];
                if ($marked) $row->gitup_repo = 'https://github.com/synthetic/headless';
                $GLOBALS['gitup_test_site_transients']['update_plugins'] = (object) ['response' => [$key => $row]];
                $GLOBALS['gitup_test_environment'] = 'local';
                // No Core installer/download method is invoked. A missing product
                // error fails here, with no possible path to destructive work.
                $reply = apply_filters('upgrader_pre_download', false, $package, new stdClass(), ['plugin' => $key]);
                $this->assertTrue(is_wp_error($reply), 'Product preflight must block; abort before any mutation.');
                $this->assertSame('gitup_linked_target', $reply->get_error_code());
                $this->assertTrue(is_link($link));
                $this->assertSame('uncommitted sentinel', file_get_contents($root . '/dirty'));
                $this->assertFalse(get_transient('gitup_package_' . hash('sha256', $package)));
                $this->assertSame($marked, gitup_owns_update_entry($row, 'plugin', $key));
            }
            $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
        } finally {
            unlink($link);
            $this->removeDirectory($root);
        }
    }

    public function test_marked_headless_cache_is_filtered_and_legacy_schema_only_is_repaired(): void
    {
        $key = 'missing-header/main.php';
        $legacy = (object) ['slug' => 'missing-header', 'new_version' => '2.0', 'package' => 'https://codeload.github.com/synthetic/missing/zip/refs/tags/2.0', 'provider_extra' => 'preserve'];
        foreach (['local', 'production'] as $profile) {
            $GLOBALS['gitup_test_environment'] = $profile;
            foreach (['response', 'no_update'] as $bucket) {
                $marked = clone $legacy;
                $marked->gitup_repo = 'https://github.com/synthetic/missing';
                $value = (object) [$bucket => [$key => $marked]];
                $out = gitup_filter_update_cache($value, 'plugin');
                if ($profile === 'local') {
                    $this->assertFalse(isset($out->{$bucket}[$key]));
                    $this->assertTrue(isset($out->gitup_protected_targets[$key]));
                    $GLOBALS['gitup_test_site_transients']['update_plugins'] = $out;
                    $this->assertTrue(gitup_has_cached_target_evidence('plugin', $key));
                } else {
                    $this->assertSame($key, $out->{$bucket}[$key]->plugin);
                    $this->assertSame($marked->gitup_repo, $out->{$bucket}[$key]->gitup_repo);
                }
                $unknown = gitup_filter_update_cache((object) [$bucket => [$key => $legacy]], 'plugin');
                $this->assertSame($key, $unknown->{$bucket}[$key]->plugin);
                $this->assertFalse(isset($unknown->{$bucket}[$key]->gitup_repo));
                $this->assertSame($legacy->package, $unknown->{$bucket}[$key]->package);
                $this->assertSame($legacy->provider_extra, $unknown->{$bucket}[$key]->provider_extra);
            }
        }
        $foreign = clone $legacy;
        $foreign->plugin = 'provider/valid.php';
        $this->assertSame($foreign, gitup_repair_plugin_schema($foreign, $key));
        $GLOBALS['gitup_test_installed_plugins'][$key] = ['Name' => 'Foreign', 'UpdateURI' => 'https://provider.invalid/update', 'Version' => '1.0'];
        $marked = clone $legacy;
        $marked->gitup_repo = 'https://github.com/synthetic/missing';
        $this->assertFalse(gitup_owns_update_entry($marked, 'plugin', $key));
        $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
    }

    public function test_linked_target_is_rejected_for_any_package_and_preserves_local_bytes(): void
    {
        $this->installInfo();
        $root = sys_get_temp_dir() . '/gitup-policy-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/work.php', 'uncommitted fixture');
        symlink($root . '/work.php', $root . '/linked.php');
        try {
            $this->assertTrue(gitup_target_is_linked([$root, 'linked.php', 'linked.php']));
            unlink($root . '/linked.php');
            symlink($root . '/missing', $root . '/linked.php');
            $this->assertTrue(gitup_target_is_linked([$root, 'linked.php', 'linked.php']));
            $this->assertSame('uncommitted fixture', file_get_contents($root . '/work.php'));
        } finally {
            unlink($root . '/linked.php');
            unlink($root . '/work.php');
            rmdir($root);
        }
    }

    // Source-only contract: not executed under the current review mandate.
    public function test_cached_only_final_destination_is_protected_without_component_hook_key(): void
    {
        $root = sys_get_temp_dir() . '/gitup-cached-destination-' . uniqid();
        mkdir($root);
        if (!is_dir(WP_PLUGIN_DIR)) mkdir(WP_PLUGIN_DIR, 0777, true);
        $key = 'cached-destination/main.php';
        $link = WP_PLUGIN_DIR . '/cached-destination';
        symlink($root, $link);
        $package = 'https://codeload.github.com/synthetic/cached/zip/refs/tags/2.0';
        try {
            foreach (['response', 'no_update', 'gitup_protected_targets'] as $bucket) {
                $GLOBALS['gitup_test_site_transients']['update_plugins'] = (object) [$bucket => [$key => (object) [
                    'slug' => 'cached-destination', 'new_version' => '2.0', 'package' => $package,
                ]]];
                $GLOBALS['gitup_test_environment'] = 'production';
                // Direct guard only. No installer, download or mutation continuation.
                foreach ([$link, $root] as $destination) {
                    $result = apply_filters('upgrader_source_selection', '/source/cached-destination', '/source', new stdClass(), [
                        'type' => 'plugin', 'action' => 'install', 'gitup_destination' => $destination,
                    ]);
                    $this->assertTrue(is_wp_error($result));
                    $this->assertSame('gitup_linked_target', $result->get_error_code());
                }
                $allowed = apply_filters('upgrader_source_selection', '/source/unrelated-new', '/source', new stdClass(), [
                    'type' => 'plugin', 'action' => 'install', 'gitup_destination' => WP_PLUGIN_DIR,
                ]);
                $this->assertSame('/source/unrelated-new', $allowed);
                $this->assertFalse(get_transient('gitup_package_' . hash('sha256', $package)));
            }
            $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
        } finally {
            unlink($link);
            $this->removeDirectory($root);
        }
    }


    // Source-only contract: not executed under the current review mandate.
    public function test_numeric_theme_key_survives_keyless_alias_destination_guard(): void
    {
        $root = sys_get_temp_dir() . '/gitup-numeric-theme-' . uniqid();
        mkdir($root);
        mkdir($root . '/themes');
        mkdir($root . '/outside');
        symlink($root . '/outside', $root . '/themes/123');
        $GLOBALS['gitup_test_theme_root'] = $root . '/themes';
        $GLOBALS['gitup_test_environment'] = 'production';
        try {
            foreach (['inventory', 'response', 'no_update', 'gitup_protected_targets'] as $origin) {
                $GLOBALS['gitup_test_installed_themes'] = [];
                $GLOBALS['gitup_test_site_transients']['update_themes'] = (object) [];
                if ($origin === 'inventory') {
                    $GLOBALS['gitup_test_installed_themes']['123'] = new GitupTestTheme(['UpdateURI' => 'https://github.com/synthetic/numeric-theme']);
                } else {
                    $GLOBALS['gitup_test_site_transients']['update_themes'] = (object) [$origin => ['123' => [
                        'theme' => 123, 'new_version' => '2.0',
                        'package' => 'https://codeload.github.com/synthetic/numeric-theme/zip/refs/tags/2.0',
                    ]]];
                }
                $this->assertSame(['123'], gitup_known_target_keys('theme'));
                // Different source basename and no theme key: only final alias
                // collision can identify this target. No Core mutation follows.
                foreach ([$root . '/themes/123', $root . '/outside'] as $destination) {
                    $result = apply_filters('upgrader_source_selection', '/source/different-name', '/source', new stdClass(), [
                        'type' => 'theme', 'action' => 'install', 'gitup_destination' => $destination,
                    ]);
                    $this->assertTrue(is_wp_error($result));
                    $this->assertSame('gitup_linked_target', $result->get_error_code());
                }
                $allowed = apply_filters('upgrader_source_selection', '/source/unrelated-new', '/source', new stdClass(), [
                    'type' => 'theme', 'action' => 'install', 'gitup_destination' => $root . '/themes/unrelated-new',
                ]);
                $this->assertSame('/source/unrelated-new', $allowed);
            }
            $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
        } finally {
            $this->removeDirectory($root);
        }
    }


    // Source-only contract: not executed under the current review mandate.
    public function test_numeric_theme_cache_identity_accepts_only_matching_integer_or_string(): void
    {
        $GLOBALS['gitup_test_installed_themes'] = [];
        $row = ['new_version' => '2.0', 'package' => 'https://codeload.github.com/synthetic/numeric-theme/zip/refs/tags/2.0'];
        foreach (['123', 123] as $identity) {
            $this->assertTrue(gitup_protective_cache_entry($row + ['theme' => $identity], 'theme', '123'));
        }
        foreach ([123.0, true, ['123'], (object) ['theme' => '123'], 124, '0123'] as $identity) {
            $this->assertFalse(gitup_protective_cache_entry($row + ['theme' => $identity], 'theme', '123'));
        }
        $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
    }


    // Direct preflight only: no Core run/install/download/restore is invoked.
    public function test_rollback_target_collision_is_rejected_before_download_without_matching_key(): void
    {
        $root = sys_get_temp_dir() . '/gitup-rollback-policy-' . uniqid();
        mkdir($root);
        mkdir($root . '/themes');
        mkdir($root . '/outside');
        file_put_contents($root . '/outside/dirty', 'sentinel');
        if (!is_dir(WP_PLUGIN_DIR)) mkdir(WP_PLUGIN_DIR, 0777, true);
        $GLOBALS['gitup_test_theme_root'] = $root . '/themes';
        $GLOBALS['gitup_test_environment'] = 'production';
        $GLOBALS['gitup_test_installed_plugins'] = [];
        $GLOBALS['gitup_test_installed_themes'] = [];
        try {
            foreach (['plugin', 'theme'] as $type) {
                $slug = $type === 'plugin' ? 'rollback-policy' : '123';
                $base = $type === 'plugin' ? WP_PLUGIN_DIR : $root . '/themes';
                $key = $type === 'plugin' ? $slug . '/main.php' : $slug;
                $link = $base . '/' . $slug;
                symlink($root . '/outside', $link);
                $package = 'https://codeload.github.com/synthetic/rollback-policy/zip/refs/tags/2.0';
                $row = ['new_version' => '2.0', 'package' => $package];
                $row[$type === 'plugin' ? 'slug' : 'theme'] = $type === 'plugin' ? $slug : 123;
                $GLOBALS['gitup_test_site_transients']['update_' . $type . 's'] = (object) ['gitup_protected_targets' => [$key => $row]];
                $oldBackup = WP_CONTENT_DIR . '/upgrade-temp-backup/' . $type . 's/' . $slug;
                mkdir($oldBackup, 0777, true);
                file_put_contents($oldBackup . '/old-version', 'older backup');
                foreach ([[], ['plugin' => 'unrelated/main.php'], ['theme' => 'unrelated']] as $identity) {
                    foreach ([$link, $root . '/outside'] as $restore) {
                        $extra = $identity + ['type' => $type, 'action' => 'update', 'temp_backup' => [
                            'src' => dirname($restore), 'slug' => basename($restore), 'dir' => $type . 's',
                        ]];
                        $result = apply_filters('upgrader_pre_download', false, '/foreign.zip', new stdClass(), $extra);
                        $this->assertTrue(is_wp_error($result));
                        $this->assertSame('gitup_linked_target', $result->get_error_code());
                    }
                }
                if ($type === 'theme') {
                    $extra = ['type' => 'theme', 'temp_backup' => ['src' => $base, 'slug' => 123, 'dir' => 'themes']];
                    $result = apply_filters('upgrader_pre_download', false, '/foreign.zip', new stdClass(), $extra);
                    $this->assertTrue(is_wp_error($result));
                    $this->assertSame('gitup_linked_target', $result->get_error_code());
                }
                $this->assertSame('sentinel', file_get_contents($root . '/outside/dirty'));
                $this->assertSame('older backup', file_get_contents($oldBackup . '/old-version'));
                $this->removeDirectory($oldBackup);
                $this->assertFalse(get_transient('gitup_package_' . hash('sha256', $package)));
                unlink($link);
                $GLOBALS['gitup_test_site_transients']['update_' . $type . 's'] = false;
            }
            // A regular production update and an unrelated provider keep the
            // pre-download contract; the test never continues to a download.
            mkdir($root . '/themes/regular');
            $GLOBALS['gitup_test_installed_themes']['regular'] = new GitupTestTheme(['UpdateURI' => 'https://github.com/synthetic/regular']);
            foreach (['regular', 'unrelated'] as $slug) {
                $extra = ['theme' => $slug, 'temp_backup' => ['src' => $root . '/themes', 'slug' => $slug, 'dir' => 'themes']];
                $this->assertSame(false, apply_filters('upgrader_pre_download', false, '/foreign.zip', new stdClass(), $extra));
            }
            $GLOBALS['gitup_test_environment'] = 'local';
            $extra = ['temp_backup' => ['src' => $root . '/themes', 'slug' => 'regular', 'dir' => 'themes']];
            $result = apply_filters('upgrader_pre_download', false, '/foreign.zip', new stdClass(), $extra);
            $this->assertTrue(is_wp_error($result));
            $this->assertSame('gitup_local_target', $result->get_error_code());
            $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
        } finally {
            if (is_link(WP_PLUGIN_DIR . '/rollback-policy')) unlink(WP_PLUGIN_DIR . '/rollback-policy');
            $this->removeDirectory($root);
        }
    }

}
