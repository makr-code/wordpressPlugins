<?php
/**
 * Title: Tabs Section – Capability Overview
 * Slug: themisdb-v3/tabs-section
 * Categories: themisdb-v3, themisdb-v3-landing
 * Keywords: tabs, features, showcase, capabilities
 * Block Types: core/group
 * Post Types: wp_template, page
 * Viewport Width: 1280
 * Description: Native Tab-Blocks für die Kernfähigkeiten von ThemisDB.
 */
$get_page_link = static function ( $path, $class, $label ) {
	$page = get_page_by_path( $path, OBJECT, get_post_types( array( 'public' => true ) ) );
	if ( ! $page ) {
		return '';
	}

	return sprintf(
		'<a href="%1$s" class="%2$s">%3$s</a>',
		esc_url( get_permalink( $page ) ),
		esc_attr( $class ),
		esc_html( $label )
	);
};

$multi_model_link = $get_page_link( 'features/multi-model', 'tv3-feature-tabs__cta tv3-feature-tabs__cta--blue', 'Mehr über Multi-Model →' );
$ai_integration_link = $get_page_link( 'features/ai-integration', 'tv3-feature-tabs__cta tv3-feature-tabs__cta--navy', 'KI-Integration ansehen →' );
$benchmarks_link = $get_page_link( 'benchmarks', 'tv3-feature-tabs__cta tv3-feature-tabs__cta--green', 'Benchmark-Methode ansehen →' );
$docker_link = $get_page_link( 'docker', 'tv3-feature-tabs__cta tv3-feature-tabs__cta--cyan', 'Deployment-Dokumentation →' );
?>
<!-- wp:group {"className":"tv3-tabs-section","layout":{"type":"constrained","contentSize":"1200px"}} -->
<div class="wp-block-group tv3-tabs-section">
	<!-- wp:paragraph {"align":"center","className":"tv3-tabs-section__badge-wrap"} -->
	<p class="has-text-align-center tv3-tabs-section__badge-wrap"><span class="tv3-tabs-section__badge">Funktionen</span></p>
	<!-- /wp:paragraph -->

	<!-- wp:heading {"level":2,"className":"tv3-tabs-section__title"} -->
	<h2 class="wp-block-heading tv3-tabs-section__title">Zentrale Fähigkeiten im Überblick</h2>
	<!-- /wp:heading -->

	<!-- wp:paragraph {"className":"tv3-tabs-section__lead"} -->
	<p class="tv3-tabs-section__lead">Datenmodelle, KI-Integration, Leistungsmessung und Betrieb in einer konsistenten Oberfläche.</p>
	<!-- /wp:paragraph -->

	<!-- wp:tabs {"anchor":"tv3-features-tabs","className":"tv3-feature-tabs"} -->
	<div id="tv3-features-tabs" class="wp-block-tabs tv3-feature-tabs">
		<!-- wp:tab-list {"className":"tv3-feature-tabs__nav","ariaLabel":"ThemisDB-Funktionen"} -->
		<div role="tablist" aria-label="ThemisDB-Funktionen" class="wp-block-tab-list tv3-feature-tabs__nav">
			<button>Multi-Model</button>
			<button>KI</button>
			<button>Leistung</button>
			<button>Betrieb</button>
		</div>
		<!-- /wp:tab-list -->

		<!-- wp:tab-panels -->
		<div class="wp-block-tab-panels">
			<!-- wp:tab-panel {"label":"Multi-Model","className":"tv3-feature-tabs__panel"} -->
			<div class="wp-block-tab-panel tv3-feature-tabs__panel">
				<!-- wp:group {"className":"tv3-feature-tabs__layout","layout":{"type":"default"}} -->
				<div class="wp-block-group tv3-feature-tabs__layout">
					<!-- wp:group {"layout":{"type":"constrained"}} -->
					<div class="wp-block-group">
						<!-- wp:heading {"level":3,"className":"tv3-feature-tabs__h3"} -->
						<h3 class="wp-block-heading tv3-feature-tabs__h3">Mehrere Datenformen gemeinsam verwenden</h3>
						<!-- /wp:heading -->
						<!-- wp:paragraph {"className":"tv3-feature-tabs__text"} -->
						<p class="tv3-feature-tabs__text">Relationale Daten, Dokumente, Graphbeziehungen und Zeitreihen werden über gemeinsame APIs, Abfragen und Betriebsmodelle zusammengeführt.</p>
						<!-- /wp:paragraph -->
						<!-- wp:list {"className":"tv3-feature-tabs__list"} -->
						<ul class="tv3-feature-tabs__list"><li>Relational</li><li>Dokument</li><li>Graph</li><li>Zeitreihe</li></ul>
						<!-- /wp:list -->
						<?php echo $multi_model_link; ?>
					</div>
					<!-- /wp:group -->
					<!-- wp:code {"className":"tv3-feature-tabs__codebox"} -->
					<pre class="wp-block-code tv3-feature-tabs__codebox"><code>SELECT u.name, d.preferences, a.last_active
FROM users u
JOIN user_documents d ON d.user_id = u.id
JOIN activity a ON a.user_id = u.id
WHERE u.active = true;</code></pre>
					<!-- /wp:code -->
				</div>
				<!-- /wp:group -->
			</div>
			<!-- /wp:tab-panel -->

			<!-- wp:tab-panel {"label":"KI","className":"tv3-feature-tabs__panel"} -->
			<div class="wp-block-tab-panel tv3-feature-tabs__panel">
				<!-- wp:group {"className":"tv3-feature-tabs__layout","layout":{"type":"default"}} -->
				<div class="wp-block-group tv3-feature-tabs__layout">
					<!-- wp:group {"layout":{"type":"constrained"}} -->
					<div class="wp-block-group">
						<!-- wp:heading {"level":3,"className":"tv3-feature-tabs__h3"} -->
						<h3 class="wp-block-heading tv3-feature-tabs__h3">Vektor- und KI-Pfade explizit integrieren</h3>
						<!-- /wp:heading -->
						<!-- wp:list {"className":"tv3-feature-tabs__list"} -->
						<ul class="tv3-feature-tabs__list"><li>Versionierte Embedding-Pipelines</li><li>Semantische Suche mit klaren Parametern</li><li>Streaming über dokumentierte Schnittstellen</li><li>Sicherheits- und Datenherkunftskontrollen</li></ul>
						<!-- /wp:list -->
						<?php echo $ai_integration_link; ?>
					</div>
					<!-- /wp:group -->
					<!-- wp:code {"className":"tv3-feature-tabs__codebox"} -->
					<pre class="wp-block-code tv3-feature-tabs__codebox"><code>POST /search
{
  "type": "vector",
  "collection": "documents",
  "embedding": [...],
  "limit": 10
}</code></pre>
					<!-- /wp:code -->
				</div>
				<!-- /wp:group -->
			</div>
			<!-- /wp:tab-panel -->

			<!-- wp:tab-panel {"label":"Leistung","className":"tv3-feature-tabs__panel"} -->
			<div class="wp-block-tab-panel tv3-feature-tabs__panel">
				<!-- wp:group {"className":"tv3-feature-tabs__layout","layout":{"type":"default"}} -->
				<div class="wp-block-group tv3-feature-tabs__layout">
					<!-- wp:group {"layout":{"type":"constrained"}} -->
					<div class="wp-block-group">
						<!-- wp:heading {"level":3,"className":"tv3-feature-tabs__h3"} -->
						<h3 class="wp-block-heading tv3-feature-tabs__h3">Leistung reproduzierbar vergleichen</h3>
						<!-- /wp:heading -->
						<!-- wp:paragraph {"className":"tv3-feature-tabs__text"} -->
						<p class="tv3-feature-tabs__text">Vergleiche werden nur mit gleicher Hardware, Datensatz, Warm-up, Recall-Ziel und Protokollversion veröffentlicht. Prozentwerte ohne Methodik erscheinen hier nicht.</p>
						<!-- /wp:paragraph -->
						<!-- wp:list {"className":"tv3-feature-tabs__list"} -->
						<ul class="tv3-feature-tabs__list"><li>Versionierte Workloads</li><li>Dokumentierte Umgebung</li><li>Nachvollziehbare Rohdaten</li><li>Vergleichbarer Recall und Fehlerstatus</li></ul>
						<!-- /wp:list -->
						<?php echo $benchmarks_link; ?>
					</div>
					<!-- /wp:group -->
					<!-- wp:group {"className":"tv3-feature-tabs__benchmark-box","layout":{"type":"constrained"}} -->
					<div class="wp-block-group tv3-feature-tabs__benchmark-box">
						<!-- wp:heading {"level":4,"className":"tv3-feature-tabs__benchmark-title"} -->
						<h4 class="wp-block-heading tv3-feature-tabs__benchmark-title">Publikationsgate</h4>
						<!-- /wp:heading -->
						<!-- wp:list -->
						<ul><li>Protokoll vollständig</li><li>Vergleichsbedingungen identisch</li><li>Rohartefakte verfügbar</li><li>Qualitätschecks grün</li></ul>
						<!-- /wp:list -->
					</div>
					<!-- /wp:group -->
				</div>
				<!-- /wp:group -->
			</div>
			<!-- /wp:tab-panel -->

			<!-- wp:tab-panel {"label":"Betrieb","className":"tv3-feature-tabs__panel"} -->
			<div class="wp-block-tab-panel tv3-feature-tabs__panel">
				<!-- wp:group {"className":"tv3-feature-tabs__layout","layout":{"type":"default"}} -->
				<div class="wp-block-group tv3-feature-tabs__layout">
					<!-- wp:group {"layout":{"type":"constrained"}} -->
					<div class="wp-block-group">
						<!-- wp:heading {"level":3,"className":"tv3-feature-tabs__h3"} -->
						<h3 class="wp-block-heading tv3-feature-tabs__h3">Deployment an die Zielumgebung koppeln</h3>
						<!-- /wp:heading -->
						<!-- wp:list {"className":"tv3-feature-tabs__list"} -->
						<ul class="tv3-feature-tabs__list"><li>Container und Binärpakete</li><li>Konfigurations- und Secret-Management</li><li>Health, Metriken und strukturierte Logs</li><li>Backup-, Recovery- und Updatepfade</li></ul>
						<!-- /wp:list -->
						<?php echo $docker_link; ?>
					</div>
					<!-- /wp:group -->
					<!-- wp:code {"className":"tv3-feature-tabs__codebox"} -->
					<pre class="wp-block-code tv3-feature-tabs__codebox"><code>services:
  themisdb:
    image: &lt;versioniertes-image&gt;
    ports:
      - "5432:5432"
    environment:
      THEMISDB_PASSWORD: ${THEMISDB_PASSWORD}</code></pre>
					<!-- /wp:code -->
				</div>
				<!-- /wp:group -->
			</div>
			<!-- /wp:tab-panel -->
		</div>
		<!-- /wp:tab-panels -->
	</div>
	<!-- /wp:tabs -->
</div>
<!-- /wp:group -->
