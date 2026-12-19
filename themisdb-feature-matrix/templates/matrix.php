<?php
/*
╔═════════════════════════════════════════════════════════════════════╗
║ ThemisDB - Hybrid Database System                                   ║
╠═════════════════════════════════════════════════════════════════════╣
  File:            matrix.php                                         ║
  Version:         0.0.2                                              ║
  Last Modified:   2026-03-09 04:08:18                                ║
  Author:          makr-code                                            ║
╠═════════════════════════════════════════════════════════════════════╣
  Quality Metrics:                                                    ║
    • Maturity Level:  🟢 PRODUCTION-READY                             ║
    • Quality Score:   100.0/100                                      ║
    • Total Lines:     168                                            ║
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
 * Feature Matrix Template
 * 
 * This template displays the feature comparison matrix with interactive features
 */

if (!defined('ABSPATH')) {
    exit;
}

// Get style class
$style_class = 'themisdb-feature-wrapper';
if (isset($atts['style'])) {
    $style_class .= ' style-' . esc_attr($atts['style']);
}

// Determine if features should be shown
$show_filters = !empty($atts['filterable']);
$enable_csv = get_option('themisdb_fm_enable_csv_export', 'yes') === 'yes';
?>

<div class="<?php echo esc_attr($style_class); ?>" data-category="<?php echo esc_attr($atts['category']); ?>" data-style="<?php echo esc_attr($atts['style']); ?>">
    
    <!-- Header Section -->
    <div class="themisdb-section themisdb-feature-header">
        <h2><?php esc_html_e('Eine Datenplattform, mehrere Denkmodelle', 'themisdb-feature-matrix'); ?></h2>
        <p class="themisdb-description">
            <?php esc_html_e('Erkunde, welche Fähigkeiten in einer integrierten Plattform zusammenarbeiten – und wo spezialisierte Datenbanken jeweils ihre Stärke haben.', 'themisdb-feature-matrix'); ?>
        </p>
    </div>

    <section class="themisdb-section fm-webgpu-panel" data-fm-webgpu-panel hidden aria-labelledby="fm-webgpu-title">
        <div class="fm-webgpu-heading">
            <div>
                <p class="fm-webgpu-kicker"><?php esc_html_e('Interaktive Capability-Landschaft', 'themisdb-feature-matrix'); ?></p>
                <h3 id="fm-webgpu-title"><?php esc_html_e('Fähigkeiten als System verstehen', 'themisdb-feature-matrix'); ?></h3>
                <p><?php esc_html_e('Wähle eine Datenbank und entdecke, wie ihre Fähigkeiten über das Datenmodell verteilt sind. Punktgröße und Leuchtstärke zeigen den Reifegrad.', 'themisdb-feature-matrix'); ?></p>
            </div>
            <div class="fm-webgpu-summary" id="fm-webgpu-summary" aria-live="polite"></div>
        </div>
        <div class="fm-webgpu-database-controls" data-fm-webgpu-controls role="group" aria-label="<?php esc_attr_e('Datenbank für die Landschaft auswählen', 'themisdb-feature-matrix'); ?>"></div>
        <div class="fm-webgpu-stage">
            <canvas
                id="fm-webgpu-canvas"
                class="fm-webgpu-canvas"
                role="application"
                tabindex="0"
                aria-label="<?php esc_attr_e('Interaktive Fähigkeitslandschaft. Mit den Pfeiltasten Fähigkeiten auswählen und mit Enter öffnen.', 'themisdb-feature-matrix'); ?>"
                aria-describedby="fm-webgpu-description fm-webgpu-insight"
            ></canvas>
            <p id="fm-webgpu-description" class="screen-reader-text">
                <?php esc_html_e('Die visuelle Landschaft zeigt jede Funktion als interaktiven Punkt. Die vollständige und barrierefreie Vergleichstabelle folgt direkt darunter.', 'themisdb-feature-matrix'); ?>
            </p>
            <div id="fm-webgpu-insight" class="fm-webgpu-insight" aria-live="polite">
                <strong><?php esc_html_e('Punkt auswählen', 'themisdb-feature-matrix'); ?></strong>
                <span><?php esc_html_e('Klicke eine Fähigkeit, um Reifegrad und Beschreibung zu sehen.', 'themisdb-feature-matrix'); ?></span>
            </div>
        </div>
        <p class="fm-webgpu-status" data-fm-webgpu-status role="status" aria-live="polite"></p>
        <a class="fm-webgpu-table-link" href="#fm-matrix-table"><?php esc_html_e('Zur vollständigen Vergleichstabelle', 'themisdb-feature-matrix'); ?></a>
    </section>

    <?php if ($show_filters): ?>
    <!-- Category Filter Buttons -->
    <div class="themisdb-section themisdb-category-filters" role="toolbar" aria-label="<?php esc_attr_e('Category Filters', 'themisdb-feature-matrix'); ?>">
        <button type="button" class="category-filter-btn <?php echo ($atts['category'] === 'all') ? 'active' : ''; ?>" data-category="all" aria-pressed="<?php echo ($atts['category'] === 'all') ? 'true' : 'false'; ?>">
            <?php esc_html_e('Alle Fähigkeiten', 'themisdb-feature-matrix'); ?>
        </button>
        <button type="button" class="category-filter-btn <?php echo ($atts['category'] === 'data_models') ? 'active' : ''; ?>" data-category="data_models" aria-pressed="<?php echo ($atts['category'] === 'data_models') ? 'true' : 'false'; ?>">
            <?php esc_html_e('Datenmodelle', 'themisdb-feature-matrix'); ?>
        </button>
        <button type="button" class="category-filter-btn <?php echo ($atts['category'] === 'ai_ml') ? 'active' : ''; ?>" data-category="ai_ml" aria-pressed="<?php echo ($atts['category'] === 'ai_ml') ? 'true' : 'false'; ?>">
            <?php _e('AI/ML ⭐', 'themisdb-feature-matrix'); ?>
        </button>
        <button type="button" class="category-filter-btn <?php echo ($atts['category'] === 'performance') ? 'active' : ''; ?>" data-category="performance" aria-pressed="<?php echo ($atts['category'] === 'performance') ? 'true' : 'false'; ?>">
            <?php esc_html_e('Leistung', 'themisdb-feature-matrix'); ?>
        </button>
        <button type="button" class="category-filter-btn <?php echo ($atts['category'] === 'compatibility') ? 'active' : ''; ?>" data-category="compatibility" aria-pressed="<?php echo ($atts['category'] === 'compatibility') ? 'true' : 'false'; ?>">
            <?php esc_html_e('Kompatibilität', 'themisdb-feature-matrix'); ?>
        </button>
        <button type="button" class="category-filter-btn <?php echo ($atts['category'] === 'licensing') ? 'active' : ''; ?>" data-category="licensing" aria-pressed="<?php echo ($atts['category'] === 'licensing') ? 'true' : 'false'; ?>">
            <?php esc_html_e('Lizenzierung', 'themisdb-feature-matrix'); ?>
        </button>
    </div>
    <?php endif; ?>

    <!-- Compact control row -->
    <div class="themisdb-section themisdb-filters">
        <?php if (!$show_filters): ?>
        <div class="themisdb-filter-group">
            <label for="fm-category-filter">
                <strong><?php esc_html_e('Fähigkeitsbereich:', 'themisdb-feature-matrix'); ?></strong>
            </label>
            <select id="fm-category-filter" class="themisdb-select" aria-label="<?php esc_attr_e('Select Category', 'themisdb-feature-matrix'); ?>">
                <option value="all" <?php selected($atts['category'], 'all'); ?>><?php esc_html_e('Alle Fähigkeiten', 'themisdb-feature-matrix'); ?></option>
                <option value="data_models" <?php selected($atts['category'], 'data_models'); ?>><?php esc_html_e('Datenmodelle', 'themisdb-feature-matrix'); ?></option>
                <option value="ai_ml" <?php selected($atts['category'], 'ai_ml'); ?>><?php _e('AI/ML ⭐', 'themisdb-feature-matrix'); ?></option>
                <option value="performance" <?php selected($atts['category'], 'performance'); ?>><?php esc_html_e('Leistung', 'themisdb-feature-matrix'); ?></option>
                <option value="compatibility" <?php selected($atts['category'], 'compatibility'); ?>><?php esc_html_e('Kompatibilität', 'themisdb-feature-matrix'); ?></option>
                <option value="licensing" <?php selected($atts['category'], 'licensing'); ?>><?php esc_html_e('Lizenzierung', 'themisdb-feature-matrix'); ?></option>
            </select>
        </div>
        <?php endif; ?>

        <button id="fm-refresh-data" class="themisdb-btn-secondary" aria-label="<?php esc_attr_e('Refresh Data', 'themisdb-feature-matrix'); ?>">
            <span class="dashicons dashicons-update" aria-hidden="true"></span>
            <?php esc_html_e('Landschaft aktualisieren', 'themisdb-feature-matrix'); ?>
        </button>
        <p id="fm-results-count" class="themisdb-results-count" role="status" aria-live="polite"></p>
    </div>

    <!-- Feature Matrix Table -->
    <div class="themisdb-section themisdb-matrix-section">
        <div id="fm-loading" class="themisdb-loading" hidden role="status" aria-live="polite">
            <div class="themisdb-spinner" aria-hidden="true"></div>
            <p class="loading-text"><?php esc_html_e('Fähigkeitsdaten werden vorbereitet …', 'themisdb-feature-matrix'); ?></p>
        </div>
        
        <div id="fm-matrix-table" class="themisdb-matrix-table" role="region" aria-label="<?php esc_attr_e('Feature Comparison Matrix', 'themisdb-feature-matrix'); ?>">
            <!-- Table will be populated by JavaScript -->
        </div>
    </div>

    <!-- Feature Legend -->
    <div class="themisdb-section themisdb-legend">
        <h3><?php esc_html_e('Reifegrad lesen', 'themisdb-feature-matrix'); ?></h3>
        <div class="themisdb-legend-items">
            <div class="themisdb-legend-item">
                <span class="themisdb-status-badge status-full" aria-label="<?php esc_attr_e('Nativ verfügbar', 'themisdb-feature-matrix'); ?>">
                    <span class="status-icon status-full">✓</span>
                </span>
                <span><?php esc_html_e('Nativ – ohne Zusatzarchitektur direkt einsetzbar', 'themisdb-feature-matrix'); ?></span>
            </div>
            <div class="themisdb-legend-item">
                <span class="themisdb-status-badge status-limited" aria-label="<?php esc_attr_e('Eingeschränkt verfügbar', 'themisdb-feature-matrix'); ?>">
                    <span class="status-icon status-limited">◐</span>
                </span>
                <span><?php esc_html_e('Eingeschränkt – Erweiterungen, Sonderkonfiguration oder klare Grenzen', 'themisdb-feature-matrix'); ?></span>
            </div>
            <div class="themisdb-legend-item">
                <span class="themisdb-status-badge status-no" aria-label="<?php esc_attr_e('Nicht verfügbar', 'themisdb-feature-matrix'); ?>">
                    <span class="status-icon status-no">✗</span>
                </span>
                <span><?php esc_html_e('Nicht verfügbar – keine produktive Kernfunktion im betrachteten System', 'themisdb-feature-matrix'); ?></span>
            </div>
        </div>
    </div>

    <?php if ($enable_csv): ?>
    <!-- Export Section -->
    <div class="themisdb-section themisdb-export">
        <button id="fm-export-csv" class="themisdb-btn-secondary fm-export-csv" aria-label="<?php esc_attr_e('Export as CSV', 'themisdb-feature-matrix'); ?>">
            <span class="dashicons dashicons-download" aria-hidden="true"></span>
            <?php _e('Export CSV', 'themisdb-feature-matrix'); ?>
        </button>
        <button id="fm-print" class="themisdb-btn-secondary" aria-label="<?php esc_attr_e('Print', 'themisdb-feature-matrix'); ?>">
            <span class="dashicons dashicons-printer" aria-hidden="true"></span>
            <?php _e('Print', 'themisdb-feature-matrix'); ?>
        </button>
    </div>
    <?php endif; ?>

    <!-- Footer -->
    <div class="themisdb-section themisdb-footer">
        <p class="themisdb-disclaimer">
            <small><?php esc_html_e('Die Angaben folgen der verfügbaren Produktkonfiguration. Prüfe Versions-, Lizenz- und Betriebsabhängigkeiten vor einer Entscheidung.', 'themisdb-feature-matrix'); ?></small>
        </p>
        <p class="themisdb-branding">
            <small>
                <?php printf(
                    __('Powered by %s - The Multi-Model Database with AI/ML Integration', 'themisdb-feature-matrix'),
                    '<a href="https://github.com/makr-code/wordpressPlugins" target="_blank" rel="noopener noreferrer">ThemisDB</a>'
                ); ?>
            </small>
        </p>
    </div>
</div>

