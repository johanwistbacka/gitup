<?php
/**
 * GitUp-owned update metadata and installed-target protection (no network).
 *
 * @package GitUp
 */

/**
 * Whether automatic GitUp checks are disabled in this environment.
 */
function gitup_is_local_environment() {
	return 'local' === wp_get_environment_type();
}

/**
 * Find the installed component repository without network access.
 *
 * @param mixed $type Value to inspect.
 * @param mixed $key Value to inspect.
 */
function gitup_component_repo( $type, $key ) {
	if ( 'plugin' === $type ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		return isset( $plugins[ $key ] ) ? gitup_get_plugin_repo_url( $plugins[ $key ] ) : '';
	}
	$themes = wp_get_themes();
	return isset( $themes[ $key ] ) ? gitup_get_theme_repo_url( $themes[ $key ] ) : '';
}

/**
 * Resolve the logical component root and main entry.
 *
 * @param mixed $type Value to inspect.
 * @param mixed $key Value to inspect.
 */
function gitup_component_target( $type, $key ) {
	if ( ! is_string( $key ) || '' === $key ) {
		return array();
	}
	if ( 'plugin' === $type ) {
		$directory = gitup_get_plugin_directory( $key );
		if ( '' === $directory ) {
			return array();
		}
		return array( untrailingslashit( WP_PLUGIN_DIR ), $directory, $key );
	}
	if ( ! gitup_is_valid_theme_stylesheet( $key ) ) {
		return array();
	}
	return array( untrailingslashit( get_theme_root( $key ) ), $key, $key );
}

/**
 * Inspect logical path segments without resolving away links.
 *
 * @param mixed $target Value to inspect.
 */
function gitup_target_is_linked( $target ) {
	$path = $target[0];
	// A symlinked wp-content/custom-root ancestor also redirects this target.
	$ancestor = $path;
	while ( dirname( $ancestor ) !== $ancestor ) {
		if ( is_link( $ancestor ) ) {
			return true;
		}
		$ancestor = dirname( $ancestor );
	}
	foreach ( explode( '/', $target[2] ) as $segment ) {
		$path .= '/' . $segment;
		if ( is_link( $path ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Check destination policy before discovery or mutation.
 *
 * @param mixed $type Value to inspect.
 * @param mixed $key Value to inspect.
 * @param mixed $explicit Value to inspect.
 * @param mixed $mutation Value to inspect.
 */
function gitup_target_error( $type, $key, $explicit = false, $mutation = false ) {
	if ( is_int( $key ) ) {
		$key = (string) $key;
	}
	if ( ! $explicit && '' === gitup_component_repo( $type, $key ) && ! gitup_has_cached_target_evidence( $type, $key ) ) {
		return false;
	}
	$target = gitup_component_target( $type, $key );
	if ( ! $target ) {
		return new WP_Error( 'gitup_invalid_target', __( 'The GitUp destination cannot be verified.', 'gitup' ) );
	}
	$linked = gitup_target_is_linked( $target );
	// URL installs carry a synthetic main filename. Inspect every installed
	// main file in the same destination too, rather than trusting that name.
	if ( 'plugin' === $type && file_exists( $target[0] . '/' . $target[1] ) && function_exists( 'get_plugins' ) ) {
		foreach ( get_plugins() as $file => $info ) {
			if ( gitup_get_plugin_directory( $file ) === $target[1] ) {
				$linked = $linked || gitup_target_is_linked( array( $target[0], $target[1], $file ) );
			}
		}
	}
	if ( $linked || ( $mutation && gitup_tree_is_unsafe( $target[0] . '/' . $target[1] ) ) ) {
		return new WP_Error( 'gitup_linked_target', __( 'GitUp cannot overwrite a linked plugin or theme.', 'gitup' ) );
	}
	if ( gitup_is_local_environment() && file_exists( $target[0] . '/' . $target[1] ) ) {
		return new WP_Error( 'gitup_local_target', __( 'GitUp updates are disabled for existing components in local environments.', 'gitup' ) );
	}
	return false;
}

/**
 * Classify a supplied cache entry without reading transients.
 *
 * @param mixed $entry Value to inspect.
 * @param mixed $type Value to inspect.
 * @param mixed $key Value to inspect.
 */
function gitup_owns_update_entry( $entry, $type, $key ) {
	$row  = (array) $entry;
	$repo = gitup_component_repo( $type, $key );
	if ( '' === $repo ) {
		$repo = gitup_marked_update_repo( $entry, $type, $key );
	}
	if ( '' === $repo || ( isset( $row['gitup_repo'] ) && $row['gitup_repo'] !== $repo ) ) {
		return false;
	}
	$package = $row['package'] ?? '';
	if ( '' === $package ) {
		return isset( $row['gitup_repo'] ) && $row['gitup_repo'] === $repo;
	}
	if ( ! is_string( $package ) || empty( $row['new_version'] ) || ! is_string( $row['new_version'] ) ) {
		return false;
	}
	$expected = 'https://codeload.github.com' . wp_parse_url( $repo, PHP_URL_PATH ) . '/zip/refs/tags/' . rawurlencode( $row['new_version'] );
	return $package === $expected && 'package' === gitup_classify_github_request_url( $package );
}

/**
 * Filter and normalize proven GitUp cache entries.
 *
 * @param mixed $value Value to inspect.
 * @param mixed $type Value to inspect.
 */
function gitup_filter_update_cache( $value, $type ) {
	if ( ! is_object( $value ) ) {
		return $value;
	}
	$value        = clone $value;
	$owned_themes = array();
	foreach ( array( 'response', 'no_update' ) as $bucket ) {
		if ( ! isset( $value->$bucket ) || ! is_array( $value->$bucket ) ) {
			continue;
		}
		foreach ( $value->$bucket as $key => $entry ) {
			if ( 'plugin' === $type ) {
				$entry                    = gitup_repair_plugin_schema( $entry, $key );
				$value->{$bucket}[ $key ] = $entry;
			}
			if ( ! gitup_owns_update_entry( $entry, $type, $key ) ) {
				continue;
			}
			$owned_themes[ $key ] = true;
			if ( gitup_is_local_environment() || gitup_target_error( $type, $key, true ) ) {
				// Preserve deny-only evidence outside Core offer buckets. This is
				// per-value metadata, never a package authorization or global flag.
				if ( ! isset( $value->gitup_protected_targets ) || ! is_array( $value->gitup_protected_targets ) ) {
					$value->gitup_protected_targets = array();
				}
				$value->gitup_protected_targets[ $key ] = $entry;
				unset( $value->{$bucket}[ $key ] );
				continue;
			}
			$row               = (array) $entry;
			$repo              = gitup_component_repo( $type, $key );
			$row['gitup_repo'] = '' !== $repo ? $repo : gitup_marked_update_repo( $entry, $type, $key );
			if ( 'plugin' === $type ) {
				$row['plugin']            = $key;
				$row['id']                = $row['gitup_repo'];
				$value->{$bucket}[ $key ] = (object) $row;
			} else {
				$row['theme']             = $key;
				$value->{$bucket}[ $key ] = $row;
			}
		}
	}
	if ( 'theme' === $type && isset( $value->rg_releases ) && is_array( $value->rg_releases ) ) {
		foreach ( $value->rg_releases as $key => $releases ) {
			$repo  = gitup_component_repo( 'theme', $key );
			$owned = isset( $owned_themes[ $key ] ) || ( '' !== $repo && ( $value->gitup_repos[ $key ] ?? '' ) === $repo );
			if ( $owned && ( gitup_is_local_environment() || gitup_target_error( 'theme', $key, true ) ) ) {
				unset( $value->rg_releases[ $key ], $value->gitup_repos[ $key ] );
			}
		}
	}
	return $value;
}

foreach ( array(
	'plugin' => 'plugins',
	'theme'  => 'themes',
) as $gitup_type => $gitup_plural ) {
	add_filter(
		'site_transient_update_' . $gitup_plural,
		function ( $value ) use ( $gitup_type ) {
			return gitup_filter_update_cache( $value, $gitup_type );
		},
		20
	);
}

/**
 * Identify GitUp source and destination mapping operations.
 *
 * @param mixed $extra Value to inspect.
 */
function gitup_owns_upgrader_operation( $extra ) {
	return ! empty( $extra['gitup_install_from_url'] ) || ! empty( $extra['gitup_package'] );
}

add_filter(
	'upgrader_package_options',
	function ( $options ) {
		if ( ! empty( $options['package'] ) && gitup_is_authorized_package_url( $options['package'] ) ) {
			$options['hook_extra']['gitup_package'] = true;
		}
		return $options;
	},
	1
);

/**
 * Reject protected installed targets before Core mutation.
 *
 * @param mixed $reply Value to inspect.
 * @param mixed $extra Value to inspect.
 */
function gitup_guard_upgrader_target( $reply, $extra ) {
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	foreach ( array( 'plugin', 'theme' ) as $type ) {
		if ( isset( $extra[ $type ] ) && '' !== $extra[ $type ] ) {
			$error = gitup_target_error( $type, $extra[ $type ], gitup_owns_upgrader_operation( $extra ), true );
			if ( $error ) {
				return $error;
			}
			if ( gitup_owns_upgrader_operation( $extra ) || '' !== gitup_component_repo( $type, $extra[ $type ] ) || gitup_has_cached_target_evidence( $type, $extra[ $type ] ) ) {
				$error = gitup_backup_target_error( $extra );
				if ( $error ) {
					return $error;
				}
			}
		}
	}
	$backup = $extra['temp_backup'] ?? array();
	if ( is_array( $backup ) && isset( $backup['dir'], $backup['slug'] ) && is_string( $backup['dir'] ) && is_string( $backup['slug'] ) ) {
		$backup_path = untrailingslashit( WP_CONTENT_DIR ) . '/upgrade-temp-backup/' . $backup['dir'] . '/' . $backup['slug'];
		$seen        = array();
		if ( gitup_cleanup_reaches_managed_target( $backup_path, gitup_managed_target_roots(), $seen ) ) {
			return new WP_Error( 'gitup_protected_backup', __( 'The temporary backup cleanup can reach an installed GitUp component.', 'gitup' ) );
		}
	}
	return $reply;
}
add_filter( 'upgrader_pre_install', 'gitup_guard_upgrader_target', -100, 2 );

/** Runs after source mapping, before Core's backup/clear/copy operations. */
add_filter(
	'upgrader_source_selection',
	function ( $source, $remote, $upgrader, $extra ) {
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$checked = gitup_guard_upgrader_target( true, $extra );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		if ( isset( $extra['gitup_destination'] ) ) {
			$destination = untrailingslashit( $extra['gitup_destination'] );
			$roots       = array( untrailingslashit( WP_PLUGIN_DIR ), untrailingslashit( get_theme_root() ) );
			foreach ( wp_get_themes() as $stylesheet => $theme ) {
				$roots[] = untrailingslashit( get_theme_root( $stylesheet ) );
			}
			if ( in_array( $destination, $roots, true ) ) {
				$destination .= '/' . basename( untrailingslashit( $source ) );
			}
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				if ( ! empty( $extra[ $type ] ) && gitup_owns_upgrader_operation( $extra ) ) {
					$target      = gitup_component_target( $type, (string) $extra[ $type ] );
					$backup      = $extra['temp_backup'] ?? array();
					$backup_path = isset( $backup['src'], $backup['slug'] ) ? untrailingslashit( $backup['src'] ) . '/' . $backup['slug'] : '';
					if ( ! $target || $destination !== $target[0] . '/' . $target[1] || ( '' !== $backup_path && $backup_path !== $target[0] . '/' . $target[1] ) ) {
						return new WP_Error( 'gitup_destination_mismatch', __( 'The GitUp destination changed during installation.', 'gitup' ) );
					}
				}
			}
			// An unrelated package can still target an installed GitUp component.
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				foreach ( gitup_known_target_keys( $type ) as $key ) {
					$target = gitup_component_target( $type, $key );
					if ( ! $target ) {
						continue;
					}
					$path                = $target[0] . '/' . $target[1];
					$backup              = $extra['temp_backup'] ?? array();
					$backup_path         = isset( $backup['src'], $backup['slug'] ) ? untrailingslashit( $backup['src'] ) . '/' . $backup['slug'] : '';
					$destination_matches = gitup_destination_overlaps_target( $destination, $path );
					$backup_matches      = '' !== $backup_path && gitup_destination_overlaps_target( $backup_path, $path );
					if ( $destination_matches || $backup_matches ) {
						foreach ( array( $destination_matches ? $destination : '', $backup_matches ? $backup_path : '' ) as $matched_path ) {
							if ( '' !== $matched_path && gitup_target_is_linked( array( dirname( $matched_path ), basename( $matched_path ), basename( $matched_path ) ) ) ) {
								return new WP_Error( 'gitup_linked_target', __( 'GitUp cannot overwrite a linked plugin or theme.', 'gitup' ) );
							}
						}
						$error = gitup_target_error( $type, $key, false, true );
						if ( ! $error ) {
							$error = gitup_backup_target_error( $extra + array( $type => $key ) );
						}
						if ( $error ) {
							return $error;
						}
					}
				}
			}
		}
		// Core installs may have no plugin/theme key. Infer only the final source
		// directory that Core will append to its standard installation root.
		if ( ! isset( $extra['type'] ) ) {
			if ( is_a( $upgrader, 'Plugin_Upgrader' ) ) {
				$extra['type'] = 'plugin';
			}
			if ( is_a( $upgrader, 'Theme_Upgrader' ) ) {
				$extra['type'] = 'theme';
			}
		}
		if ( empty( $extra['plugin'] ) && empty( $extra['theme'] ) && isset( $extra['type'] ) ) {
			$slug = basename( untrailingslashit( $source ) );
			if ( 'plugin' === $extra['type'] ) {
				foreach ( gitup_known_target_keys( 'plugin' ) as $file ) {
					if ( gitup_get_plugin_directory( $file ) === $slug ) {
						$error = gitup_target_error( 'plugin', $file, false, true );
						if ( $error ) {
							return $error;
						}
					}
				}
			} elseif ( 'theme' === $extra['type'] ) {
				$error = gitup_target_error( 'theme', $slug, false, true );
				if ( $error ) {
					return $error;
				}
			}
		}
		return $source;
	},
	PHP_INT_MAX,
	4
);

/**
 * Enumerate installed and cached targets for denial only, never authorization.
 *
 * @param string $type Component type.
 * @return array
 */
function gitup_known_target_keys( $type ) {
	$keys      = array();
	$inventory = 'plugin' === $type ? get_plugins() : wp_get_themes();
	foreach ( $inventory as $key => $component ) {
		if ( '' !== gitup_component_repo( $type, $key ) ) {
			$keys[ $key ] = true;
		}
	}
	$value = get_site_transient( 'update_' . $type . 's' );
	foreach ( array( 'response', 'no_update', 'gitup_protected_targets' ) as $bucket ) {
		if ( ! is_object( $value ) || ! isset( $value->$bucket ) || ! is_array( $value->$bucket ) ) {
			continue;
		}
		foreach ( $value->$bucket as $key => $entry ) {
			if ( gitup_protective_cache_entry( $entry, $type, $key ) ) {
				$keys[ $key ] = true;
			}
		}
	}
	// PHP converts numeric stylesheet array keys to integers. Targets require strings.
	return array_map( 'strval', array_keys( $keys ) );
}

/**
 * Resolve existing ancestors too, so a not-yet-created alias child is compared.
 *
 * @param string $path Destination or component path.
 * @return string
 */
function gitup_destination_comparison_path( $path ) {
	$path = untrailingslashit( str_replace( '\\', '/', $path ) );
	$tail = '';
	$base = $path;
	while ( false === realpath( $base ) && dirname( $base ) !== $base ) {
		$tail = '/' . basename( $base ) . $tail;
		$base = dirname( $base );
	}
	$resolved = realpath( $base );
	return false === $resolved ? $path : untrailingslashit( str_replace( '\\', '/', $resolved ) ) . $tail;
}

/**
 * Compare logical and physical destinations at directory boundaries.
 *
 * @param string $destination Final destination or backup source.
 * @param string $target Known component root.
 * @return bool
 */
function gitup_destination_overlaps_target( $destination, $target ) {
	return gitup_paths_overlap( untrailingslashit( $destination ), $target )
		|| gitup_paths_overlap( gitup_destination_comparison_path( $destination ), gitup_destination_comparison_path( $target ) );
}

/**
 * Inspect a tree without following links; unreadable entries fail closed.
 *
 * @param mixed $path Value to inspect.
 */
function gitup_tree_is_unsafe( $path ) {
	if ( is_link( $path ) ) {
		return true;
	}
	if ( ! file_exists( $path ) ) {
		return false;
	}
	if ( ! is_readable( $path ) ) {
		return true;
	}
	if ( ! is_dir( $path ) ) {
		return false;
	}
	// Directory access was checked above; a concurrent permission change
	// still produces a failed result and blocks the operation.
	$entries = scandir( $path );
	if ( false === $entries ) {
		return true;
	}
	foreach ( $entries as $entry ) {
		if ( '.' !== $entry && '..' !== $entry && gitup_tree_is_unsafe( $path . '/' . $entry ) ) {
			return true;
		}
	}
	return false;
}

/** Bind destination to this run's hook_extra, never to the reused upgrader. */
add_filter(
	'upgrader_package_options',
	function ( $options ) {
		if ( ! empty( $options['package'] ) ) {
			$options['hook_extra']['gitup_destination'] = $options['destination'] ?? '';
		}
		return $options;
	},
	PHP_INT_MAX
);

/**
 * Preserve another provider's decision in either cache bucket.
 *
 * @param mixed $value Update cache object.
 * @param mixed $type Component type.
 * @param mixed $key Installed component key.
 * @return bool
 */
function gitup_has_foreign_update( $value, $type, $key ) {
	foreach ( array( 'response', 'no_update' ) as $bucket ) {
		if ( isset( $value->$bucket ) && ! is_array( $value->$bucket ) ) {
			return true;
		}
		if ( isset( $value->$bucket ) && array_key_exists( $key, $value->$bucket ) && ! gitup_owns_update_entry( $value->{$bucket}[ $key ], $type, $key ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Validate Core's backup destination before deactivation and again before move.
 *
 * @param mixed $extra Current operation context.
 * @return false|WP_Error
 */
function gitup_backup_target_error( $extra ) {
	if ( empty( $extra['temp_backup'] ) ) {
		return false;
	}
	$backup = $extra['temp_backup'];
	if ( ! is_array( $backup ) || ! isset( $backup['src'], $backup['slug'], $backup['dir'] ) || ! is_string( $backup['src'] ) || ! is_string( $backup['slug'] ) || ! is_string( $backup['dir'] ) ) {
		return new WP_Error( 'gitup_backup_target', __( 'The temporary backup destination cannot be verified.', 'gitup' ) );
	}
	if ( ! in_array( $backup['dir'], array( 'plugins', 'themes' ), true ) || '' === $backup['slug'] || gitup_get_plugin_directory( $backup['slug'] . '/entry.php' ) !== $backup['slug'] ) {
		return new WP_Error( 'gitup_backup_target', __( 'The temporary backup destination cannot be verified.', 'gitup' ) );
	}
	foreach ( array(
		'plugin' => 'plugins',
		'theme'  => 'themes',
	) as $type => $directory ) {
		if ( isset( $extra[ $type ] ) ) {
			$target = gitup_component_target( $type, (string) $extra[ $type ] );
			if ( ! $target || $backup['dir'] !== $directory || untrailingslashit( $backup['src'] ) . '/' . $backup['slug'] !== $target[0] . '/' . $target[1] ) {
				return new WP_Error( 'gitup_backup_target', __( 'The temporary backup source does not match the component.', 'gitup' ) );
			}
		}
	}
	$root     = untrailingslashit( WP_CONTENT_DIR ) . '/upgrade-temp-backup';
	$relative = $backup['dir'] . '/' . $backup['slug'];
	if ( gitup_target_is_linked( array( $root, $relative, $relative ) ) || gitup_tree_is_unsafe( $root . '/' . $relative ) ) {
		return new WP_Error( 'gitup_linked_backup', __( 'GitUp cannot use a linked or unreadable temporary backup destination.', 'gitup' ) );
	}
	return false;
}

/**
 * Reject protected rollback destinations before download, not only before move.
 * Core can schedule restoration after a source-selection error without moving
 * a new backup. An older backup must never bypass the target policy that way.
 *
 * @param array $extra Current operation context, independent of component key.
 * @return false|WP_Error
 */
function gitup_backup_restore_target_error( $extra ) {
	$backup = $extra['temp_backup'] ?? array();
	if ( ! is_array( $backup ) || ! isset( $backup['src'], $backup['slug'] ) || ! is_string( $backup['src'] ) || ( ! is_string( $backup['slug'] ) && ! is_int( $backup['slug'] ) ) || '' === $backup['src'] || '' === (string) $backup['slug'] ) {
		return false;
	}
	$restore_path = untrailingslashit( $backup['src'] ) . '/' . (string) $backup['slug'];
	foreach ( array( 'plugin', 'theme' ) as $type ) {
		foreach ( gitup_known_target_keys( $type ) as $key ) {
			$target = gitup_component_target( $type, $key );
			if ( ! $target || ! gitup_destination_overlaps_target( $restore_path, $target[0] . '/' . $target[1] ) ) {
				continue;
			}
			if ( gitup_target_is_linked( array( dirname( $restore_path ), basename( $restore_path ), basename( $restore_path ) ) ) ) {
				return new WP_Error( 'gitup_linked_target', __( 'GitUp cannot overwrite a linked plugin or theme.', 'gitup' ) );
			}
			// These keys already have installed or deny-only cache evidence.
			$error = gitup_target_error( $type, $key, true, true );
			if ( $error ) {
				return $error;
			}
		}
	}
	return false;
}

/**
 * Check Core's shared staging path before unpack_package can recursively clean it.
 *
 * @param mixed $reply Previous download result.
 * @param mixed $package Requested package.
 * @param mixed $upgrader Current upgrader.
 * @param mixed $extra Current operation context.
 * @return mixed
 */
function gitup_guard_staging_path( $reply, $package, $upgrader, $extra = array() ) {
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	$error = gitup_backup_restore_target_error( $extra );
	if ( $error ) {
		return $error;
	}
	$managed = gitup_owns_upgrader_operation( $extra );
	foreach ( array( 'plugin', 'theme' ) as $type ) {
		if ( isset( $extra[ $type ] ) && ( '' !== gitup_component_repo( $type, $extra[ $type ] ) || gitup_has_cached_target_evidence( $type, $extra[ $type ] ) ) ) {
			$managed = true;
		}
	}
	if ( ! $managed && ! gitup_is_authorized_package_url( $package ) ) {
		$roots = gitup_managed_target_roots();
		$seen  = array();
		if ( gitup_cleanup_reaches_managed_target( untrailingslashit( WP_CONTENT_DIR ) . '/upgrade', $roots, $seen, true ) ) {
			return new WP_Error( 'gitup_protected_staging', __( 'The staging cleanup can reach an installed GitUp component.', 'gitup' ) );
		}
		return $reply;
	}
	$root = untrailingslashit( WP_CONTENT_DIR );
	if ( gitup_target_is_linked( array( $root, 'upgrade', 'upgrade' ) ) || gitup_tree_is_unsafe( $root . '/upgrade' ) ) {
		return new WP_Error( 'gitup_linked_staging', __( 'GitUp cannot use a linked or unreadable staging directory.', 'gitup' ) );
	}
	return $reply;
}
add_filter( 'upgrader_pre_download', 'gitup_guard_staging_path', -100, 4 );

/**
 * Discover protected logical and physical component roots without cache/API reads.
 *
 * @return array
 */
function gitup_managed_target_roots() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$roots = array();
	foreach ( array(
		'plugin' => get_plugins(),
		'theme'  => wp_get_themes(),
	) as $type => $components ) {
		foreach ( $components as $key => $component ) {
			if ( '' === gitup_component_repo( $type, $key ) ) {
				continue;
			}
			$target = gitup_component_target( $type, (string) $key );
			if ( ! $target ) {
				continue;
			}
			$path     = $target[0] . '/' . $target[1];
			$roots[]  = untrailingslashit( str_replace( '\\', '/', $path ) );
			$resolved = realpath( $path );
			if ( false !== $resolved ) {
				$roots[] = untrailingslashit( str_replace( '\\', '/', $resolved ) );
			}
		}
	}
	foreach ( array( 'plugin', 'theme' ) as $type ) {
		$value = get_site_transient( 'update_' . $type . 's' );
		foreach ( array( 'response', 'no_update', 'gitup_protected_targets' ) as $bucket ) {
			if ( ! is_object( $value ) || ! isset( $value->$bucket ) || ! is_array( $value->$bucket ) ) {
				continue;
			}
			foreach ( $value->$bucket as $key => $entry ) {
				if ( ! gitup_protective_cache_entry( $entry, $type, $key ) ) {
					continue;
				}
				$target   = gitup_component_target( $type, (string) $key );
				$path     = $target[0] . '/' . $target[1];
				$roots[]  = untrailingslashit( str_replace( '\\', '/', $path ) );
				$resolved = realpath( $path );
				if ( false !== $resolved ) {
					$roots[] = untrailingslashit( str_replace( '\\', '/', $resolved ) );
				}
			}
		}
	}
	return array_unique( $roots );
}

/**
 * Detect directory containment in either direction at a path boundary.
 *
 * @param mixed $left First normalized path.
 * @param mixed $right Second normalized path.
 * @return bool
 */
function gitup_paths_overlap( $left, $right ) {
	return $left === $right || 0 === strpos( $left, $right . '/' ) || 0 === strpos( $right, $left . '/' );
}

/**
 * Inspect the paths Core cleanup can reach. Alias traversal here is read-only;
 * canonical visited directories prevent cycles, and protected roots stop descent.
 * Uninspectable reachable directories fail closed when protected roots exist.
 *
 * @param mixed $path Cleanup path.
 * @param mixed $roots Protected roots.
 * @param mixed $seen Canonical directories already inspected.
 * @param mixed $skip_index Whether Core preserves index.php in this directory.
 * @return bool
 */
function gitup_cleanup_reaches_managed_target( $path, $roots, &$seen, $skip_index = false ) {
	if ( ! $roots ) {
		return false;
	}
	$logical = untrailingslashit( str_replace( '\\', '/', $path ) );
	foreach ( $roots as $root ) {
		if ( gitup_paths_overlap( $logical, $root ) ) {
			return true;
		}
	}
	if ( ! file_exists( $path ) && ! is_link( $path ) ) {
		return false;
	}
	$resolved = realpath( $path );
	if ( false === $resolved ) {
		return true;
	}
	$resolved = untrailingslashit( str_replace( '\\', '/', $resolved ) );
	foreach ( $roots as $root ) {
		if ( gitup_paths_overlap( $resolved, $root ) ) {
			return true;
		}
	}
	if ( ! is_dir( $path ) || isset( $seen[ $resolved ] ) ) {
		return false;
	}
	$seen[ $resolved ] = true;
	if ( ! is_readable( $path ) ) {
		return true;
	}
	$entries = scandir( $path );
	if ( false === $entries ) {
		return true;
	}
	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry || ( $skip_index && 'index.php' === $entry ) ) {
			continue;
		}
		if ( gitup_cleanup_reaches_managed_target( $path . '/' . $entry, $roots, $seen ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Recognize cached target evidence only for denying mutation, never for auth or
 * provider ownership. A missing header must not make an existing link writable.
 *
 * @param mixed $entry Cached entry.
 * @param mixed $type Component type.
 * @param mixed $key Installed component key.
 * @return bool
 */
function gitup_protective_cache_entry( $entry, $type, $key ) {
	$target = gitup_component_target( $type, (string) $key );
	if ( ! $target || ( ! is_array( $entry ) && ! is_object( $entry ) ) ) {
		return false;
	}
	// A readable installed header outranks an old cache hint. Do not claim a
	// known unrelated provider merely because its package happens to be codeload.
	$inventory = 'plugin' === $type ? get_plugins() : wp_get_themes();
	if ( isset( $inventory[ $key ] ) && '' === gitup_component_repo( $type, $key ) ) {
		return false;
	}
	$row               = (array) $entry;
	$identity          = 'plugin' === $type ? 'slug' : 'theme';
	$expected_identity = 'plugin' === $type ? $target[1] : (string) $key;
	$actual_identity   = $row[ $identity ] ?? '';
	// Core-style numeric stylesheet keys can also be emitted as integer fields.
	if ( 'theme' === $type && is_int( $actual_identity ) ) {
		$actual_identity = (string) $actual_identity;
	}
	if ( $actual_identity !== $expected_identity ) {
		return false;
	}
	if ( isset( $row['plugin'] ) && 'plugin' === $type && $row['plugin'] !== $key ) {
		return false;
	}
	$package = $row['package'] ?? '';
	if ( '' === $package ) {
		$repo = $row['gitup_repo'] ?? '';
		return is_string( $repo ) && '' !== $repo && gitup_normalize_github_repo_url( $repo ) === $repo;
	}
	if ( ! is_string( $package ) || empty( $row['new_version'] ) || ! is_string( $row['new_version'] ) ) {
		return false;
	}
	$repo = gitup_get_package_repo_url( $package );
	if ( '' === $repo || ( isset( $row['gitup_repo'] ) && $row['gitup_repo'] !== $repo ) ) {
		return false;
	}
	return 'https://codeload.github.com' . wp_parse_url( $repo, PHP_URL_PATH ) . '/zip/refs/tags/' . rawurlencode( $row['new_version'] ) === $package;
}

/**
 * Read target evidence outside cache filtering; does not authorize a package.
 *
 * @param mixed $type Component type.
 * @param mixed $key Installed component key.
 * @return bool
 */
function gitup_has_cached_target_evidence( $type, $key ) {
	$value = get_site_transient( 'update_' . $type . 's' );
	if ( ! is_object( $value ) ) {
		return false;
	}
	foreach ( array( 'response', 'no_update', 'gitup_protected_targets' ) as $bucket ) {
		if ( isset( $value->$bucket ) && is_array( $value->$bucket ) && isset( $value->{$bucket}[ $key ] ) && gitup_protective_cache_entry( $value->{$bucket}[ $key ], $type, $key ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Validate explicit GitUp provenance without reading any update cache.
 * Readable installed headers take precedence over a stale marker.
 *
 * @param mixed $entry Supplied metadata.
 * @param mixed $type Component type.
 * @param mixed $key Validated component key.
 * @return string
 */
function gitup_marked_update_repo( $entry, $type, $key ) {
	$row  = (array) $entry;
	$repo = $row['gitup_repo'] ?? '';
	if ( ! is_string( $repo ) || '' === $repo || gitup_normalize_github_repo_url( $repo ) !== $repo || ! gitup_protective_cache_entry( $entry, $type, $key ) ) {
		return '';
	}
	$installed = gitup_component_repo( $type, $key );
	if ( '' !== $installed && $installed !== $repo ) {
		return '';
	}
	return $repo;
}

/**
 * Repair only a missing mandatory Core field, without claiming provider ownership.
 * A valid existing field and every provider/package field are preserved.
 *
 * @param mixed $entry Supplied plugin object.
 * @param mixed $key Cache array key.
 * @return mixed
 */
function gitup_repair_plugin_schema( $entry, $key ) {
	if ( ! is_object( $entry ) || property_exists( $entry, 'plugin' ) || ! is_string( $key ) || ! preg_match( '/\.php$/i', $key ) ) {
		return $entry;
	}
	$directory = gitup_get_plugin_directory( $key );
	$row       = (array) $entry;
	if ( '' === $directory || ( $row['slug'] ?? '' ) !== $directory || empty( $row['new_version'] ) || ! is_string( $row['new_version'] ) || empty( $row['package'] ) || ! is_string( $row['package'] ) ) {
		return $entry;
	}
	$repo = gitup_get_package_repo_url( $row['package'] );
	if ( '' === $repo || 'https://codeload.github.com' . wp_parse_url( $repo, PHP_URL_PATH ) . '/zip/refs/tags/' . rawurlencode( $row['new_version'] ) !== $row['package'] ) {
		return $entry;
	}
	$entry         = clone $entry;
	$entry->plugin = $key;
	return $entry;
}
