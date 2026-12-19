<?php
/*
╔═════════════════════════════════════════════════════════════════════╗
║ ThemisDB - Hybrid Database System                                   ║
╠═════════════════════════════════════════════════════════════════════╣
  File:            class-themisdb-plugin-updater.php                  ║
  Version:         0.0.2                                              ║
  Last Modified:   2026-03-09 04:08:16                                ║
  Author:          makr-code                                            ║
╠═════════════════════════════════════════════════════════════════════╣
  Quality Metrics:                                                    ║
    • Maturity Level:  🟢 PRODUCTION-READY                             ║
    • Quality Score:   100.0/100                                      ║
    • Total Lines:     336                                            ║
    • Open Issues:     TODOs: 0, Stubs: 0                             ║
╠═════════════════════════════════════════════════════════════════════╣
  Revision History:                                                   ║
    • 2a1fb0423  2026-03-03  Merge branch 'develop' into copilot/audit-src-module-docu... ║
    • 9d3ecaa0e  2026-02-28  Add ThemisDB Wiki Integration plugin with documentation i... ║
╠═════════════════════════════════════════════════════════════════════╣
  Status: ✅ Production Ready                                          ║
╚═════════════════════════════════════════════════════════════════════╝
 */


/**
 * ThemisDB Plugin Updater
 * 
 * Handles automatic updates from GitHub repository for ThemisDB plugins.
 * Integrates with WordPress update system.
 * 
 * @package ThemisDB
 * @version 1.0.0
 * @link https://github.com/makr-code/wordpressPlugins
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('ThemisDB_Plugin_Updater')) {

class ThemisDB_Plugin_Updater {
    
    /**
     * GitHub username
     * @var string
     */
    private $username;
    
    /**
     * GitHub repository name
     * @var string
     */
    private $repository;

    /**
     * GitHub repository branch
     * @var string
     */
    private $repository_branch = 'main';

    /**
     * Optional plugin base path inside repository
     * @var string
     */
    private $repository_plugin_path = '';
    
    /**
     * Plugin slug (directory name)
     * @var string
     */
    private $plugin_slug;
    
    /**
     * Plugin file path relative to plugins directory
     * @var string
     */
    private $plugin_file;

    /**
     * Absolute plugin directory for lifecycle metadata.
     * @var string
     */
    private $plugin_directory;
    
    /**
     * Current plugin version
     * @var string
     */
    private $version;
    
    /**
     * GitHub API base URL
     * @var string
     */
    private $github_api_url = 'https://api.github.com';
    
    /**
     * Transient cache duration (12 hours)
     * @var int
     */
    private $cache_duration = 43200;
    
    /**
     * Initialize the updater
     * 
     * @param string $plugin_file Main plugin file path
     * @param string $plugin_slug Plugin slug (directory name)
     * @param string $version Current plugin version
     * @param string $username GitHub username (default: makr-code)
     * @param string $repository GitHub repository (default: wordpressPlugins)
     */
    public function __construct($plugin_file, $plugin_slug, $version, $username = 'makr-code', $repository = 'wordpressPlugins') {
        $this->plugin_directory = plugin_dir_path($plugin_file);
        $this->plugin_file = plugin_basename($plugin_file);
        $this->plugin_slug = $plugin_slug;
        $this->version = $version;
        $this->username = apply_filters('themisdb_plugin_updater_repo_owner', $username, $plugin_slug);
        $this->repository = apply_filters('themisdb_plugin_updater_repo_name', $repository, $plugin_slug);
        $this->repository_branch = apply_filters('themisdb_plugin_updater_repo_branch', 'main', $plugin_slug);

        $path = apply_filters('themisdb_plugin_updater_repo_plugin_path', '', $plugin_slug);
        $this->repository_plugin_path = trim((string) $path, '/');
        
        // Hook into WordPress update system
        add_filter('pre_set_site_transient_update_plugins', array($this, 'check_for_update'));
        add_filter('plugins_api', array($this, 'plugin_info'), 10, 3);
        add_filter('upgrader_post_install', array($this, 'after_install'), 10, 3);
        
        // Clear cache when user manually checks for updates
        add_action('admin_init', array($this, 'maybe_clear_cache'));
        add_action('admin_notices', array($this, 'render_lifecycle_notice'));
    }

    /**
     * Show a consistent lifecycle warning for deprecated, compatibility and example plugins.
     */
    public function render_lifecycle_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && !in_array($screen->id, array('plugins', 'plugin-install', 'update-core'), true)) {
            return;
        }
        $metadata_file = trailingslashit($this->plugin_directory) . 'update-info.json';
        if (!is_file($metadata_file)) {
            return;
        }
        $metadata = json_decode((string) file_get_contents($metadata_file), true);
        $lifecycle = is_array($metadata) ? ($metadata['lifecycle'] ?? 'active') : 'active';
        $replacement = is_array($metadata) ? ($metadata['replacement'] ?? '') : '';
        if (!in_array($lifecycle, array('deprecated', 'compatibility', 'example'), true)) {
            return;
        }

        $labels = array(
            'deprecated' => __('DEPRECATED', 'themisdb-updater'),
            'compatibility' => __('COMPATIBILITY', 'themisdb-updater'),
            'example' => __('EXAMPLE ONLY', 'themisdb-updater'),
        );
        $messages = array(
            'deprecated' => __('Dieses Plugin ist veraltet.', 'themisdb-updater'),
            'compatibility' => __('Dieses Plugin ist nur als Kompatibilitaetsschicht gedacht.', 'themisdb-updater'),
            'example' => __('Dieses Plugin ist nur ein Beispiel und nicht fuer Produktion vorgesehen.', 'themisdb-updater'),
        );
        $class = 'deprecated' === $lifecycle ? 'notice-warning' : 'notice-info';
        echo '<div class="notice ' . esc_attr($class) . '"><p><strong>' . esc_html($labels[$lifecycle] . ' · ' . $this->plugin_slug . ':') . '</strong> ' . esc_html($messages[$lifecycle]) . '</p>';
        if ($replacement !== '') {
            echo ' <p>' . esc_html(sprintf(__('Verwende stattdessen: %s', 'themisdb-updater'), $replacement)) . '</p>';
        }
        echo '</div>';
    }
    
    /**
     * Check for plugin updates
     * 
     * @param object $transient WordPress update transient
     * @return object Modified transient
     */
    public function check_for_update($transient) {
        if (empty($transient->checked)) {
            return $transient;
        }

        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = array();
        }

        if (!isset($transient->no_update) || !is_array($transient->no_update)) {
            $transient->no_update = array();
        }

        // Get remote version information
        $remote_version = $this->get_remote_version();

        if (!$remote_version) {
            unset($transient->response[$this->plugin_file]);
            $transient->no_update[$this->plugin_file] = (object) array(
                'slug' => $this->plugin_slug,
                'new_version' => $this->version,
                'url' => "https://github.com/{$this->username}/{$this->repository}",
                'package' => '',
                'tested' => '',
                'requires_php' => '',
                'requires' => '',
                'plugin' => $this->plugin_file,
                'id' => $this->plugin_slug,
            );
            return $transient;
        }

        $local_version = $this->normalize_version($this->version);
        $remote_version_number = $this->normalize_version($remote_version->version);

        $plugin_data = array(
            'slug' => $this->plugin_slug,
            'new_version' => $remote_version_number,
            'url' => $remote_version->homepage,
            'package' => $remote_version->download_url,
            'tested' => $remote_version->tested,
            'requires_php' => $remote_version->requires_php,
            'requires' => $remote_version->requires,
            'plugin' => $this->plugin_file,
            'id' => $this->plugin_slug,
        );

        if (version_compare($local_version, $remote_version_number, '<')) {
            $transient->response[$this->plugin_file] = (object) $plugin_data;
            unset($transient->no_update[$this->plugin_file]);
        } else {
            unset($transient->response[$this->plugin_file]);
            $transient->no_update[$this->plugin_file] = (object) $plugin_data;
        }

        return $transient;
    }
    
    /**
     * Get plugin information for the update details screen
     * 
     * @param false|object|array $result
     * @param string $action
     * @param object $args
     * @return false|object
     */
    public function plugin_info($result, $action, $args) {
        if ($action !== 'plugin_information' || $args->slug !== $this->plugin_slug) {
            return $result;
        }
        
        $remote_version = $this->get_remote_version();
        
        if (!$remote_version) {
            return $result;
        }
        
        $result = (object) array(
            'name' => $remote_version->name,
            'slug' => $this->plugin_slug,
            'version' => $remote_version->version,
            'author' => $remote_version->author,
            'author_profile' => $remote_version->author_profile,
            'requires' => $remote_version->requires,
            'tested' => $remote_version->tested,
            'requires_php' => $remote_version->requires_php,
            'download_link' => $remote_version->download_url,
            'last_updated' => $remote_version->last_updated,
            'sections' => array(
                'description' => $remote_version->description,
                'changelog' => $remote_version->changelog,
            ),
            'banners' => array(),
            'icons' => array(),
        );
        
        return $result;
    }
    
    /**
     * Perform additional actions after plugin installation
     * 
     * @param bool $response Installation response
     * @param array $hook_extra Extra arguments
     * @param array $result Installation result
     * @return array
     */
    public function after_install($response, $hook_extra, $result) {
        global $wp_filesystem;
        
        $install_directory = plugin_dir_path($result['destination']);
        $wp_filesystem->move($result['destination'], $install_directory . $this->plugin_slug);
        $result['destination'] = $install_directory . $this->plugin_slug;

        delete_site_transient('update_plugins');
        delete_site_transient('update_themes');
        delete_transient('themisdb_update_' . $this->plugin_slug);
        
        return $result;
    }
    
    /**
     * Get remote version information.
     * Priority: releases.themisdb.org manifest → GitHub release + update-info.json
     *
     * @return object|false Version information or false on failure
     */
    private function get_remote_version() {
        $cache_key = 'themisdb_update_' . $this->plugin_slug;
        $remote_version = get_transient($cache_key);

        if ($remote_version !== false) {
            return $remote_version;
        }

        // 1. Try official manifest from releases.themisdb.org (set by ThemisDB CI)
        $manifest_remote = $this->fetch_themisdb_org_manifest();
        if ($manifest_remote) {
            set_transient($cache_key, $manifest_remote, $this->cache_duration);
            return $manifest_remote;
        }

        // 2. Fallback: Fetch plugin metadata from GitHub
        $metadata = $this->fetch_plugin_metadata();
        
        if (!$metadata) {
            return false;
        }

        $metadata_version = isset($metadata['version']) ? (string) $metadata['version'] : '';
        
        // Resolve the best matching release for this specific plugin.
        $release = $this->fetch_release_for_plugin();

        if (!$release && !empty($metadata_version)) {
            $download_url = isset($metadata['download_url'])
                ? (string) $metadata['download_url']
                : $this->build_download_url_from_version($metadata_version);

            $remote_version = (object) array(
                'version' => $metadata_version,
                'name' => isset($metadata['name']) ? $metadata['name'] : $this->plugin_slug,
                'slug' => $this->plugin_slug,
                'homepage' => isset($metadata['homepage']) ? $metadata['homepage'] : "https://github.com/{$this->username}/{$this->repository}",
                'description' => isset($metadata['description']) ? $metadata['description'] : '',
                'author' => isset($metadata['author']) ? $metadata['author'] : 'makr-code',
                'author_profile' => isset($metadata['author_uri']) ? $metadata['author_uri'] : "https://github.com/{$this->username}",
                'requires' => isset($metadata['requires']) ? $metadata['requires'] : '5.8',
                'tested' => isset($metadata['tested']) ? $metadata['tested'] : '6.4',
                'requires_php' => isset($metadata['requires_php']) ? $metadata['requires_php'] : '7.4',
                'download_url' => $download_url,
                'last_updated' => isset($metadata['last_updated']) ? $metadata['last_updated'] : gmdate('c'),
                'changelog' => isset($metadata['changelog']) ? $metadata['changelog'] : '',
            );

            set_transient($cache_key, $remote_version, $this->cache_duration);

            return $remote_version;
        }
        
        if (!$release) {
            return false;
        }
        
        $release_version = $this->extract_version_from_tag($release->tag_name);
        $resolved_version = $this->resolve_remote_version(
            isset($metadata['version']) ? (string) $metadata['version'] : '',
            $release_version
        );

        $remote_version = (object) array(
            'version' => $resolved_version,
            'name' => isset($metadata['name']) ? $metadata['name'] : $this->plugin_slug,
            'slug' => $this->plugin_slug,
            'homepage' => isset($metadata['homepage']) ? $metadata['homepage'] : "https://github.com/{$this->username}/{$this->repository}",
            'description' => isset($metadata['description']) ? $metadata['description'] : '',
            'author' => isset($metadata['author']) ? $metadata['author'] : 'makr-code',
            'author_profile' => isset($metadata['author_uri']) ? $metadata['author_uri'] : "https://github.com/{$this->username}",
            'requires' => isset($metadata['requires']) ? $metadata['requires'] : '5.8',
            'tested' => isset($metadata['tested']) ? $metadata['tested'] : '6.4',
            'requires_php' => isset($metadata['requires_php']) ? $metadata['requires_php'] : '7.4',
            'download_url' => $this->get_download_url($release),
            'last_updated' => $release->published_at,
            'changelog' => isset($release->body) ? $release->body : '',
        );
        
        // Cache the result
        set_transient($cache_key, $remote_version, $this->cache_duration);
        
        return $remote_version;
    }
    
    /**
     * Fetch plugin metadata from GitHub repository
     * 
     * @return array|false Plugin metadata or false on failure
     */
    private function fetch_plugin_metadata() {
        $paths = array();
        $branches = array_values(array_unique(array_filter(array(
            $this->repository_branch,
            'main',
            'develop',
            'master',
        ))));

        if (!empty($this->repository_plugin_path)) {
            $paths[] = $this->repository_plugin_path;
        }

        // Default path for the new dedicated plugin repository.
        $paths[] = '';

        // Backward-compatibility fallbacks during migration.
        $paths[] = 'wordpress-plugins';
        $paths[] = 'wordpress-plugin';

        $paths = array_values(array_unique($paths));

        foreach ($branches as $branch) {
            foreach ($paths as $path) {
                $prefix = empty($path) ? '' : $path . '/';
                $metadata_url = "https://raw.githubusercontent.com/{$this->username}/{$this->repository}/{$branch}/{$prefix}{$this->plugin_slug}/update-info.json";

                $response = wp_safe_remote_get($metadata_url, array(
                    'timeout'             => 10,
                    'redirection'         => 3,
                    'reject_unsafe_urls'  => true,
                    'limit_response_size' => 1024 * 1024,
                    'headers'             => $this->build_request_headers(array(
                        'Accept' => 'application/json',
                    )),
                ));

                if (is_wp_error($response)) {
                    continue;
                }

                $status = wp_remote_retrieve_response_code($response);
                if ($status !== 200) {
                    continue;
                }

                $body = wp_remote_retrieve_body($response);
                $metadata = json_decode($body, true);

                if (is_array($metadata)) {
                    return $metadata;
                }
            }
        }

        return false;
    }
    
    /**
     * Fetch latest release from GitHub API
     * 
     * @return object|false Release information or false on failure
     */
    private function fetch_latest_release() {
        $api_url = "{$this->github_api_url}/repos/{$this->username}/{$this->repository}/releases/latest";
        
        $response = wp_safe_remote_get($api_url, array(
            'timeout'             => 10,
            'redirection'         => 3,
            'reject_unsafe_urls'  => true,
            'limit_response_size' => 2 * 1024 * 1024,
            'headers'             => $this->build_request_headers(array(
                'Accept' => 'application/vnd.github.v3+json',
            )),
        ));
        
        if (is_wp_error($response)) {
            return false;
        }
        
        $body = wp_remote_retrieve_body($response);
        $release = json_decode($body);
        
        return (isset($release->tag_name)) ? $release : false;
    }

    /**
     * Fetch the best matching release for the current plugin.
     *
     * @return object|false Release information or false on failure
     */
    private function fetch_release_for_plugin() {
        $api_url = "{$this->github_api_url}/repos/{$this->username}/{$this->repository}/releases?per_page=30";

        $response = wp_safe_remote_get($api_url, array(
            'timeout'             => 10,
            'redirection'         => 3,
            'reject_unsafe_urls'  => true,
            'limit_response_size' => 2 * 1024 * 1024,
            'headers'             => $this->build_request_headers(array(
                'Accept' => 'application/vnd.github.v3+json',
            )),
        ));

        if (is_wp_error($response)) {
            return $this->fetch_latest_release();
        }

        $body = wp_remote_retrieve_body($response);
        $releases = json_decode($body);

        if (!is_array($releases)) {
            return $this->fetch_latest_release();
        }

        foreach ($releases as $release) {
            if (!isset($release->tag_name) || !empty($release->draft)) {
                continue;
            }

            if ($this->release_has_plugin_asset($release) || $this->tag_matches_plugin($release->tag_name)) {
                return $release;
            }
        }

        return $this->fetch_latest_release();
    }

    /**
     * Check whether a release has a zip asset for this plugin.
     *
     * @param object $release Release object
     * @return bool
     */
    private function release_has_plugin_asset($release) {
        if (!isset($release->assets) || !is_array($release->assets)) {
            return false;
        }

        $expected = strtolower($this->plugin_slug . '.zip');

        foreach ($release->assets as $asset) {
            if (!isset($asset->name)) {
                continue;
            }

            if (strtolower($asset->name) === $expected) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a tag appears to belong to this plugin.
     *
     * Supported examples:
     * - themisdb-downloads/v1.2.0
     * - themisdb-downloads-v1.2.0
     *
     * @param string $tag_name Tag name
     * @return bool
     */
    private function tag_matches_plugin($tag_name) {
        $tag = strtolower((string) $tag_name);
        $slug = strtolower($this->plugin_slug);

        return (strpos($tag, $slug . '/v') === 0) ||
               (strpos($tag, $slug . '-v') === 0) ||
               (strpos($tag, $slug . '_v') === 0);
    }

    /**
     * Extract a plugin version from release tag names.
     *
     * @param string $tag_name Tag name
     * @return string Normalized semantic version if possible
     */
    private function extract_version_from_tag($tag_name) {
        $tag = (string) $tag_name;

        $prefix_patterns = array(
            '/^' . preg_quote($this->plugin_slug, '/') . '\/v/i',
            '/^' . preg_quote($this->plugin_slug, '/') . '-v/i',
            '/^' . preg_quote($this->plugin_slug, '/') . '_v/i',
            '/^v/i',
        );

        foreach ($prefix_patterns as $pattern) {
            $normalized = preg_replace($pattern, '', $tag);
            if ($normalized !== $tag) {
                return $normalized;
            }
        }

        return $tag;
    }
    
    /**
     * Get download URL for the plugin
     * 
     * @param object $release Release information
     * @return string Download URL
     */
    private function get_download_url($release) {
        // Look for plugin-specific asset
        if (isset($release->assets) && is_array($release->assets)) {
            $exact_asset_name = $this->plugin_slug . '.zip';

            foreach ($release->assets as $asset) {
                if (isset($asset->name) && isset($asset->browser_download_url) &&
                    strtolower($asset->name) === strtolower($exact_asset_name)) {
                    return $asset->browser_download_url;
                }
            }

            foreach ($release->assets as $asset) {
                if (strpos($asset->name, $this->plugin_slug) !== false && 
                    (strpos($asset->name, '.zip') !== false)) {
                    return $asset->browser_download_url;
                }
            }
        }
        
        // Fallback to zipball URL
        return "https://github.com/{$this->username}/{$this->repository}/releases/download/{$release->tag_name}/{$this->plugin_slug}.zip";
    }

    /**
     * Normalize version strings for stable version_compare checks.
     *
     * @param string $version
     * @return string
     */
    private function normalize_version($version) {
        $normalized = ltrim(trim((string) $version), 'vV');

        return $normalized === '' ? '0.0.0' : $normalized;
    }

    /**
     * Resolve remote version from metadata and release tag.
     *
     * If both differ, prefer the release tag version so update metadata and
     * downloadable package always refer to the same artifact.
     *
     * @param string $metadata_version
     * @param string $release_version
     * @return string
     */
    private function resolve_remote_version($metadata_version, $release_version) {
        $metadata_normalized = $this->normalize_version($metadata_version);
        $release_normalized = $this->normalize_version($release_version);

        if ($metadata_normalized === '0.0.0') {
            return $release_normalized;
        }

        if ($metadata_normalized === $release_normalized) {
            return $metadata_normalized;
        }

        return $release_normalized;
    }
    
    /**
     * Clear update cache when WordPress forces an update check
     * This is triggered when users click "Check Again" on the Updates page
     */
    public function maybe_clear_cache() {
        global $pagenow;
        
        // Clear cache when on update-core.php page and update check is triggered
        if ($pagenow === 'update-core.php' && 
            isset($_GET['force-check']) && 
            $_GET['force-check'] == '1' &&
            current_user_can('update_plugins') &&
            check_admin_referer('update-core')) {
            
            $cache_key = 'themisdb_update_' . $this->plugin_slug;
            delete_transient($cache_key);
        }
    }

    /**
     * Build GitHub request headers with optional token support.
     *
     * @param array $headers Initial headers
     * @return array
     */
    private function build_request_headers($headers = array()) {
        $defaults = array(
            'User-Agent' => 'ThemisDB-Plugin-Updater/' . $this->plugin_slug,
        );

        $token = apply_filters('themisdb_plugin_updater_github_token', '', $this->plugin_slug);
        if (empty($token) && defined('THEMISDB_GITHUB_TOKEN')) {
            $token = THEMISDB_GITHUB_TOKEN;
        }

        if (!empty($token)) {
            $defaults['Authorization'] = 'Bearer ' . trim((string) $token);
        }

        return array_merge($defaults, $headers);
    }

    /**
     * Build default release URL from slug/version when API is unavailable.
     *
     * @param string $version Version from update-info.json
     * @return string
     */
    private function build_download_url_from_version($version) {
        $version = ltrim((string) $version, 'v');
        $tag = $this->plugin_slug . '/v' . $version;

        return "https://github.com/{$this->username}/{$this->repository}/releases/download/{$tag}/{$this->plugin_slug}.zip";
    }

    /**
     * Fetch update info from the official releases.themisdb.org manifest.
     *
     * The ThemisDB CI uploads update-manifest.json to releases.themisdb.org
     * after every release. This is the primary update source; GitHub is a fallback.
     *
     * @return object|false Normalized version object or false if unavailable
     */
    private function fetch_themisdb_org_manifest() {
        $manifest_url = apply_filters(
            'themisdb_update_manifest_url',
            'https://releases.themisdb.org/update-manifest.json'
        );

        $response = wp_safe_remote_get($manifest_url, array(
            'timeout'             => 8,
            'redirection'         => 3,
            'reject_unsafe_urls'  => true,
            'limit_response_size' => 1024 * 1024,
            'sslverify'           => true,
            'headers'             => array(
                'Accept'     => 'application/json',
                'User-Agent' => 'ThemisDB-Plugin-Updater/' . $this->plugin_slug,
            ),
        ));

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }

        $manifest = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($manifest) || empty($manifest['plugins'][ $this->plugin_slug ])) {
            return false;
        }

        $info = $manifest['plugins'][ $this->plugin_slug ];

        // Build normalized version object (same shape as GitHub path)
        return (object) array(
            'version'        => $info['version'],
            'name'           => isset($info['name']) ? $info['name'] : $this->plugin_slug,
            'slug'           => $this->plugin_slug,
            'homepage'       => 'https://themisdb.org',
            'description'    => isset($info['description']) ? $info['description'] : '',
            'author'         => 'makr-code',
            'author_profile' => 'https://themisdb.org',
            'requires'       => $info['requires']     ?? '5.0',
            'tested'         => $info['tested']       ?? '6.4',
            'requires_php'   => $info['requires_php'] ?? '7.4',
            'download_url'   => $info['download_url'],
            'last_updated'   => $manifest['release_date'] ?? gmdate('c'),
            'changelog'      => isset($info['changelog_url'])
                                    ? '<a href="' . esc_url($info['changelog_url']) . '">View Changelog</a>'
                                    : '',
        );
    }
}

}

