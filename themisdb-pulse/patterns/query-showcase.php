<?php
/**
 * Title: Query Showcase – Code-Demos
 * Slug: themisdb-v3/query-showcase
 * Categories: themisdb-v3, themisdb-v3-landing
 * Keywords: query, sql, json, python, tabs, demo
 * Block Types: core/group
 * Post Types: wp_template, page
 * Viewport Width: 1280
 * Description: Versionierbare Query-Beispiele mit nativen WordPress-Tab- und Code-Blöcken.
 */
?>
<!-- wp:group {"className":"tv3-showcase-section","layout":{"type":"constrained","contentSize":"1200px"}} -->
<div class="wp-block-group tv3-showcase-section">
	<!-- wp:paragraph {"align":"center","className":"tv3-showcase-section__badge-wrap"} -->
	<p class="has-text-align-center tv3-showcase-section__badge-wrap"><span class="tv3-showcase-section__badge">Query-Schnittstellen</span></p>
	<!-- /wp:paragraph -->

	<!-- wp:heading {"level":2,"className":"tv3-showcase-section__title"} -->
	<h2 class="wp-block-heading tv3-showcase-section__title">Ein Datenmodell, passende Schnittstellen</h2>
	<!-- /wp:heading -->

	<!-- wp:paragraph {"className":"tv3-showcase-section__lead"} -->
	<p class="tv3-showcase-section__lead">Beispiele für SQL, HTTP und Python. Vor produktiver Nutzung immer gegen die Version der eingesetzten Installation prüfen.</p>
	<!-- /wp:paragraph -->

	<!-- wp:tabs {"anchor":"tv3-showcase-tabs","className":"tv3-showcase-tabs"} -->
	<div id="tv3-showcase-tabs" class="wp-block-tabs tv3-showcase-tabs">
		<!-- wp:tab-list {"className":"tv3-showcase-tabs__nav","ariaLabel":"Query-Beispiele"} -->
		<div role="tablist" aria-label="Query-Beispiele" class="wp-block-tab-list tv3-showcase-tabs__nav">
			<button>SQL</button>
			<button>HTTP</button>
			<button>Python</button>
		</div>
		<!-- /wp:tab-list -->

		<!-- wp:tab-panels -->
		<div class="wp-block-tab-panels">
			<!-- wp:tab-panel {"label":"SQL","className":"tv3-showcase-tabs__panel"} -->
			<div class="wp-block-tab-panel tv3-showcase-tabs__panel">
				<!-- wp:paragraph {"className":"tv3-showcase-tabs__panel-label"} -->
				<p class="tv3-showcase-tabs__panel-label">SQL</p>
				<!-- /wp:paragraph -->
				<!-- wp:code {"className":"tv3-showcase-tabs__code"} -->
				<pre class="wp-block-code tv3-showcase-tabs__code"><code>SELECT u.id, u.name
FROM users AS u
WHERE u.active = true
ORDER BY u.created_at DESC
LIMIT 10;</code></pre>
				<!-- /wp:code -->
			</div>
			<!-- /wp:tab-panel -->

			<!-- wp:tab-panel {"label":"HTTP","className":"tv3-showcase-tabs__panel"} -->
			<div class="wp-block-tab-panel tv3-showcase-tabs__panel">
				<!-- wp:paragraph {"className":"tv3-showcase-tabs__panel-label"} -->
				<p class="tv3-showcase-tabs__panel-label">HTTP</p>
				<!-- /wp:paragraph -->
				<!-- wp:code {"className":"tv3-showcase-tabs__code"} -->
				<pre class="wp-block-code tv3-showcase-tabs__code"><code>POST /query
Content-Type: application/json
Authorization: Bearer &lt;token&gt;

{
  "query": "SELECT * FROM users LIMIT 10",
  "parameters": []
}</code></pre>
				<!-- /wp:code -->
			</div>
			<!-- /wp:tab-panel -->

			<!-- wp:tab-panel {"label":"Python","className":"tv3-showcase-tabs__panel"} -->
			<div class="wp-block-tab-panel tv3-showcase-tabs__panel">
				<!-- wp:paragraph {"className":"tv3-showcase-tabs__panel-label"} -->
				<p class="tv3-showcase-tabs__panel-label">Python</p>
				<!-- /wp:paragraph -->
				<!-- wp:code {"className":"tv3-showcase-tabs__code"} -->
				<pre class="wp-block-code tv3-showcase-tabs__code"><code>import themisdb

client = themisdb.connect("themisdb://localhost:5432/app")
rows = client.query(
    "SELECT id, name FROM users WHERE active = ? LIMIT ?",
    [True, 10],
)

for row in rows:
    print(row)</code></pre>
				<!-- /wp:code -->
			</div>
			<!-- /wp:tab-panel -->
		</div>
		<!-- /wp:tab-panels -->
	</div>
	<!-- /wp:tabs -->
</div>
<!-- /wp:group -->
