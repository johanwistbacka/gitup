<?php
/**
 * GitUp — Release-prefetch och lazy-load
 * --------------------------------------
 *
 * Modulen håller cache-only läs-helpers, en bakgrunds-prefetch-worker som körs
 * via WP-cron, samt en AJAX-endpoint som row-render fyller varje rad med data
 * från cache utan att blockera pageload med GitHub-anrop.
 *
 * Cache-nyckeln delas med uppdateringsmotorn i `gitup-updater.php`.
 */

if (!function_exists('gitup_get_cached_releases')) {
    /**
     * Läser releases från cache utan att göra HTTP-anrop.
     *
     * Returnerar `null` vid cache-miss så att callern kan skilja på "har inte
     * varmats än" och "tomt resultat" (en tom array kan vara giltig efter ett
     * tidigare fel-svar som cachats).
     *
     * @param string $repo_url
     * @param bool   $include_prereleases
     * @param int    $limit
     * @return array|null
     */
    function gitup_get_cached_releases($repo_url, $include_prereleases = false, $limit = 20) {
        $key = gitup_releases_cache_key($repo_url, $include_prereleases, $limit);
        $value = get_transient($key);
        return is_array($value) ? $value : null;
    }
}

if (!function_exists('gitup_get_tracked_repos')) {
    /**
     * Samlar plugins och teman som har en `UpdateURI` som
     * pekar på GitHub. Returnerar en flat lista som lazy-load-rendern och
     * prefetch-workern itererar över.
     *
     * Den här funktionen är medvetet HTTP-fri — den läser bara plugin-/tema-
     * headern från WordPress in-memory state.
     *
     * @return array<int,array{type:string,github:string,slug:string,name:string,version:string,author:string}>
     */
    function gitup_get_tracked_repos() {
        $tracked = [];
		if ( gitup_is_local_environment() ) {
			return $tracked;
		}

        $plugins = function_exists('get_plugins') ? get_plugins() : [];
        foreach ((array) $plugins as $plugin_file => $info) {
            $repo = function_exists('gitup_get_plugin_repo_url')
                ? gitup_get_plugin_repo_url($info)
                : '';
            if ($repo === '') {
                continue;
			}
			if ( gitup_target_error( 'plugin', $plugin_file, true ) ) {
				continue;
            }
            $tracked[] = [
                'type'    => 'plugin',
                'github'  => $repo,
                'slug'    => (string) $plugin_file,
                'name'    => isset($info['Name']) ? (string) $info['Name'] : '',
                'version' => isset($info['Version']) ? (string) $info['Version'] : '',
                'author'  => isset($info['Author']) ? (string) $info['Author'] : '',
            ];
        }

        $themes = function_exists('wp_get_themes') ? wp_get_themes() : [];
        foreach ((array) $themes as $stylesheet => $theme) {
            $repo = function_exists('gitup_get_theme_repo_url')
                ? gitup_get_theme_repo_url($theme)
                : '';
            if ($repo === '') {
                continue;
            }
            $name    = is_object($theme) && method_exists($theme, 'get') ? (string) $theme->get('Name') : '';
            $version = is_object($theme) && method_exists($theme, 'get') ? (string) $theme->get('Version') : '';
            $author  = is_object($theme) && method_exists($theme, 'get') ? (string) $theme->get('Author') : '';
			if ( gitup_target_error( 'theme', $stylesheet, true ) ) {
				continue;
			}
            $tracked[] = [
                'type'    => 'theme',
                'github'  => $repo,
                'slug'    => (string) $stylesheet,
                'name'    => $name,
                'version' => $version,
                'author'  => $author,
            ];
        }

        return $tracked;
    }
}
