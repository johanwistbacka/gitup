<?php

declare(strict_types=1);

final class GitupGithubApiTransportTest extends GitupTestCase
{
    private const TOKEN = 'synthetic-api-transport-token';

    public function test_rejects_unsafe_authorities_before_http_dispatch(): void
    {
        $urls = [
            null, [], '', 'not a url',
            'http://api.github.com/user',
            '//api.github.com/user',
            'https:////api.github.com/user',
            'https://api.github.com.evil.test/user',
            'https://evil.test/api.github.com/user',
            'https://api.github.com@evil.test/user',
            'https://evil.test@api.github.com/user',
            'https://@api.github.com/user',
            'https://:@api.github.com/user',
            'https://0@api.github.com/user',
            'https://api.github.com:0/user',
            'https://api.github.com:8443/user',
            'https://api.github.com:0443/user',
            'https://api.github.com:/user',
            'https://api.github.com./user',
            'https://api%2egithub.com/user',
            'https://api.github.com%2f@evil.test/user',
            'https://api.github.com\\@evil.test/user',
            'https://api.github.com/repos/a/b/\\evil.test',
            "https://api.github.com/repos/a/b/\tuser",
            "https://api.github.com/user\n",
            "https://api.github.com/user\0",
            ' https://api.github.com/user',
            'https://api.github.com/user?space=raw value',
            'https://api.github.com/user#https://evil.test',
            'https://codeload.github.com/a/b/zip/refs/tags/v1',
        ];
        foreach ($urls as $url) {
            $result = gitup_github_api_get($url, ['headers' => ['Authorization' => 'Bearer ' . self::TOKEN]]);
            $this->assertTrue(is_wp_error($result));
            $this->assertSame('gitup_invalid_api_url', $result->get_error_code());
        }
        $this->assertSame([], $GLOBALS['gitup_test_http_calls']);
    }

    public function test_safe_api_get_overrides_security_args_and_preserves_caller_options(): void
    {
        foreach (['https://api.github.com/user', 'HTTPS://API.GITHUB.COM:443/repos/Any-Org/any.repo/contents/index.php?ref=release%2Fv2'] as $url) {
            $response = $this->response(200, ['login' => 'fixture-user']);
            gitup_test_queue_http_response($url, $response);
            $args = [
                'headers' => ['Authorization' => 'Bearer ' . self::TOKEN, 'Accept' => 'application/vnd.github+json'],
                'timeout' => 17,
                'redirection' => 99,
                'sslverify' => false,
                'gitup_request' => false,
            ];
            $this->assertSame($response, gitup_github_api_get($url, $args));
            $call = $GLOBALS['gitup_test_http_calls'][count($GLOBALS['gitup_test_http_calls']) - 1];
            $this->assertSame($args['headers'], $call['args']['headers']);
            $this->assertSame(17, $call['args']['timeout']);
            $this->assertProtectedCall($call);
        }
    }

    public function test_helper_preserves_transport_errors_and_redirect_responses_without_following(): void
    {
        $url = 'https://api.github.com/user';
        $error = new WP_Error('http_request_failed', 'Synthetic TLS failure');
        gitup_test_queue_http_response($url, $error);
        $this->assertSame($error, gitup_github_api_get($url));
        foreach ([301, 302, 307, 308] as $code) {
            $response = $this->response($code, [], ['location' => 'https://evil.test/collect']);
            gitup_test_queue_http_response($url, $response);
            $this->assertSame($response, gitup_github_api_get($url));
        }
        $this->assertSame(0, gitup_test_http_call_count('https://evil.test/collect'));
        foreach ($GLOBALS['gitup_test_http_calls'] as $call) {
            $this->assertProtectedCall($call);
            $this->assertFalse(isset($call['args']['headers']['Authorization']));
        }
    }

    public function test_private_repo_release_list_tags_preview_and_visibility_use_protected_api(): void
    {
        update_option('gitup_github_token', self::TOKEN);
        foreach (['alpha-owner/private-plugin', 'different-team/another.plugin', 'ThirdOrg/Theme_Repo'] as $repo) {
            $repoUrl = 'https://github.com/' . $repo;
            $api = 'https://api.github.com/repos/' . $repo;
            gitup_test_queue_http_response($api . '/releases/latest', $this->response(200, ['tag_name' => 'v2.0.0']));
            $this->assertSame('v2.0.0', gitup_get_github_releases_data($repoUrl, false, 1)[0]['tag_name']);

            gitup_test_queue_http_response($api . '/releases?per_page=10', $this->response(200, [['tag_name' => 'v2.1.0-beta.1', 'prerelease' => true]]));
            $this->assertSame('v2.1.0-beta.1', gitup_get_github_releases_data($repoUrl, true, 10)[0]['tag_name']);

            gitup_test_queue_http_response($api . '/releases/latest', $this->response(404, []));
            gitup_test_queue_http_response($api . '/tags?per_page=10', $this->response(200, [['name' => 'v1.9.0']]));
            $this->assertSame('v1.9.0', gitup_get_github_releases_data($repoUrl, false, 10)[0]['tag_name']);

            gitup_test_queue_http_response($api . '/releases/latest', $this->response(200, ['tag_name' => 'v2.0.0']));
            gitup_test_queue_http_response($api . '/contents?ref=v2.0.0', $this->response(200, [['type' => 'file', 'name' => 'main.php', 'path' => 'main.php']]));
            gitup_test_queue_http_response($api . '/contents/main.php?ref=v2.0.0', $this->response(200, [
                'encoding' => 'base64', 'content' => base64_encode("<?php\n/*\nPlugin Name: Synthetic Private Plugin\n*/"),
            ]));
            $preview = gitup_run_install_from_url_preview($repoUrl);
            $this->assertFalse(is_wp_error($preview));
            $this->assertSame('plugin', $preview['type']);
            $this->assertSame('Synthetic Private Plugin', $preview['plugin_name']);

            // Uncertain anonymous probe triggers the existing authenticated retry.
            gitup_test_queue_http_response($api, $this->response(403, ['message' => 'rate limit']));
            gitup_test_queue_http_response($api, $this->response(200, ['private' => true]));
            $this->assertSame('private', gitup_repo_visibility($repoUrl));
            $calls = $GLOBALS['gitup_test_http_calls'];
            $this->assertFalse(isset($calls[count($calls) - 2]['args']['headers']['Authorization']));
            $this->assertSame('Bearer ' . self::TOKEN, $calls[count($calls) - 1]['args']['headers']['Authorization']);
        }
        foreach ($GLOBALS['gitup_test_http_calls'] as $call) {
            $this->assertProtectedCall($call);
            $expectedTimeout = strpos($call['url'], '/contents') !== false ? 15 : 20;
            if (preg_match('#^https://api.github.com/repos/[^/]+/[^/]+$#', $call['url'])) {
                $expectedTimeout = 10;
            }
            $this->assertSame($expectedTimeout, $call['args']['timeout']);
            if (!isset($call['args']['headers']['Authorization'])) {
                $this->assertSame(10, $expectedTimeout, 'Only visibility probes may omit authentication.');
            } else {
                $this->assertSame('Bearer ' . self::TOKEN, $call['args']['headers']['Authorization']);
            }
        }
    }

    public function test_redirect_and_http_failures_preserve_consumer_error_paths(): void
    {
        update_option('gitup_github_token', self::TOKEN);
        $repo = 'https://github.com/fixture/failures';
        $api = 'https://api.github.com/repos/fixture/failures';
        $redirect = $this->response(302, [], ['location' => 'https://evil.test/collect']);
        gitup_test_queue_http_response($api . '/releases/latest', $redirect);
        gitup_test_queue_http_response($api . '/tags?per_page=10', $redirect);
        $this->assertSame([], gitup_get_github_releases_data($repo));
        gitup_test_queue_http_response($api . '/contents', $redirect);
        $result = gitup_detect_repo_component_type($repo);
        $this->assertSame('gitup_detect_http_error', $result->get_error_code());
        gitup_test_queue_http_response($api . '/contents/main.php', $redirect);
        $this->assertSame(null, gitup_install_from_url_fetch_file('/fixture/failures', 'main.php'));
        gitup_test_queue_http_response($api, $redirect);
        gitup_test_queue_http_response($api, $redirect);
        $this->assertSame('unknown', gitup_repo_visibility($repo));
        foreach ($GLOBALS['gitup_test_http_calls'] as $call) {
            $this->assertProtectedCall($call);
        }
        $this->assertSame(0, gitup_test_http_call_count('https://evil.test/collect'));

        foreach ([401 => 'gitup_detect_auth', 403 => 'gitup_detect_auth', 404 => 'gitup_detect_not_found', 500 => 'gitup_detect_http_error'] as $code => $expected) {
            gitup_test_queue_http_response($api . '/contents', $this->response($code, []));
            $this->assertSame($expected, gitup_detect_repo_component_type($repo)->get_error_code());
        }
    }

    public function test_both_token_handlers_use_protected_user_api_and_preserve_success(): void
    {
        update_option('gitup_github_token', self::TOKEN);
        $url = 'https://api.github.com/user';
        $body = ['login' => 'synthetic-user', 'expires_at' => '2030-01-01T00:00:00Z'];
        gitup_test_queue_http_response($url, $this->response(200, $body));
        $GLOBALS['gitup_test_throw_on_redirect'] = true;
        try {
            do_action('admin_post_test_github_token');
            $this->fail('Expected redirect');
        } catch (GitupTestRedirect $e) {
            $this->assertSame('updated', $GLOBALS['gitup_test_settings_errors'][0]['type']);
            $this->assertStringContainsString('synthetic-user', $GLOBALS['gitup_test_settings_errors'][0]['message']);
        }
        gitup_test_queue_http_response($url, $this->response(200, $body));
        try {
            do_action('wp_ajax_gitup_test_github_token');
            $this->fail('Expected JSON response');
        } catch (GitupTestJsonResponse $e) {
            $this->assertTrue($e->success);
            $this->assertSame($body['expires_at'], $e->data['expires_at']);
        }
        $this->assertSame(strtotime($body['expires_at']), get_option('gitup_token_expires_at'));
        $this->assertSame(['gitup_settings_group-options', 'gitup_test_github_token'], $GLOBALS['gitup_test_checked_nonces']);
        $this->assertCount(2, $GLOBALS['gitup_test_http_calls']);
        foreach ($GLOBALS['gitup_test_http_calls'] as $call) {
            $this->assertProtectedCall($call);
            $this->assertSame('Bearer ' . self::TOKEN, $call['args']['headers']['Authorization']);
            $this->assertFalse(isset($call['args']['timeout'])); // Keep WordPress' default timeout.
        }
    }

    public function test_token_handlers_report_redirect_as_failure_and_transport_errors_as_connection_errors(): void
    {
        update_option('gitup_github_token', self::TOKEN);
        $GLOBALS['gitup_test_throw_on_redirect'] = true;
        foreach ([$this->response(302, [], ['location' => 'https://evil.test/collect']), new WP_Error('http_request_failed', 'Synthetic TLS failure')] as $response) {
            update_option('gitup_token_expires_at', 123);
            gitup_test_queue_http_response('https://api.github.com/user', $response);
            try {
                do_action('admin_post_test_github_token');
                $this->fail('Expected redirect');
            } catch (GitupTestRedirect $e) {
                $errors = $GLOBALS['gitup_test_settings_errors'];
                $this->assertSame('error', $errors[count($errors) - 1]['type']);
            }
            $this->assertSame(is_wp_error($response) ? 123 : false, get_option('gitup_token_expires_at'));
            gitup_test_queue_http_response('https://api.github.com/user', $response);
            try {
                do_action('wp_ajax_gitup_test_github_token');
                $this->fail('Expected JSON response');
            } catch (GitupTestJsonResponse $e) {
                $this->assertFalse($e->success);
                $this->assertSame(is_wp_error($response) ? 500 : 302, $e->status);
            }
        }
        $this->assertSame(0, gitup_test_http_call_count('https://evil.test/collect'));
        foreach ($GLOBALS['gitup_test_http_calls'] as $call) {
            $this->assertProtectedCall($call);
        }
    }

    private function response(int $code, array $body, array $headers = []): array
    {
        return ['response' => ['code' => $code], 'headers' => $headers, 'body' => json_encode($body)];
    }

    private function assertProtectedCall(array $call): void
    {
        $this->assertSame('api.github.com', strtolower((string) parse_url($call['url'], PHP_URL_HOST)));
        $this->assertSame('https', strtolower((string) parse_url($call['url'], PHP_URL_SCHEME)));
        $this->assertSame(0, $call['args']['redirection']);
        $this->assertTrue($call['args']['sslverify']);
        $this->assertTrue($call['args']['gitup_request']);
    }
}
