<?php
/*
╔═════════════════════════════════════════════════════════════════════╗
║ ThemisDB - Hybrid Database System                                   ║
╠═════════════════════════════════════════════════════════════════════╣
  File:            class-media-handler.php                            ║
  Version:         0.0.2                                              ║
  Last Modified:   2026-03-09 04:08:18                                ║
  Author:          makr-code                                            ║
╠═════════════════════════════════════════════════════════════════════╣
  Quality Metrics:                                                    ║
    • Maturity Level:  🟢 PRODUCTION-READY                             ║
    • Quality Score:   100.0/100                                      ║
    • Total Lines:     248                                            ║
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
 * Media Handler
 * 
 * Handles downloading images and adding them to WordPress media library
 * with proper attribution
 */

if (!defined('ABSPATH')) {
    exit;
}

class ThemisDB_Gallery_Media_Handler {
    const IMPORT_RESULT_TTL = 600;
    const MAX_IMAGE_BYTES = 26214400;

    /**
     * Store provider-returned image data for a short-lived, single-user import.
     */
    public static function register_import_result($image_data) {
        if (!is_array($image_data) || !self::is_allowed_provider_url($image_data)) {
            return false;
        }

        $token = wp_generate_password(32, false, false);
        $key = 'themisdb_gallery_import_' . hash('sha256', $token);
        $record = array(
            'user_id' => (int) get_current_user_id(),
            'image_data' => $image_data,
        );
        if (!set_transient($key, $record, self::IMPORT_RESULT_TTL)) {
            return false;
        }

        $image_data['result_id'] = $token;
        return $image_data;
    }

    private static function consume_import_result($token) {
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9]{32}$/D', $token)) {
            return new WP_Error('invalid_import_token', __('Ungültiger Bildverweis', 'themisdb-gallery'));
        }

        $key = 'themisdb_gallery_import_' . hash('sha256', $token);
        $record = get_transient($key);
        if (!is_array($record) || (int) ($record['user_id'] ?? 0) !== (int) get_current_user_id() ||
            empty($record['image_data']) || !self::is_allowed_provider_url($record['image_data'])) {
            return new WP_Error('invalid_import_token', __('Bildverweis abgelaufen oder ungültig', 'themisdb-gallery'));
        }
        delete_transient($key);

        return $record['image_data'];
    }

    private static function is_allowed_provider_url($image_data) {
        if (empty($image_data['source']) || empty($image_data['url'])) {
            return false;
        }
        $scheme = strtolower((string) wp_parse_url((string) $image_data['url'], PHP_URL_SCHEME));
        $host = strtolower((string) wp_parse_url((string) $image_data['url'], PHP_URL_HOST));
        if ('https' !== $scheme || '' === $host) {
            return false;
        }

        $allowed_hosts = array(
            'Unsplash' => array('images.unsplash.com'),
            'Pexels' => array('images.pexels.com'),
            'Pixabay' => array('cdn.pixabay.com', 'pixabay.com'),
            'OpenAI DALL-E' => array('openai.com', 'oaistatic.com'),
        );
        $source = (string) $image_data['source'];
        if (!isset($allowed_hosts[$source])) {
            return false;
        }
        foreach ($allowed_hosts[$source] as $allowed_host) {
            if ($host === $allowed_host) {
                return true;
            }
        }

        return 'OpenAI DALL-E' === $source &&
            preg_match('/(^|\.)blob\.core\.windows\.net$/', $host);
    }
    
    /**
     * Download and import image to WordPress media library
     * 
     * @param array $image_data Image data from API
     * @param int $post_id Optional post ID to attach image to
     * @return int|WP_Error Attachment ID or error
     */
    public static function import_image($image_data, $post_id = 0) {
        if (empty($image_data['url'])) {
            return new WP_Error('invalid_image', __('Ungültige Bilddaten', 'themisdb-gallery'));
        }

        if (!self::is_allowed_provider_url($image_data)) {
            return new WP_Error('invalid_provider', __('Bildanbieter ist nicht erlaubt', 'themisdb-gallery'));
        }

        // Validate URL and block private/local addresses (defense in depth).
        $url = $image_data['url'];
        if (!wp_http_validate_url($url)) {
            return new WP_Error('invalid_url', __('Ungültige oder nicht erlaubte Bild-URL', 'themisdb-gallery'));
        }
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return new WP_Error('invalid_url', __('Bild-URL enthält keinen Host', 'themisdb-gallery'));
        }
        // Resolve hostname to IP and block private ranges not caught by wp_http_validate_url.
        $ip = gethostbyname($host);
        if (
            $ip === $host ||
            filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
        ) {
            return new WP_Error('ssrf_blocked', __('Bild-URL zeigt auf einen nicht erlaubten Adressbereich', 'themisdb-gallery'));
        }

        $temp_file = wp_tempnam('themisdb-gallery-image');
        $response = wp_safe_remote_get($url, array(
            'timeout'             => 45,
            'redirection'         => 3,
            'reject_unsafe_urls'  => true,
            'limit_response_size' => self::MAX_IMAGE_BYTES,
            'stream'              => true,
            'filename'            => $temp_file,
        ));
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            @unlink($temp_file);
            return is_wp_error($response)
                ? $response
                : new WP_Error('image_download_failed', __('Bild konnte nicht geladen werden', 'themisdb-gallery'));
        }
        $size = is_file($temp_file) ? (int) filesize($temp_file) : 0;
        $image_info = $size > 0 ? @getimagesize($temp_file) : false;
        $mime_types = array(
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
        );
        $mime = is_array($image_info) ? (string) ($image_info['mime'] ?? '') : '';
        if ($size <= 0 || $size > self::MAX_IMAGE_BYTES || !isset($mime_types[$mime])) {
            @unlink($temp_file);
            return new WP_Error('invalid_image_file', __('Bild ist zu groß oder kein unterstütztes Rasterbild', 'themisdb-gallery'));
        }
        
        // Prepare file array
        $file_array = array(
            'name' => self::generate_filename($image_data, $mime_types[$mime]),
            'tmp_name' => $temp_file,
        );
        
        // Import to media library
        $attachment_id = media_handle_sideload($file_array, $post_id);
        
        // Clean up temp file
        if (file_exists($temp_file)) {
            @unlink($temp_file);
        }
        
        if (is_wp_error($attachment_id)) {
            return $attachment_id;
        }
        
        // Add attribution metadata
        self::add_attribution_metadata($attachment_id, $image_data);
        
        return $attachment_id;
    }
    
    /**
     * Generate filename for downloaded image
     * 
     * @param array $image_data Image data
     * @return string Filename
     */
    private static function generate_filename($image_data, $validated_extension = '') {
        $title = !empty($image_data['title']) ? $image_data['title'] : 'image';
        $source = !empty($image_data['source']) ? $image_data['source'] : 'external';
        
        // Sanitize title
        $title = sanitize_title($title);
        $title = substr($title, 0, 50); // Limit length
        
        // Get file extension from URL
        $extension = $validated_extension;
        if ('' === $extension) {
            $extension = pathinfo(parse_url($image_data['url'], PHP_URL_PATH), PATHINFO_EXTENSION);
        }
        if (!in_array(strtolower($extension), array('jpg', 'jpeg', 'png', 'gif', 'webp'), true)) {
            $extension = 'jpg';
        }
        
        return sprintf('%s-%s-%s.%s', $title, strtolower($source), wp_generate_password(12, false, false), strtolower($extension));
    }
    
    /**
     * Add attribution metadata to attachment
     * 
     * @param int $attachment_id Attachment ID
     * @param array $image_data Image data
     */
    private static function add_attribution_metadata($attachment_id, $image_data) {
        // Store original image data
        update_post_meta($attachment_id, '_themisdb_gallery_source', $image_data['source'] ?? '');
        update_post_meta($attachment_id, '_themisdb_gallery_source_url', $image_data['source_url'] ?? '');
        update_post_meta($attachment_id, '_themisdb_gallery_author', $image_data['author'] ?? '');
        update_post_meta($attachment_id, '_themisdb_gallery_author_url', $image_data['author_url'] ?? '');
        update_post_meta($attachment_id, '_themisdb_gallery_license', $image_data['license'] ?? '');
        update_post_meta($attachment_id, '_themisdb_gallery_license_url', $image_data['license_url'] ?? '');
        
        // Update attachment title and alt text
        $title = !empty($image_data['title']) ? $image_data['title'] : 'Image';
        wp_update_post(array(
            'ID' => $attachment_id,
            'post_title' => $title,
        ));
        
        update_post_meta($attachment_id, '_wp_attachment_image_alt', $title);
        
        // Update caption with attribution if auto-attribution is enabled
        if (get_option('themisdb_gallery_auto_attribution') === 'yes') {
            $caption = self::generate_attribution_text($image_data);
            wp_update_post(array(
                'ID' => $attachment_id,
                'post_excerpt' => $caption,
            ));
        }
    }
    
    /**
     * Generate attribution text for image
     * 
     * @param array $image_data Image data
     * @return string Attribution text
     */
    public static function generate_attribution_text($image_data) {
        $parts = array();
        
        // Photo by [Author]
        if (!empty($image_data['author'])) {
            if (!empty($image_data['author_url'])) {
                $parts[] = sprintf(
                    'Foto von <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                    esc_url($image_data['author_url']),
                    esc_html($image_data['author'])
                );
            } else {
                $parts[] = 'Foto von ' . esc_html($image_data['author']);
            }
        }
        
        // on [Source]
        if (!empty($image_data['source'])) {
            if (!empty($image_data['source_url'])) {
                $parts[] = sprintf(
                    'auf <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                    esc_url($image_data['source_url']),
                    esc_html($image_data['source'])
                );
            } else {
                $parts[] = 'auf ' . esc_html($image_data['source']);
            }
        }
        
        // License
        if (!empty($image_data['license'])) {
            if (!empty($image_data['license_url'])) {
                $parts[] = sprintf(
                    '(<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>)',
                    esc_url($image_data['license_url']),
                    esc_html($image_data['license'])
                );
            } else {
                $parts[] = '(' . esc_html($image_data['license']) . ')';
            }
        }
        
        return implode(' ', $parts);
    }
    
    /**
     * Get attribution HTML for attachment
     * 
     * @param int $attachment_id Attachment ID
     * @return string Attribution HTML
     */
    public static function get_attribution_html($attachment_id) {
        $image_data = array(
            'author' => get_post_meta($attachment_id, '_themisdb_gallery_author', true),
            'author_url' => get_post_meta($attachment_id, '_themisdb_gallery_author_url', true),
            'source' => get_post_meta($attachment_id, '_themisdb_gallery_source', true),
            'source_url' => get_post_meta($attachment_id, '_themisdb_gallery_source_url', true),
            'license' => get_post_meta($attachment_id, '_themisdb_gallery_license', true),
            'license_url' => get_post_meta($attachment_id, '_themisdb_gallery_license_url', true),
        );
        
        // Check if this image has attribution data
        if (empty($image_data['author']) && empty($image_data['source'])) {
            return '';
        }
        
        return self::generate_attribution_text($image_data);
    }
    
    /**
     * AJAX handler to import image
     */
    public static function ajax_import_image() {
        check_ajax_referer('themisdb_gallery_admin_nonce', 'nonce');
        
        if (!current_user_can('upload_files')) {
            wp_send_json_error(array('message' => __('Keine Berechtigung zum Hochladen von Dateien', 'themisdb-gallery')));
        }
        
        $result_id = isset($_POST['result_id']) && is_string($_POST['result_id'])
            ? sanitize_text_field(wp_unslash($_POST['result_id']))
            : '';
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if ($post_id > 0 && !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(array('message' => __('Keine Berechtigung fuer diesen Beitrag', 'themisdb-gallery')), 403);
        }

        $image_data = self::consume_import_result($result_id);
        if (is_wp_error($image_data)) {
            wp_send_json_error(array('message' => $image_data->get_error_message()), 400);
        }
        
        $attachment_id = self::import_image($image_data, $post_id);
        
        if (is_wp_error($attachment_id)) {
            wp_send_json_error(array('message' => $attachment_id->get_error_message()));
        }
        
        $attachment_url = wp_get_attachment_url($attachment_id);
        $attachment_thumb = wp_get_attachment_image_url($attachment_id, 'thumbnail');
        
        wp_send_json_success(array(
            'attachment_id' => $attachment_id,
            'url' => $attachment_url,
            'thumb' => $attachment_thumb,
            'attribution' => self::get_attribution_html($attachment_id),
        ));
    }
}

// Register AJAX handlers
add_action('wp_ajax_themisdb_gallery_import_image', array('ThemisDB_Gallery_Media_Handler', 'ajax_import_image'));

