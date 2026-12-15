<?php
/**
 * GitUp — GitHub-baserade uppdateringar för plugins & teman
 *
 * Översikt
 * --------
 *  - Hookar in i WordPress uppdateringssystem (plugins & teman) och matar in
 *    senaste version från GitHub Releases.
 *  - Hämtar paket via codeload.github.com (zip) och ser till att installationen
 *    landar i rätt mapp (utan att mappnamnet får med taggen).
 *  - Har defensiv loggning till debug.log via `gitup_log()` när WP_DEBUG är true.
 *
 * Prestanda & cache
 * -----------------
 *  - `get_latest_github_release()` cache:ar lyckade taggar i 1h och fel/"N/A" i 5min.
 *  - Core triggar uppdateringscheck via WP-Cron / admin (inte på frontend-sidvisningar).
 *  - Options-sidan kan vara långsammare eftersom den listar releaser; det påverkar inte frontend.
 *
 * Förhandsreleaser
 * ----------------
 *  - Respekteras av både UI och uppdateringsmotorn. Om inställningen är AV används
 *    endast `/releases/latest`. Om PÅ används `/releases` och högsta version bland
 *    hämtade icke-drafts plockas (kan vara prerelease).
 *
 * @package GitUp
 */

// Load the shared metadata and target policy before registering the updater.
require_once __DIR__ . '/update-policy.php';

if (!function_exists('gitup_log')) {
  /**
   * En liten wrapper för att logga till debug.log när WP_DEBUG är på.
   * Används flitigt i uppgraderingsflödena för att förenkla felsökning.
   *
   * @param mixed $msg  Sträng/array/objekt som loggas (array/objekt pretty-printas).
   */
function gitup_log($msg) {
    // Only log if both WP_DEBUG and gitup_debug_mode are enabled
    if (get_option('gitup_debug_mode', '0') !== '1') {
      return;
    }
    if (defined('WP_DEBUG') && WP_DEBUG) {
      if (is_array($msg) || is_object($msg)) {
        $msg = print_r($msg, true);
      }
      error_log('[GitUp] ' . $msg);
    }
  }
}

if (!function_exists('gitup_log_glob_contents')) {
  function gitup_log_glob_contents($label, $path) {
    gitup_log($label . '=' . json_encode(glob(trailingslashit((string) $path) . '*')));
  }
}

if (!function_exists('gitup_log_upgrader_result')) {
  function gitup_log_upgrader_result($label, $result) {
    if (is_wp_error($result)) {
      gitup_log(
        $label .
        ': ERROR code=' . $result->get_error_code()
      );
      return;
    }

    gitup_log($label . ': OK');
  }
}

if (!function_exists('gitup_normalize_version_tag')) {
  function gitup_normalize_version_tag($version) {
    if (!is_string($version)) {
      return $version;
    }
    return ltrim(trim($version), 'vV');
  }
}

if (!function_exists('gitup_github_headers')) {
  function gitup_github_headers() {
    $headers = [
      'User-Agent' => 'WordPress Plugin',
      'Accept'     => 'application/vnd.github+json',
    ];
    $token = get_option('gitup_github_token', '');
    if (!empty($token)) {
      $headers['Authorization'] = 'Bearer ' . $token;
    }
    return $headers;
  }
}

if (!function_exists('gitup_classify_github_request_url')) {
  /**
   * Classify GitHub URLs that GitUp may authenticate.
   *
   * @param mixed $url URL to inspect.
   * @return string `api`, `package`, or an empty string.
   */
  function gitup_classify_github_request_url($url) {
    if (!is_string($url) || $url === '') {
      return '';
    }

    $parts = wp_parse_url($url);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
      return '';
    }
    if (!empty($parts['user']) || !empty($parts['pass']) || (!empty($parts['port']) && (int) $parts['port'] !== 443)) {
      return '';
    }

    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    if ($host === 'api.github.com' && ($path === '/user' || preg_match('#^/repos/[^/]+/[^/]+(?:/|$)#', $path))) {
      return 'api';
    }
    if ($host === 'codeload.github.com' && preg_match('#^/([^/]+)/([^/]+)/zip/refs/tags/([^/]+)$#', $path, $matches)) {
      foreach ([$matches[1], $matches[2]] as $repo_segment) {
        $decoded_segment = rawurldecode($repo_segment);
        if (
          $decoded_segment === '.' ||
          $decoded_segment === '..' ||
          strpos($decoded_segment, '/') !== false ||
          strpos($decoded_segment, '\\') !== false
        ) {
          return '';
        }
      }

      $decoded_tag = rawurldecode($matches[3]);
      foreach (preg_split('#[\\\\/]#', $decoded_tag) ?: [] as $tag_segment) {
        if ($tag_segment === '.' || $tag_segment === '..') {
          return '';
        }
      }
      return 'package';
    }

    return '';
  }
}

if ( ! function_exists( 'gitup_github_api_get' ) ) {
	/**
	 * Send a GitUp API GET only to the exact GitHub HTTPS API authority.
	 *
	 * Check the literal authority as well as the parsed URL: HTTP transports must
	 * not reinterpret userinfo, whitespace or backslashes as a different host.
	 * Callers retain their headers, timeouts and response/error handling.
	 *
	 * @param mixed $url GitHub API URL.
	 * @param array $args WordPress HTTP arguments.
	 * @return array|WP_Error
	 */
	function gitup_github_api_get( $url, $args = array() ) {
		if (
			! is_string( $url ) ||
			! preg_match( '#\Ahttps://api\.github\.com(?::443)?/#i', $url ) ||
			preg_match( '/[\x00-\x20\x7f\\\\#]/', $url ) ||
			gitup_classify_github_request_url( $url ) !== 'api'
		) {
			return new WP_Error( 'gitup_invalid_api_url', __( 'Invalid GitHub API URL.', 'gitup' ) );
		}

		// Security arguments always override caller-supplied values.
		$args['gitup_request'] = true;
		$args['redirection']   = 0;
		$args['sslverify']     = true;

		return wp_remote_get( $url, $args );
	}
}

if (!function_exists('gitup_register_package_url')) {
  /**
   * Mark a package generated by GitUp for a later upgrader request.
   *
   * @param string $url Package URL.
   * @return void
   */
  function gitup_register_package_url($url) {
    if (gitup_classify_github_request_url($url) !== 'package') {
      return;
    }

    set_transient('gitup_package_' . hash('sha256', $url), '1', DAY_IN_SECONDS);
  }
}

if (!function_exists('gitup_get_package_repo_url')) {
  /**
   * Resolve the canonical GitHub repository for a validated package URL.
   *
   * @param string $url Package URL.
   * @return string
   */
  function gitup_get_package_repo_url($url) {
    if (gitup_classify_github_request_url($url) !== 'package') {
      return '';
    }

    $parts = wp_parse_url($url);
    $segments = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
    if (count($segments) !== 6) {
      return '';
    }

    return gitup_normalize_github_repo_url('https://github.com/' . $segments[0] . '/' . $segments[1]);
  }
}

if (!function_exists('gitup_package_matches_current_update')) {
  /**
   * Check an exact package URL against WordPress' current GitUp update entries.
   *
   * @param string $url Package URL.
   * @return bool
   */
  function gitup_package_matches_current_update($url) {
    $repo_url = gitup_get_package_repo_url($url);
    if ($repo_url === '' || !function_exists('get_site_transient')) {
      return false;
    }

    $plugins = function_exists('get_plugins') ? (array) get_plugins() : [];
    $plugin_updates = get_site_transient('update_plugins');
    if (is_object($plugin_updates) && !empty($plugin_updates->response)) {
      foreach ((array) $plugin_updates->response as $plugin_file => $update) {
        $package = is_object($update) ? ($update->package ?? '') : ($update['package'] ?? '');
        if (
          $package === $url &&
          isset($plugins[$plugin_file]) &&
          gitup_get_plugin_directory($plugin_file) !== '' &&
          gitup_get_plugin_repo_url($plugins[$plugin_file]) === $repo_url
        ) {
          return true;
        }
      }
    }

    $themes = function_exists('wp_get_themes') ? (array) wp_get_themes() : [];
    $theme_updates = get_site_transient('update_themes');
    if (is_object($theme_updates) && !empty($theme_updates->response)) {
      foreach ((array) $theme_updates->response as $stylesheet => $update) {
        $package = is_object($update) ? ($update->package ?? '') : ($update['package'] ?? '');
        if (
          $package === $url &&
          isset($themes[$stylesheet]) &&
          gitup_get_theme_repo_url($themes[$stylesheet]) === $repo_url
        ) {
          return true;
        }
      }
    }

    return false;
  }
}

if (!function_exists('gitup_is_authorized_package_url')) {
  /**
   * Check that GitUp owns the package request before adding credentials.
   *
   * @param string $url Package URL.
   * @return bool
   */
  function gitup_is_authorized_package_url($url) {
    if (gitup_classify_github_request_url($url) !== 'package') {
      return false;
    }

    $registered = get_transient('gitup_package_' . hash('sha256', $url));
    return $registered === '1' || gitup_package_matches_current_update($url);
  }
}

if (!function_exists('gitup_get_plugin_directory')) {
  /**
   * Return a safe directory for a directory-based plugin basename.
   *
   * @param mixed $plugin_basename Plugin basename from WordPress.
   * @return string Empty for root-level or malformed plugin basenames.
   */
  function gitup_get_plugin_directory($plugin_basename) {
    if (!is_string($plugin_basename) || $plugin_basename === '' || trim($plugin_basename) !== $plugin_basename) {
      return '';
    }

    $normalized = str_replace('\\', '/', $plugin_basename);
    if ($normalized === '' || $normalized[0] === '/' || strpos($normalized, '//') !== false) {
      return '';
    }

    $segments = explode('/', $normalized);
    if (count($segments) < 2) {
      return '';
    }
    foreach ($segments as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..') {
        return '';
      }
    }

    return implode('/', array_slice($segments, 0, -1));
  }
}

if (!function_exists('gitup_normalize_github_repo_url')) {
  function gitup_normalize_github_repo_url($repo_url) {
    if (!is_string($repo_url)) {
      return '';
    }

    $repo_url = trim($repo_url);
    if ($repo_url === '') {
      return '';
    }

    $host = parse_url($repo_url, PHP_URL_HOST);
    if ($host === null) {
      $repo_url = 'https://github.com/' . ltrim($repo_url, '/');
      $host = parse_url($repo_url, PHP_URL_HOST);
    }

    $host = strtolower((string) $host);
    if (!in_array($host, ['github.com', 'www.github.com'], true)) {
      return '';
    }

    $path = (string) parse_url($repo_url, PHP_URL_PATH);
    $path = '/' . trim($path, '/');
    if ($path === '/' || substr_count(trim($path, '/'), '/') < 1) {
      return '';
    }

    return 'https://github.com' . $path;
  }
}

if (!function_exists('gitup_build_github_package_url')) {
  function gitup_build_github_package_url($repo_url, $tag) {
    $repo_url = gitup_normalize_github_repo_url($repo_url);
    if ($repo_url === '' || !is_string($tag) || $tag === '') {
      return '';
    }

    $repo_path = (string) parse_url($repo_url, PHP_URL_PATH);
    if ($repo_path === '') {
      return '';
    }

    $package_url = 'https://codeload.github.com' . $repo_path . '/zip/refs/tags/' . rawurlencode($tag);
    gitup_register_package_url($package_url);
    return $package_url;
  }
}

if (!function_exists('gitup_include_prereleases_enabled')) {
  function gitup_include_prereleases_enabled() {
    return get_option('gitup_include_prereleases', '0') === '1';
  }
}

if (!function_exists('gitup_get_theme_repo_url')) {
  function gitup_get_theme_repo_url($theme) {
    if (!is_object($theme) || !method_exists($theme, 'get')) {
      return '';
    }

    return gitup_normalize_github_repo_url($theme->get('UpdateURI'));
  }
}

if (!function_exists('gitup_get_plugin_repo_url')) {
  function gitup_get_plugin_repo_url($plugin_info) {
    if (!is_array($plugin_info) || empty($plugin_info['UpdateURI'])) {
      return '';
    }

    return gitup_normalize_github_repo_url($plugin_info['UpdateURI']);
  }
}

if (!function_exists('gitup_compare_version_tags')) {
  function gitup_compare_version_tags($left, $right) {
    return version_compare(
      gitup_normalize_version_tag((string) $left),
      gitup_normalize_version_tag((string) $right)
    );
  }
}

if (!function_exists('gitup_is_valid_theme_stylesheet')) {
  function gitup_is_valid_theme_stylesheet($stylesheet) {
    // Numeric stylesheet array keys from wp_get_themes() arrive as integers.
    if (is_int($stylesheet)) {
      $stylesheet = (string) $stylesheet;
    }
    // Core derives a theme-root destination from the selected source basename.
    // A path cannot satisfy that contract; never normalize it into another theme.
    return is_string($stylesheet) && $stylesheet !== '' && trim($stylesheet) === $stylesheet
      && $stylesheet !== '.' && $stylesheet !== '..'
      && !preg_match('/[\\\\\/:\x00-\x1f\x7f]/', $stylesheet);
  }
}

if (!function_exists('gitup_find_theme_root_directory')) {
  function gitup_find_theme_root_directory($source, $expected_stylesheet = '') {
    $expected_stylesheet = trim((string) $expected_stylesheet, '/');
    $candidates = [];
    $seen = [];

    $add_candidate = function ($dir) use (&$candidates, &$seen) {
      $dir = untrailingslashit((string) $dir);
      if ($dir === '' || isset($seen[$dir])) {
        return;
      }

      $style = trailingslashit($dir) . 'style.css';
      if (!file_exists($style)) {
        return;
      }

      $contents = @file_get_contents($style, false, null, 0, 8192);
      if ($contents === false || !preg_match('/^\s*Theme\s*Name\s*:\s*(.+)$/mi', $contents)) {
        return;
      }

      $seen[$dir] = true;
      $candidates[] = $dir;
    };

    $add_candidate($source);

    $dirs_lvl1 = glob(trailingslashit($source) . '*', GLOB_ONLYDIR) ?: [];
    foreach ($dirs_lvl1 as $d1) {
      $add_candidate($d1);
    }

    foreach ($dirs_lvl1 as $d1) {
      $dirs_lvl2 = glob(trailingslashit($d1) . '*', GLOB_ONLYDIR) ?: [];
      foreach ($dirs_lvl2 as $d2) {
        $add_candidate($d2);
      }
    }

    if ($expected_stylesheet !== '') {
      $matches = [];
      foreach ($candidates as $candidate) {
        if (basename($candidate) === $expected_stylesheet) {
          $matches[] = $candidate;
        }
      }
      if (count($matches) === 1) {
        return trailingslashit($matches[0]);
      }
      if (count($matches) > 1) {
        return new WP_Error('gitup_ambiguous_theme_source', __('The package contains multiple matching theme directories.', 'gitup'));
      }
    }

    if (count($candidates) === 1) {
      gitup_log('theme root single candidate selected: ' . $candidates[0]);
      return trailingslashit($candidates[0]);
    }

    if (count($candidates) > 1) {
      gitup_log('theme root multiple candidates found: ' . json_encode($candidates));
    }

    return new WP_Error('gitup_invalid_theme_source', __('The package must contain one unambiguous theme directory.', 'gitup'));
  }
}

if (!function_exists('gitup_releases_cache_key')) {
  /**
   * Shared cache key for version-sorted release lists and cache-only readers.
   *
   * @param string $repo_url GitHub repository URL.
   * @param bool   $include_prereleases Whether prereleases are included.
   * @param int    $limit Maximum number of returned releases.
   * @return string
   */
  function gitup_releases_cache_key($repo_url, $include_prereleases = false, $limit = 20) {
    // v2 invalidates lists truncated in GitHub order, including limit=1.
    return 'github_releases_v2_' . md5((string) $repo_url . '|' . ($include_prereleases ? 'pre' : 'stable') . '|' . (int) $limit);
  }
}

if (!function_exists('gitup_latest_release_cache_key')) {
  /**
   * Cache key for the latest tag selected using version-sorted release data.
   *
   * @param string $repo_url GitHub repository URL.
   * @param bool   $include_prereleases Whether prereleases are included.
   * @return string
   */
  function gitup_latest_release_cache_key($repo_url, $include_prereleases = false) {
    return 'github_release_v2_' . md5((string) $repo_url . '|' . ($include_prereleases ? 'pre' : 'stable'));
  }
}

if (!function_exists('gitup_get_latest_github_release_tag')) {
  function gitup_get_latest_github_release_tag($repo_url, $force_refresh = false) {
    $include_prereleases = gitup_include_prereleases_enabled();
    $cache_key = gitup_latest_release_cache_key($repo_url, $include_prereleases);

    if ($force_refresh) {
      delete_transient($cache_key);
    }

    $cached_release = get_transient($cache_key);
    if (!$force_refresh && $cached_release && $cached_release !== 'N/A') {
      return $cached_release;
    }

    $releases = gitup_get_github_releases_data($repo_url, $include_prereleases, 1);
    $latest = !empty($releases[0]['tag_name']) ? $releases[0]['tag_name'] : 'N/A';

    if ($latest !== 'N/A') {
      set_transient($cache_key, $latest, HOUR_IN_SECONDS);
    } else {
      set_transient($cache_key, 'N/A', 5 * MINUTE_IN_SECONDS);
    }

    return $latest;
  }
}

if (!function_exists('gitup_get_github_releases_data')) {
  function gitup_get_github_releases_data($repo_url, $include_prereleases = false, $limit = 10) {
    $repo_path = parse_url($repo_url, PHP_URL_PATH);
    if (!$repo_path) {
      return [];
    }

    $cache_key = gitup_releases_cache_key($repo_url, $include_prereleases, $limit);
    $cached = get_transient($cache_key);
    if (is_array($cached)) {
      return $cached;
    }

    $headers = gitup_github_headers();
    $api_url = $include_prereleases
      ? 'https://api.github.com/repos' . $repo_path . '/releases?per_page=' . max(10, (int) $limit)
      : 'https://api.github.com/repos' . $repo_path . '/releases/latest';

    $response = gitup_github_api_get($api_url, [
      'gitup_request' => true,
      'headers'     => $headers,
      'timeout'     => 20,
    ]);

    if (is_wp_error($response)) {
      set_transient($cache_key, [], 5 * MINUTE_IN_SECONDS);
      return [];
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code === 403) {
      $error_payload = [['error' => 'rate_limit']];
      set_transient($cache_key, $error_payload, 5 * MINUTE_IN_SECONDS);
      return $error_payload;
    }

    $releases = [];
    if ($code === 200) {
      $data = json_decode(wp_remote_retrieve_body($response), true);
      if ($include_prereleases && is_array($data)) {
        foreach ($data as $rel) {
          if (!empty($rel['draft']) || empty($rel['tag_name'])) {
            continue;
          }
          if (!$include_prereleases && !empty($rel['prerelease'])) {
            continue;
          }
          $releases[] = [
            'tag_name'     => $rel['tag_name'],
            'name'         => !empty($rel['name']) ? $rel['name'] : $rel['tag_name'],
            'body'         => $rel['body'] ?? '',
            'published_at' => $rel['published_at'] ?? '',
            'html_url'     => $rel['html_url'] ?? '',
            'prerelease'   => !empty($rel['prerelease']),
          ];
        }
      } elseif (is_array($data) && !empty($data['tag_name'])) {
        $releases[] = [
          'tag_name'     => $data['tag_name'],
          'name'         => !empty($data['name']) ? $data['name'] : $data['tag_name'],
          'body'         => $data['body'] ?? '',
          'published_at' => $data['published_at'] ?? '',
          'html_url'     => $data['html_url'] ?? '',
          'prerelease'   => !empty($data['prerelease']),
        ];
      }
    }

    if (empty($releases)) {
      $tags_url = 'https://api.github.com/repos' . $repo_path . '/tags?per_page=' . max(10, (int) $limit);
      $tags_response = gitup_github_api_get($tags_url, [
        'gitup_request' => true,
        'headers'     => $headers,
        'timeout'     => 20,
      ]);

      if (!is_wp_error($tags_response) && (int) wp_remote_retrieve_response_code($tags_response) === 200) {
        $tags_data = json_decode(wp_remote_retrieve_body($tags_response), true);
        if (is_array($tags_data)) {
          foreach ($tags_data as $tag) {
            $tag_name = $tag['name'] ?? '';
            if ($tag_name === '') {
              continue;
            }

            if (
              !$include_prereleases &&
              preg_match('/(alpha|beta|rc|pre)/i', $tag_name)
            ) {
              continue;
            }

            $releases[] = [
              'tag_name'     => $tag_name,
              'name'         => gitup_normalize_version_tag($tag_name),
              'body'         => '',
              'published_at' => '',
              'html_url'     => !empty($tag['commit']['sha'])
                ? 'https://github.com' . $repo_path . '/commit/' . $tag['commit']['sha']
                : '',
              'prerelease'   => (bool) preg_match('/(alpha|beta|rc|pre)/i', $tag_name),
            ];
          }
        }
      }
    }

    // GitHub's API order can differ from version order.
    // Keep original tags for package URLs; normalize only inside the comparator.
    usort($releases, function ($a, $b) {
      return gitup_compare_version_tags($b['tag_name'], $a['tag_name']);
    });
    $releases = array_slice($releases, 0, max(1, (int) $limit));

    set_transient(
      $cache_key,
      $releases,
      empty($releases) ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS
    );

    return $releases;
  }
}

if (!class_exists('GitUpUpdater')) {
  /**
   * Huvudklass som integrerar mot GitHub och WordPress uppdaterings-API.
   *
   * Viktiga ansvarsområden:
   *  - Annonsera uppdateringar (plugins/teman) via `pre_set_site_transient_update_*`.
   *  - Visa info-popups via `plugins_api` och `themes_api`.
   *  - Hämta senaste release och cacha resultat.
   *  - Respektera inställningen för förhandsreleaser (beta/rc).
   */
  class GitUpUpdater {
    // Singleton-instans för att undvika dubbla hook-registreringar
    private static $instance = null;
    // Token från inställningar – används som Authorization mot GitHub
    private $github_token;

    /**
     * Registrerar samtliga filter/hooks för plugins & teman.
     * Gör inga tunga anrop här – endast hook-registrering.
     */
    private function __construct() {
      $this->github_token = get_option('gitup_github_token', '');
      // === Plugins: mata in uppdateringar + info-popup ===
      add_filter('pre_set_site_transient_update_plugins', [$this, 'check_for_update']);
      add_filter('plugins_api', [$this, 'plugin_info'], 10, 3);
      // === Teman: mata in uppdateringar + info-popup ===
      add_filter('pre_set_site_transient_update_themes', [$this, 'check_for_theme_update']);
      add_filter('themes_api', [$this, 'theme_info'], 10, 3);
    }

    public static function get_instance() {
      if (self::$instance === null) {
        self::$instance = new self();
      }
      return self::$instance;
    }

    /**
     * Annonserar plugin-uppdateringar till WordPress core.
     *
     * Core kallar denna vid schemalagda/administrativa uppdateringskontroller.
     * Vi loopar igenom installerade plugins som har en GitHub-`UpdateURI`,
     * jämför version mot senaste release-tag och fyller `$transient->response`.
     *
     * @param object $transient  WordPress transient för uppdateringar.
     * @return object            Modifierad transient.
     */
    public function check_for_update($transient) {
      if (!is_object($transient)) {
        $transient = new stdClass();
      }
			$transient = gitup_filter_update_cache( $transient, 'plugin' );
			if ( gitup_is_local_environment() ) {
				return $transient;
			}
      if (!isset($transient->checked)) {
        return $transient;
      }

      if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
      }

      $plugins = get_plugins();
      foreach ($plugins as $plugin_path => $plugin_info) {
				if ( gitup_has_foreign_update( $transient, 'plugin', $plugin_path ) ) {
					continue;
				}
        if (gitup_get_plugin_directory($plugin_path) === '') {
          gitup_log('plugin check: skipped unsupported root-level or malformed plugin basename');
          continue;
        }
        $repo_url = gitup_get_plugin_repo_url($plugin_info);
        if ($repo_url === '') {
          gitup_log('plugin check: skipped (no UpdateURI) ' . $plugin_path);
          continue; // Only plugins with UpdateURI
				}
				if ( gitup_target_error( 'plugin', $plugin_path ) ) {
					continue;
        }
        $latest_release = $this->get_latest_github_release($repo_url);
        if ($latest_release === 'N/A') {
          gitup_log('plugin check: no release tag (N/A) for ' . $plugin_path . ' repo=' . $repo_url);
          continue;
        }
        // Normalize versions to handle tags like v1.2.3 vs 1.2.3
        $current_ver  = (string) $plugin_info['Version'];
        $latest_norm  = $this->normalize_version_tag($latest_release);
        $current_norm = $this->normalize_version_tag($current_ver);
        gitup_log('plugin check: ' . $plugin_path . ' current=' . $current_ver . ' latest=' . $latest_release . ' (cmp ' . $current_norm . ' vs ' . $latest_norm . ')');
        if (version_compare($current_norm, $latest_norm, '<')) {
          $plugin_slug = dirname($plugin_path);
          $zip_url     = gitup_build_github_package_url($repo_url, $latest_release);
          if ($zip_url === '') {
            gitup_log('plugin check: could not build package url for ' . $plugin_path);
            continue;
          }
          gitup_log('Update available for ' . $plugin_path . ' -> tag ' . $latest_release . ' package ' . $zip_url);
					unset( $transient->no_update[ $plugin_path ] );
					$transient->response[ $plugin_path ] = (object) array(
						'plugin'      => $plugin_path,
						'id'          => $repo_url,
						'gitup_repo'  => $repo_url,
						'url'         => $repo_url,
						'slug'        => $plugin_slug,
						'new_version' => $latest_release,
						'package'     => $zip_url,
					);
					if ( plugin_basename( __DIR__ . '/index.php' ) === $plugin_path ) {
						$transient->response[ $plugin_path ]->icons = array(
							'svg' => plugin_dir_url( __FILE__ ) . 'assets/images/icon.svg',
							'1x'  => plugin_dir_url( __FILE__ ) . 'assets/images/icon.png',
						);
					}
        }
      }
      return $transient;
    }

    /**
     * Förser "Visa detaljer"-popupen för plugins med GitHub-data.
     * Hämtar tag via samma regelverk (stable vs pre) och pekar på codeload-zip.
     *
     * @param mixed  $res     Befintligt svar
     * @param string $action  Förväntas vara 'plugin_information'
     * @param object $args    Innehåller bl.a. `slug`
     * @return mixed
     */
    public function plugin_info($res, $action, $args) {
			if ( gitup_is_local_environment() ) {
				return $res;
			}
      if ($action !== 'plugin_information' || empty($args->slug)) {
        return $res;
      }

      if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
      }

      $plugins = get_plugins();
      foreach ($plugins as $plugin_path => $plugin_info) {
        if (dirname($plugin_path) !== $args->slug) {
          continue;
        }
        if (empty($plugin_info['UpdateURI'])) {
          continue;
        }
        $repo_url = gitup_get_plugin_repo_url($plugin_info);
        if ($repo_url === '') {
          return $res;
        }
        $releases = $this->get_github_releases($repo_url, 10);
        if (empty($releases) || !empty($releases[0]['error']) || empty($releases[0]['tag_name'])) {
          return $res;
        }
        $latest = $releases[0];
        $tag = $latest['tag_name'];
        $zip_url = gitup_build_github_package_url($repo_url, $tag);
        if ($zip_url === '') {
          return $res;
        }
        gitup_log('Plugin info for ' . $args->slug . ' -> tag ' . $tag . ' package ' . $zip_url);

        $info                = new stdClass();
        $info->name          = $plugin_info['Name'];
        $info->slug          = $args->slug;
        $info->version       = $tag;
        $info->author        = $plugin_info['Author'];
        $info->homepage      = $repo_url;
        $info->download_link = $zip_url;
        $info->sections      = [
          'description' => !empty($plugin_info['Description']) ? $plugin_info['Description'] : 'Updates are fetched from GitHub.',
          'changelog'   => !empty($latest['body']) ? wp_kses_post($latest['body']) : '',
        ];
        return $info;
      }
      return $res;
    }

    /**
     * Hämtar (och cache:ar) senaste release-tag från GitHub för ett repo.
     *
     * - Stable-läge:  `/releases/latest` → tag_name
     * - Pre-läge:     `/releases?per_page=10` → högsta version bland hämtade icke-drafts
     * - Cache: Lyckad tag 1h, fel/N/A 5min (återhämtar sig snabbt vid transienta fel)
     *
     * @param string $repo_url  Full GitHub-URL (UpdateURI/ThemeURI)
     * @return string           Tagg eller 'N/A'
     */
    private function get_latest_github_release($repo_url) {
      $releases = $this->get_github_releases($repo_url, 1);
      if (!empty($releases) && empty($releases[0]['error']) && !empty($releases[0]['tag_name'])) {
        return $releases[0]['tag_name'];
      }
      return 'N/A';
    }

    /**
     * Hämtar (och cache:ar) de senaste $limit releaserna från GitHub för ett repo.
     * Returnerar en array av assoc-arrayer: [ [tag_name, body, published_at], ... ]
     *
     * @param string $repo_url  Full GitHub-URL (UpdateURI/ThemeURI)
     * @param int $limit        Antal releaser att hämta (default 10)
     * @return array
     */
    private function get_github_releases($repo_url, $limit = 10) {
      $include_prereleases = gitup_include_prereleases_enabled();
      return gitup_get_github_releases_data($repo_url, $include_prereleases, $limit);
    }

    /**
     * Normalisera versionssträng från tag (t.ex. ta bort inledande "v").
     */
    private function normalize_version_tag($tag) {
      return gitup_normalize_version_tag($tag);
    }
    /**
     * Annonserar tema-uppdateringar till WordPress core.
     * Fungerar analogt med plugin-flödet.
     *
     * @param object $transient  WordPress transient för tema-uppdateringar.
     * @return object            Modifierad transient.
     */
    public function check_for_theme_update($transient) {
      if (!is_object($transient)) {
        $transient = new stdClass();
      }
			$transient = gitup_filter_update_cache( $transient, 'theme' );
			if ( gitup_is_local_environment() ) {
				return $transient;
			}
      if (!isset($transient->checked)) {
        return $transient;
      }
			foreach ( array( 'rg_releases', 'gitup_repos' ) as $field ) {
				if ( isset( $transient->$field ) && ! is_array( $transient->$field ) ) {
					return $transient;
				}
			}
      $themes = wp_get_themes();
      foreach ($themes as $stylesheet => $theme) {
				if ( gitup_has_foreign_update( $transient, 'theme', $stylesheet ) ) {
					continue;
				}
        $repo_url = gitup_get_theme_repo_url($theme);
        if ($repo_url === '') {
          continue;
				}
				if ( gitup_target_error( 'theme', $stylesheet ) ) {
					continue;
        }
        $releases = $this->get_github_releases($repo_url, 10);
        if (!$releases || empty($releases[0]['tag_name'])) {
          continue;
        }
        $latest_release = $releases[0]['tag_name'];
        $current_ver  = (string) $theme->get('Version');
        $latest_norm  = $this->normalize_version_tag($latest_release);
        $current_norm = $this->normalize_version_tag($current_ver);
        gitup_log('check_for_theme_update: theme=' . $stylesheet . ' current=' . $current_ver . ' latest=' . $latest_release . ' (cmp ' . $current_norm . ' vs ' . $latest_norm . ')');
        if (version_compare($current_norm, $latest_norm, '<')) {
          $zip_url = gitup_build_github_package_url($repo_url, $latest_release);
          if ($zip_url === '') {
            continue;
          }
          gitup_log('Theme update available for ' . $stylesheet . ' -> tag ' . $latest_release . ' package ' . $zip_url);
					unset( $transient->no_update[ $stylesheet ] );
          $transient->response[$stylesheet] = [
            'gitup_repo'  => $repo_url,
            'theme'       => $stylesheet,
            'new_version' => $latest_release, // behåll originaltaggen i UI
            'package'     => $zip_url,
            'url'         => $repo_url,
          ];
        }
        // Store all releases for UI (e.g., changelog)
        if (!isset($transient->rg_releases)) {
          $transient->rg_releases = [];
        }
        $transient->rg_releases[$stylesheet] = $releases;
				$transient->gitup_repos[ $stylesheet ] = $repo_url;
      }
      return $transient;
    }

    /**
     * Förser "Visa detaljer"-popupen för teman med GitHub-data.
     *
     * @param mixed  $res
     * @param string $action  Förväntas vara 'theme_information'
     * @param object $args    Innehåller bl.a. `slug`
     * @return mixed
     */
    public function theme_info($res, $action, $args) {
			if ( gitup_is_local_environment() ) {
				return $res;
			}
      if ($action !== 'theme_information' || empty($args->slug)) {
        return $res;
      }
      gitup_log('theme_info: request for slug=' . $args->slug);
      $themes = wp_get_themes();
      foreach ($themes as $stylesheet => $theme) {
        if ($stylesheet !== $args->slug) {
          continue;
        }
        $repo_url = gitup_get_theme_repo_url($theme);
        if ($repo_url === '') {
          gitup_log('theme_info: no GitHub URI for slug=' . $args->slug);
          return $res;
        }
        $releases = $this->get_github_releases($repo_url, 10);
        if (!$releases || !empty($releases[0]['error']) || empty($releases[0]['tag_name'])) {
          gitup_log('theme_info: no releases found');
          return $res;
        }
        $latest = $releases[0];
        $tag = $latest['tag_name'];
        $zip_url = gitup_build_github_package_url($repo_url, $tag);
        if ($zip_url === '') {
          gitup_log('theme_info: could not build package url');
          return $res;
        }
        gitup_log('Theme info for ' . $args->slug . ' -> tag ' . $tag . ' package ' . $zip_url);
        $changelog = '';
        foreach ($releases as $rel) {
          if (empty($rel['tag_name'])) continue;
          $changelog .= '<h4>' . esc_html($rel['tag_name']) . '</h4>';
          $changelog .= '<div>' . wp_kses_post($rel['body']) . '</div><hr>';
        }
        $info = new stdClass();
        $info->name = $theme->get('Name');
        $info->slug = $args->slug;
        $info->version = $tag;
        $info->author = $theme->get('Author');
        $info->preview_url = $theme->get('ThemeURI');
        $info->download_link = $zip_url;
        $info->sections = [
          'description' => $theme->get('Description'),
          'changelog'   => $changelog,
        ];
        return $info;
      }
      return $res;
    }
  }

  GitUpUpdater::get_instance();

}

/**
 * Hjälpare: markera token-status och (vid 401) skicka mail max 1 gång/dygn.
 * Skickar ENDAST mail om en token faktiskt är satt.
 *
 * @param bool   $ok   True vid 200-svar från api.github.com, annars false.
 * @param string $url  URL som gav svaret (för logg och felsökning).
 */
function gitup_mark_token_status($ok, $url = '') {
  $token = get_option('gitup_github_token', '');
  if ($ok) {
    update_option('gitup_token_status', [
      'status'        => 'valid',
      'last_checked'  => time(),
      'url'           => $url,
    ]);
    update_option('gitup_token_last_verified', time());
    return;
  }

  // Endast varna om token finns – publika repos utan token ska inte maila
  if (empty($token)) {
    return;
  }

  update_option('gitup_token_status', [
    'status'        => 'invalid',
    'last_checked'  => time(),
    'url'           => $url,
  ]);

  // Skicka mail max 1 gång per dygn
  if (false === get_transient('gitup_token_mail_sent')) {
    $admin_email = get_option('admin_email');
    if ($admin_email) {
      $subject = __('GitUp – GitHub token is no longer working', 'gitup');
      $body    = sprintf(
        "%s\n\n%s\n%s\n\n%s\n%s",
        sprintf(
          __('Your GitHub token on "%s" appears to be invalid or has expired.', 'gitup'),
          get_bloginfo('name')
        ),
        sprintf(
          __('Action: <a href="%s">Go to Tools → GitHub Updates and update the token.</a>', 'gitup'),
          esc_url(admin_url('tools.php?page=gitup-settings'))
        ),
        __('Tip: Also verify the scopes (e.g. repo) if you need access to private repositories.', 'gitup'),
        __('Last checked:', 'gitup') . ' ' . date_i18n(get_option('date_format') . ' ' . get_option('time_format')),
        $url ? __('Error at URL:', 'gitup') . ' ' . esc_url_raw($url) : ''
      );
      wp_mail($admin_email, $subject, $body);
      set_transient('gitup_token_mail_sent', true, DAY_IN_SECONDS);
      gitup_log('Email sent to admin about invalid token');
    }
  }
}

/**
 * Kontrollera att GitUp-begäran faktiskt innehöll autentisering.
 *
 * Ett 200-svar för ett publikt GitHub-repository bekräftar inte att det
 * sparade tokenet är giltigt.
 *
 * @param array $args HTTP-begärans argument.
 * @return bool
 */
function gitup_request_has_authorization_header($args) {
  if (!is_array($args) || empty($args['headers']) || !is_array($args['headers'])) {
    return false;
  }

  foreach ($args['headers'] as $name => $value) {
    if (is_string($name) && strtolower($name) === 'authorization' && trim((string) $value) !== '') {
      return true;
    }
  }

  return false;
}

/**
 * http_response — centralt ställe att se om token är giltig/ogiltig.
 * Markerar valid vid 200 och invalid vid 401 för autentiserade anrop till api.github.com.
 */
add_filter('http_response', function ($response, $args, $url) {
  if (
    empty($args['gitup_request']) ||
    gitup_classify_github_request_url($url) !== 'api' ||
    !gitup_request_has_authorization_header($args)
  ) {
    return $response;
  }
  $code = (int) wp_remote_retrieve_response_code($response);
  if ($code === 200) {
    gitup_mark_token_status(true, $url);
  } elseif ($code === 401) { // Unauthorized → trolig utgången/ogiltig token
    gitup_mark_token_status(false, $url);
  }
  return $response;
}, 10, 3);

if (!function_exists('gitup_mark_token_status')) {
  function gitup_mark_token_status($ok, $url = '') {
    gitup_mark_token_status($ok, $url);
  }
}

/**
 * upgrader_pre_download — hämtar zip-filen själv så vi kan kontrollera/validera
 *
 *  - Fångar GitHub-URL:er och laddar ner med våra headers + timeout
 *  - Verifierar Content-Type och de två första byte ('PK') för att undvika att
 *    råka spara en JSON/HTML-sida som zip.
 *  - Returnerar en lokal temp-filväg som WP Upgrader sedan använder.
 */
add_filter('upgrader_pre_download', function ($reply, $package, $upgrader, $hook_extra = array()) {
	$guard = gitup_guard_upgrader_target( $reply, $hook_extra );
	if ( is_wp_error( $guard ) ) {
	return $guard;
	}
  if (false !== $reply) {
    return $reply;
  }
  if (!gitup_is_authorized_package_url($package)) {
    return $reply; // inte vår URL
  }
  gitup_log('Pre-download package from approved codeload.github.com path');
  $token = get_option('gitup_github_token', '');
  $headers = ['User-Agent' => 'WordPress Plugin'];
  if (!empty($token)) {
    $headers['Authorization'] = 'Bearer ' . $token;
  }
  $headers['Accept'] = 'application/octet-stream';
  $tmp = wp_tempnam($package);
  if (!$tmp) {
    return new WP_Error('download_failed', __('Could not create temporary file.', 'gitup'));
  }
  $response = wp_remote_get($package, [
    'gitup_request' => true,
    'headers'     => $headers,
    'timeout'     => 300,
    'stream'      => true,
    'filename'    => $tmp,
    'redirection' => 0,
  ]);
  if (is_wp_error($response)) {
    @unlink($tmp);
    return $response;
  }
  $code = wp_remote_retrieve_response_code($response);
  $ctype = wp_remote_retrieve_header($response, 'content-type');
  gitup_log('Downloaded package response code=' . $code . ' content-type=' . $ctype);
  if ($code !== 200) {
    @unlink($tmp);
    return new WP_Error('download_failed', sprintf(__('GitHub download failed (HTTP %s).', 'gitup'), $code));
  }

  $first2 = @file_get_contents($tmp, false, null, 0, 2);
  if ($first2 !== 'PK') {
    @unlink($tmp);
    return new WP_Error(
      'download_failed',
      sprintf(__('GitHub did not return a ZIP (Content-Type: %s). Check token/access and the release tag.', 'gitup'), $ctype ?: 'unknown')
    );
  }
  return $tmp; // Låt upgradern använda vår nedladdade fil
}, 10, 4);

/**
 * upgrader_source_selection — välj rätt mapp som pluginrot
 *
 *  Varför? GitHub-zip:ar kan innehålla ytterligare katalognivåer
 *  (t.ex. repo-\nversion\n/...). Vi vill returnera själva pluginroten
 *  så att WordPress inte installerar under fel mappnamn.
 *
 *  Strategi:
 *   1) Om huvudfilen (basename från hook_extra['plugin']) finns i toppnivån → returnera $source
 *   2) Leta efter huvudfilen 1–2 nivåer djupare → returnera dess katalog
 *   3) Fallback: leta efter valfri .php med giltig plugin-header i subdir eller rot
 */
add_filter('upgrader_source_selection', function ($source, $remote_source, $upgrader, $hook_extra) {
  if (is_wp_error($source)) {
    return $source;
  }
	if ( ! gitup_owns_upgrader_operation( $hook_extra ) ) {
			return $source;
  }
  gitup_log('source_selection: source=' . $source . ' remote_source=' . $remote_source);

  // === THEME handling: pick directory that contains a valid style.css (Theme Name header) ===
  if (isset($hook_extra['theme']) && $hook_extra['theme'] !== '') {
    if (!gitup_is_valid_theme_stylesheet($hook_extra['theme'])) {
      return new WP_Error('gitup_invalid_theme_stylesheet', __('The theme directory cannot be updated safely.', 'gitup'));
    }
    gitup_log('theme source_selection: expected stylesheet=' . $hook_extra['theme']);
    $theme_root = gitup_find_theme_root_directory($source, $hook_extra['theme']);
    if (is_wp_error($theme_root)) {
      return $theme_root;
    }
    if ($theme_root !== '') {
      $expected_stylesheet = trim((string) $hook_extra['theme'], '/');
      $selected_theme_root = untrailingslashit($theme_root);
      $resolved_root = realpath($selected_theme_root);
      $resolved_working = realpath($remote_source);
      // realpath() uses backslashes on Windows; compare one path representation.
      if ($resolved_root !== false && $resolved_working !== false) {
        $resolved_root = str_replace('\\', '/', $resolved_root);
        $resolved_working = str_replace('\\', '/', $resolved_working);
      }
      if ($resolved_root === false || $resolved_working === false
        || ($resolved_root !== $resolved_working && strpos($resolved_root, trailingslashit($resolved_working)) !== 0)
        || is_link($selected_theme_root)) {
        return new WP_Error('gitup_invalid_theme_source', __('The theme directory is outside the extracted package.', 'gitup'));
      }

      if ($expected_stylesheet !== '' && basename($selected_theme_root) !== $expected_stylesheet) {
        $renamed_theme_root = trailingslashit(dirname($selected_theme_root)) . $expected_stylesheet;
        if (file_exists($renamed_theme_root) || is_link($renamed_theme_root)) {
          // Case-insensitive filesystems may resolve a case-only rename to the
          // selected directory itself. Permit that alias, never another entry.
          $selected_stat = @stat($selected_theme_root);
          $target_stat = @stat($renamed_theme_root);
          $same_directory = strcasecmp($selected_theme_root, $renamed_theme_root) === 0
            && !is_link($renamed_theme_root) && $selected_stat && $target_stat
            && $selected_stat['dev'] === $target_stat['dev'] && $selected_stat['ino'] === $target_stat['ino'];
          if (!$same_directory) {
            return new WP_Error('gitup_theme_source_collision', __('The package contains a conflicting theme directory.', 'gitup'));
          }
        }
        if (@rename($selected_theme_root, $renamed_theme_root)) {
          $theme_root = trailingslashit($renamed_theme_root);
          gitup_log('theme: renamed selected root to expected stylesheet: ' . $theme_root);
        } else {
          gitup_log('theme: failed to rename selected root ' . $selected_theme_root . ' to ' . $renamed_theme_root);
          return new WP_Error('gitup_theme_source_rename_failed', __('The theme directory could not be renamed safely.', 'gitup'));
        }
      }

      if (basename(untrailingslashit($theme_root)) !== $expected_stylesheet || !is_dir($theme_root) || is_link(untrailingslashit($theme_root))) {
        return new WP_Error('gitup_invalid_theme_source', __('The theme directory does not match the requested theme.', 'gitup'));
      }
      gitup_log('theme: selected theme root ' . $theme_root . ' for stylesheet ' . $hook_extra['theme']);
      gitup_log_glob_contents('theme: selected root contents', $theme_root);
      return $theme_root;
    }
    gitup_log('theme: no valid theme root found under source ' . $source);
    gitup_log_glob_contents('theme: source contents', $source);
    return new WP_Error('gitup_invalid_theme_source', __('The package does not contain a valid theme directory.', 'gitup'));
  }

  $expected_dir = null;
  $main_file = null;
  if (!empty($hook_extra['plugin'])) {
    // ex: gitup/index.php
    $plugin_basename = $hook_extra['plugin'];
    $expected_dir = dirname($plugin_basename); // gitup
    $main_file = basename($plugin_basename);   // index.php
  }

  $join = function ($a, $b) {
    return trailingslashit($a) . ltrim($b, '/');
  };

  if (!empty($main_file)) {
    // Steg 1: kontrollera om pluginets huvudfil ligger i toppnivån
    // 1) Finns pluginets huvudfil i toppnivån av källmappen?
    if (file_exists($join($source, $main_file))) {
      // Inspektera huvudfilens header
      $mf = $join($source, $main_file);
      $snippet = @file_get_contents($mf, false, null, 0, 1024);
      $has_header = false;
      $plugin_name = '';
      if ($snippet !== false) {
        if (preg_match('/^\s*\*?\s*Plugin Name:\s*(.+)$/mi', $snippet, $m)) {
          $has_header = true;
          $plugin_name = trim($m[1]);
        }
      }
      gitup_log('main file header check: file=' . $mf . ' has_header=' . ($has_header ? 'yes' : 'no') . ' plugin_name=' . $plugin_name);
      gitup_log('main file found at top-level. returning ' . $source);
      gitup_log_glob_contents('ls(source)', $source);
      return $source;
    }

    // Steg 2: sök 1–2 nivåer ner efter huvudfilen
    $matches = [];
    $level1 = glob($join($source, '*/' . $main_file));
    if (is_array($level1)) { $matches = array_merge($matches, $level1); }
    $level2 = glob($join($source, '*/*/' . $main_file));
    if (is_array($level2)) { $matches = array_merge($matches, $level2); }

    if (!empty($matches)) {
      $plugin_main_path = $matches[0];
      $plugin_dir_found = dirname($plugin_main_path);
      gitup_log('main file found deeper. plugin_dir_found=' . $plugin_dir_found);
      gitup_log_glob_contents('ls(plugin_dir_found)', $plugin_dir_found);
      return $plugin_dir_found;
    }
  }

  // Steg 3: fallback — leta efter plugin-header i underkataloger
  $dirs = glob(trailingslashit($source) . '*', GLOB_ONLYDIR);
  if (is_array($dirs)) {
    foreach ($dirs as $dir) {
      foreach (glob(trailingslashit($dir) . '*.php') as $phpfile) {
        $contents = @file_get_contents($phpfile, false, null, 0, 8192);
        if ($contents !== false && preg_match('/^\s*\*?\s*Plugin Name:\s*(.+)$/mi', $contents)) {
          gitup_log('fallback subdir plugin header in ' . $dir);
          gitup_log_glob_contents('ls(dir)', $dir);
          return $dir;
        }
      }
    }
  }

  // Steg 3b: fallback — eller i rotkatalogen
  foreach (glob(trailingslashit($source) . '*.php') as $phpfile) {
    $contents = @file_get_contents($phpfile, false, null, 0, 8192);
    if ($contents !== false && preg_match('/^\s*\*?\s*Plugin Name:\s*(.+)$/mi', $contents)) {
      gitup_log('fallback root-level plugin header in ' . $phpfile . ' returning ' . $source);
      gitup_log_glob_contents('ls(source)', $source);
      return $source;
    }
  }

  gitup_log('no valid plugin dir detected; returning original source ' . $source);
  gitup_log_glob_contents('ls(source-final)', $source);
  return $source;
}, 10, 4);

if (!function_exists('gitup_validate_theme_install_result')) {
  function gitup_validate_theme_install_result($result, $hook_extra) {
	if ( ! gitup_owns_upgrader_operation( $hook_extra ) ) {
			return $result;
		}
    if (is_wp_error($result) || !is_array($result) || !isset($hook_extra['theme']) || $hook_extra['theme'] === '') {
      return $result;
    }
    $stylesheet = is_int($hook_extra['theme']) ? (string) $hook_extra['theme'] : $hook_extra['theme'];
    if (!gitup_is_valid_theme_stylesheet($stylesheet)
      || empty($result['destination'])
      || untrailingslashit($result['destination']) !== untrailingslashit(get_theme_root($stylesheet)) . '/' . $stylesheet
      || !isset($result['destination_name']) || $result['destination_name'] !== $stylesheet) {
      return new WP_Error('gitup_theme_destination_mismatch', __('The installed theme destination does not match the requested theme.', 'gitup'));
    }
    return $result;
  }
}

// Check the actual destination before core can switch the active theme.
add_filter('upgrader_post_install', function ($response, $hook_extra, $result) {
  if (is_wp_error($response)) {
    return $response;
  }
  $checked = gitup_validate_theme_install_result($result, $hook_extra);
  return is_wp_error($checked) ? $checked : $response;
}, 5, 3);

add_filter('upgrader_install_package_result', function ($result, $hook_extra) {
	if ( ! gitup_owns_upgrader_operation( $hook_extra ) ) {
		return $result;
	}
  $result = gitup_validate_theme_install_result($result, $hook_extra);
  gitup_log_upgrader_result('install_package_result', $result);
  return $result;
}, 10, 2);

/**
 * upgrader_post_install — logga vad som faktiskt kopierades vart
 */
add_action('upgrader_post_install', function ($true, $hook_extra, $result) {
	if ( ! gitup_owns_upgrader_operation( $hook_extra ) ) {
		return $true;
	}
  gitup_log('post_install: destination=' . ($result['destination'] ?? '') . ' source=' . ($result['source'] ?? ''));
  if (!empty($result['destination'])) {
    gitup_log_glob_contents('ls(destination)', $result['destination']);
  }
  if (!empty($result['source'])) {
    gitup_log_glob_contents('ls(source)', $result['source']);
  }
  return $true;
}, 10, 3);

/**
 * upgrader_package_options — tvinga rätt destinationsmapp för plugins
 *
 *  Vi vill försäkra oss om att uppdateringen landar i samma pluginmapp som
 *  tidigare (utan att tagg hamnar i katalognamnet). Detta minskar risken att
 *  WordPress avaktiverar pluginet p.g.a. ändrat mappnamn.
 */
add_filter('upgrader_package_options', function ($options) {
  gitup_log('package_options: evaluating update destination');

  // Gäller bara pluginuppdateringar där vi vet vilken plugin som uppdateras
  $hook_extra = isset($options['hook_extra']) && is_array($options['hook_extra']) ? $options['hook_extra'] : [];
	if ( ! gitup_owns_upgrader_operation( $hook_extra ) ) {
		return $options;
	}
	if ( ! empty( $hook_extra['gitup_install_from_url'] ) ) {
		return $options;
	}
  if (!empty($hook_extra['plugin'])) {
    $plugin_basename = $hook_extra['plugin']; // ex: gitup/index.php
    $expected_dir = gitup_get_plugin_directory($plugin_basename); // gitup

    if ($expected_dir !== '' && !empty($options['destination']) && defined('WP_PLUGIN_DIR')) {
      $plugins_dir = trailingslashit(WP_PLUGIN_DIR);
      $options['destination'] = trailingslashit($plugins_dir . $expected_dir);
      $options['destination_name'] = $expected_dir;
      $options['clear_destination'] = true; // rensa/skriv över
      $options['abort_if_destination_exists'] = false;
    }
  }

  // Handle theme updates: ensure destination is the existing theme directory and do not abort if it exists
  if (empty($hook_extra['plugin']) && isset($hook_extra['theme']) && $hook_extra['theme'] !== '') {
    $theme_stylesheet = $hook_extra['theme']; // e.g. vc-theme-2023
    if (!empty($options['destination'])) {
      // Keep destination at themes root; source_selection renames the extracted
      // theme directory to the active stylesheet so core computes destination_name correctly.
      $options['destination'] = get_theme_root($theme_stylesheet);
      unset($options['destination_name']);
      $options['clear_destination'] = true; // overwrite existing files during update
      $options['abort_if_destination_exists'] = false; // allow existing theme dir
      gitup_log('package_options(theme): stylesheet=' . $theme_stylesheet . ' destination=' . $options['destination']);
    }
  }

  gitup_log('package_options: destination policy applied');
  return $options;
});

// Visa en tydlig notice i admin om token markerats som ogiltig, men undertryck vid nyligen ändrad token (ej verifierad än)
add_action('admin_notices', function () {
  if (!current_user_can('manage_options')) return;
  $token = get_option('gitup_github_token', '');
  if (empty($token)) return; // ingen token satt → ingen notice

  $status = get_option('gitup_token_status');
  if (!is_array($status)) return;

  // Visa inte notice om token nyligen uppdaterats men ännu inte verifierats
  $last_checked = isset($status['last_checked']) ? (int) $status['last_checked'] : 0;
  $last_updated = (int) get_option('gitup_token_last_updated');
  if ($last_updated && (!$last_checked || $last_checked < $last_updated)) {
    return; // token ändrades efter senaste check → vänta tills en ny kontroll skett
  }

  if (($status['status'] ?? '') !== 'invalid') return;

  $settings_url = esc_url(admin_url('tools.php?page=gitup-settings'));
echo '<div class="notice notice-error"><p>'
   . esc_html__('GitUp: Your GitHub token appears invalid or has expired.', 'gitup')
   . ' <a href="' . $settings_url . '">' . esc_html__('Update the token here.', 'gitup') . '</a>'
   . '</p></div>';
});
