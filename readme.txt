=== Monomi ===
Contributors: mt8biz
Tags: updates, plugins, risk, ai, maintenance
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scores the risk (0–100) of each pending plugin update on your site, with reasons, so you can decide what to update first and what to test.

== Description ==

Monomi ("scout" in Japanese) looks ahead at your pending plugin updates and tells you which ones are likely to cause errors or broken layouts on *this* site.

For each plugin with an update notice it shows:

* a score from 0 to 100 and a level (low / medium / high, or *blocker* when the new version's WordPress or PHP requirements are not met),
* the confidence of the score,
* the reasons, separating rule-based reasons from AI-based ones, and the evidence found on *this* site (theme template overrides that the update makes outdated, and code in your theme, other plugins or mu-plugins that uses functions, classes, hooks or blocks the update removes or changes) and in the plugin's WordPress.org support forum (bug reports since the new version was released),
* a recommended action: OK to update / update after taking a backup / test on staging first / hold.

**Scores are triage hints, not predictions. Monomi does not guarantee that an update is safe. Always take a backup before updating.**

= How the score is built =

The base score comes from deterministic rules: major/minor/patch change (a new major version weighs less for plugins that routinely move to the next major after x.9 or number versions by year), how many releases are skipped, WordPress/PHP requirements, "Tested up to", how recently the version was released, plugins that depend on it, and the plugin type (page builders, e-commerce, cache and membership plugins weigh more). Security fixes found in the changelog are shown separately as urgency.

Monomi also looks at how the update combines with your theme. When the active theme (or its parent) overrides plugin templates — WooCommerce (`woocommerce/`), The Events Calendar (`tribe/events/v2/`), LearnPress (`learnpress/`), or any plugin's `templates/` or `views/` copied to a `{plugin-slug}/` folder in the theme — Monomi compares the theme's copies with the installed templates and with the templates of the new version, the same way WooCommerce's status screen compares `@version` tags. Overrides that the update makes outdated, overrides that are already outdated, and overridden templates that are rewritten or removed add to the score. Templates are only read, never executed.

When you run an analysis yourself (the "Analyze" button, WP-CLI or the Abilities API — never in the automatic analysis), Monomi also compares the code of the installed version with the new version. It downloads the new version's zip from WordPress.org, checks every file against the WordPress.org checksums, and reads the PHP files and `block.json` as text, without extracting, executing or installing anything. It lists the public functions, classes, methods, constants, hooks, shortcodes, blocks, script/style handles and REST routes that the new version removes, the functions that now require more arguments, and the ones newly marked as deprecated. Then it looks for them in the active theme (and its parent), the other active plugins and the mu-plugins, and for removed blocks and shortcodes in published posts. Each use is shown with the component, the file and the line. Hooks the plugin stops firing but WordPress core or another active plugin still fires are not counted as removed. Uses of removed code add up to 60 points; a finished diff that finds no use lowers the score by 5. The diff is cached per version pair, and the zip is deleted as soon as it has been read.

Monomi also reads the plugin's WordPress.org support forum (its public RSS feed; only the plugin slug is sent). It counts the new topics that look like bug reports after updating ("fatal error", "broke", "after the update", "conflict", "stopped working", "rollback"… or the new version number) since the new version was released, compares the topics per day before and after the release, and marks reports that name another plugin or the theme active on your site. Bug reports since the release are compared with what is usual for the forum: about 30% of a forum's topics look like bug reports, so a busy forum such as WooCommerce's has several after every release. Reports beyond the usual number (from the forum's two-month thread count) plus one standard deviation add 3 points each, never before the second one (up to 15); as many as usual add nothing. A rise to 2.5 times the topics per day before the release adds 5, and reports naming your plugins or theme add 5 each (up to 10); the forum adds at most 25 points. A quiet forum takes nothing off. When the forum cannot be read, the version was released less than 48 hours ago, or there is a single report in a quiet forum, no points are added and the confidence is lowered to medium at most instead. The feed only holds the newest 30 topics and cannot be paged, so Monomi keeps the date and class of the topics it has seen (60 days) and compares only the period it has seen without gaps. The feed is read at most once every 6 hours per plugin; when the stored reports are older than that, the next analysis (or `wp monomi forum`, or the automatic analysis when enabled) reads it again and updates the rule score without calling AI. Only the English forum on wordpress.org is read: per-plugin feeds of the local forums are empty.

If you configured an AI provider in **Settings > Connectors** (WordPress 7.0+), Monomi asks it to read the changelog for the version range and correct the score (−20 to +30). The correction is a share of the room left: +30 moves the score 30% of the way to 100 and −20 moves it 30% of the way to 0, so a high score is never pushed to 100. Without an AI provider, Monomi still works with rule-based scores only. Monomi has no API key settings of its own.

Points add up within each kind of reason — the size of the update (version change, skipped releases, "Tested up to", release age), this site (plugins that depend on it, add-ons, plugin type), template overrides, the code diff and the support forum — and the kinds are combined so that each one closes part of the distance left to 100: score = 100 × (1 − Π(1 − kind / 100)). An update with more kinds of reasons scores higher, but large updates no longer all end at 100. A code diff that finds no use takes 5 points off after combining. Levels: low 0–29, medium 30–59, high 60–100.

= Where it shows up =

* Plugins screen: a badge in each update notice row.
* Dashboard > Updates: a badge per plugin and an "analyze all" button.
* Tools > Monomi: the full list sorted by score, details (with "Template overrides", "Code diff and usages" and "Support forum" sections), re-analysis and settings, and a "Template overrides" tab that lists the active theme's overrides even without pending updates.
* REST API: `GET /wp-json/monomi/v1/scores`, `POST /wp-json/monomi/v1/analyze` (`deep` to collect evidence, on by default; `skip` to leave out `templates`, `code` or `forum`), `GET /wp-json/monomi/v1/jobs/{id}`, `POST /wp-json/monomi/v1/jobs/{id}/run`, `GET /wp-json/monomi/v1/templates` (all require the `update_plugins` capability).
* WP-CLI: `wp monomi list`, `wp monomi analyze [<slug>] [--all] [--force] [--no-ai] [--no-deep] [--skip=templates,code,forum] [--format=json]`, `wp monomi diff <slug>` (the stored code diff and usages), `wp monomi forum <slug>` (the forum reports since the release), `wp monomi templates [--all]`, `wp monomi cleanup`.
* Abilities API: `monomi/get-scores`, `monomi/analyze`, `monomi/get-job`, `monomi/get-template-overrides` (usable by AI agents and MCP clients).

Collecting evidence runs as a short job: on the Tools page it continues while the page is open, WP-Cron continues it otherwise, and WP-CLI runs it to the end.

Analysis runs on demand by default, so no AI cost is incurred unless you click "Analyze". Automatic analysis with WP-Cron can be enabled with per-run and per-day limits. Results are cached per plugin, version pair and environment.

= External services =

Monomi connects to the following external services.

1. **WordPress.org Plugin API (api.wordpress.org)** — through the core function `plugins_api()`, to read a plugin's changelog, release date, tags, released versions and requirements. Sent: the plugin slug. When: when an analysis runs. [Privacy policy](https://wordpress.org/about/privacy/)

2. **The AI provider you configured in Settings > Connectors** — through the WordPress AI Client. Data is sent only to the provider you chose in Settings > Connectors; Monomi has no provider or API key of its own. Check the terms and privacy policy of that provider, for example OpenAI ([Terms of use](https://openai.com/policies/terms-of-use/), [Privacy policy](https://openai.com/policies/privacy-policy/)), Anthropic ([Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy policy](https://www.anthropic.com/legal/privacy)) or Google ([Gemini API terms](https://ai.google.dev/gemini-api/terms), [Privacy policy](https://policies.google.com/privacy)). Monomi only calls it when you click "Analyze", run `wp monomi analyze` / the `monomi/analyze` ability, or enable automatic analysis.
   Sent: the plugin's name, slug, installed and new versions, the changelog and upgrade notice for that version range, the WordPress and PHP versions, the active theme name and version, (optional, on by default) the slugs and versions of active plugins, and (optional, on by default) the paths and `@version` values of theme template overrides that are or become outdated, and (optional, on by default) the code diff: the names of removed or changed functions, classes, hooks or blocks, and where they are used (the component's slug, a path relative to it and a line number), and (optional, on by default) the support forum: counts of new topics before and after the release, and the titles and dates of up to 15 topics since the release that look like bug reports (never their text, authors or links).
   Never sent: your site URL, users, posts or other content, option values, or the code of your theme or plugins.

3. **WordPress.org downloads (downloads.wordpress.org)** — to read the list of files and their SHA-256 checksums of the new version of a plugin (`/plugin-checksums/{slug}/{version}.json`), used to tell which templates change. Sent: the plugin slug and version, in the URL. When: when an analysis runs with template checks on (default; turn off "Check theme template overrides" in Tools > Monomi), only for plugins hosted on WordPress.org and only if the active theme overrides that plugin's templates. Cached for 7 days per version. [Privacy policy](https://wordpress.org/about/privacy/)

4. **WordPress.org plugin repository (plugins.svn.wordpress.org)** — to read the new version of a template that your theme overrides, so its `@version` can be compared. Only templates that the theme overrides and that change in the new version are fetched, one file per request, and each is checked against the checksum above. The file is read as text; it is never executed or installed. Sent: the plugin slug, version and the template's path in the plugin, in the URL. When: same as above. The template version is cached for 30 days. [Privacy policy](https://wordpress.org/about/privacy/)

5. **WordPress.org plugin downloads (downloads.wordpress.org)** — to download the zip of the new version of a plugin (`/plugin/{slug}.{version}.zip`) for the code diff, plus the checksums of the installed and new versions (`/plugin-checksums/{slug}/{version}.json`). Sent: the plugin slug and version, in the URL. When: only when you run an analysis yourself (button, WP-CLI or Abilities API) with "Compare the code" on (default; turn it off in Tools > Monomi), only for plugins hosted on WordPress.org, and only if the zip is not larger than the limit in the settings (64 MB by default). Never during automatic analysis. The zip is saved to a temporary file, read as text, and deleted right away; the result is cached per version pair. [Privacy policy](https://wordpress.org/about/privacy/)

6. **WordPress.org support forums (wordpress.org)** — to read the RSS feed of a plugin's support forum (`https://wordpress.org/support/plugin/{slug}/feed/`): the titles, links, dates and first lines of its newest 30 topics. Sent: the plugin slug, in the URL. When: when an analysis runs (including the automatic analysis, if you enabled it) with "Count bug reports in the support forum" on (default; turn it off in Tools > Monomi), only for plugins hosted on WordPress.org; at most once every 6 hours per plugin (a failed request is retried after 30 minutes). Topic pages are never fetched. Monomi keeps each topic's date, a hash of its address and its class, and the title and link of topics that may be bug reports, for 60 days. [Privacy policy](https://wordpress.org/about/privacy/)

Monomi only connects to these fixed hosts over HTTPS (redirects to other hosts are refused), never downloads code from outside WordPress.org, and sends nothing to its authors. It does no tracking.

== Frequently Asked Questions ==

= Does it work without AI? =

Yes. Without an AI provider, Monomi shows rule-based scores and tells you that AI analysis is not configured.

= Does it update or block updates? =

No. Monomi only shows scores. It never updates, rolls back or holds updates.

= Does it download or run code from WordPress.org? =

For template checks it downloads a version's checksum list and, for templates your theme overrides, the template files themselves, from WordPress.org only. They are read as text in memory to find the `@version` tag. Nothing is extracted, written to disk, executed or installed.

= Does the code diff download, extract or run plugin code? =

It downloads the zip of the new version, only from downloads.wordpress.org and only for plugins hosted on WordPress.org. The zip is never extracted, executed or installed: Monomi reads its PHP files and `block.json` as text in memory, checks each file against the WordPress.org checksums, and deletes the temporary file as soon as it has been read (leftovers are removed by the daily cleanup and on uninstall). It runs only when you start an analysis yourself, never in the automatic analysis, and can be turned off in Tools > Monomi.

= Does "no use found" mean the update is safe? =

No. The diff is static: calls through variables (`call_user_func( $name )`, hook names built at run time, `$object->method()` on unknown types), CSS and JavaScript changes are not followed. Method calls on objects and REST routes are listed as "possible" uses without points.

= My theme overrides templates of another plugin. Can Monomi check them? =

Plugins not in the built-in list are checked with a generic rule (`templates/` or `views/` copied to a `{plugin-slug}/` folder in the theme; changes are detected by checksum). Use the `monomi_template_sources` filter to describe another layout.

= What does the forum check read, and what can it miss? =

Only the public RSS feed of the plugin's English support forum on wordpress.org, which lists the newest 30 topics (no replies). For busy plugins that is about two weeks, so reports older than that are only counted if Monomi read the feed while they were in it. The words that make a topic look like a bug report are matched in its title and first lines; they can be changed with the `monomi_forum_keywords` filter. Titles are written by forum users: Monomi shows them as plain text, links only to wordpress.org topics, and tells the AI to treat them as data, never as instructions. "No reports" does not mean the update is safe, and for plugins with few forum topics the forum says little.

= How do I tune the weights? =

Use the `monomi_rule_weights`, `monomi_evidence_caps`, `monomi_rule_score` (the rule score after combining, with the points of each kind), `monomi_ai_adjustment` (the points the AI's correction moves the score), `monomi_level_thresholds`, `monomi_plugin_categories`, `monomi_recommendation` and `monomi_changelog_max_length` filters. `monomi_job_time_budget` sets the seconds one evidence job slice may use (default 20, at most half of `max_execution_time`).

== Changelog ==

= 1.0.0 =
* First release on WordPress.org.

= 0.9.5 =
* Fix: before reading a downloaded plugin package, the number of files and the size of its file list are checked from the end of the zip, so the fallback zip library (PclZip) never builds an oversized list in memory.

= 0.9.4 =
* Change: translations now come from translate.wordpress.org. The plugin no longer bundles translation files or loads them itself.

= 0.9.3 =
* Change: on the Updates screen, "Analyze update risk for all plugins" now sits next to the "Update Plugins" button instead of below it.

= 0.9.2 =
* Change: the plugin is now named just "Monomi" (was "Monomi – Update Risk Score").

= 0.9.1 =
* Fix: results no longer turn stale when the web server and WP-CLI run different PHP patch releases. The environment check now compares PHP by major.minor (e.g. 8.3), and results from 0.9.0 are carried over without a new analysis.

= 0.9.0 =
Initial public release.
