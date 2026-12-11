=== WakaLang ===
Contributors: noricku, wakalab
Tags: multilingual, translation, hreflang, language-switcher, i18n
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.9.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keep visitors in their language. Lightweight URL-prefix language routing, hreflang, and a language switcher for WordPress.

== Description ==

WakaLang is a lightweight multilingual plugin for WordPress sites that publish manually translated content. It keeps the current language stable through clean URL prefixes such as `/en/about/` and `/ja/about/`, then helps you connect translated posts, terms, menus, navigation blocks, SEO metadata, and `hreflang` output.

The free plugin is complete for manual multilingual publishing and makes no external network calls.

**Free features**

* Register the languages your site offers (code, locale, names, URL prefix, default).
* URL-prefix routing: every page is reachable under each language prefix (`/en/…`, `/ja/…`), with the prefix as the single source of truth for the active language.
* A language switcher with automatic header/footer placement, an editor block, the `[wakalang_switcher]` shortcode, and the `wakalang_language_switcher()` template function — with optional flags rendered as Unicode emoji (no external requests).
* `hreflang` alternate links in `<head>` for singular posts and pages, the front page, taxonomy term archives, and other language-scoped archives (including paginated pages), with an optional `x-default`. If `x_default_url` is left empty, WakaLang derives it from the current page's default-language URL.
* Internal links, menu links, the site/home link, and block-theme (FSE) navigation keep the current language's URL prefix. On WordPress 6.9+, Navigation Link and Navigation Submenu blocks can bind their URLs to the viewed page's translation in the current language (support follows core's bindings table).
* Link posts, pages, and taxonomy terms into translation groups from a post or term editor, and create draft translations. A read-only `wakalang` REST field on posts and terms exposes the same translation graph (language, group, and members) to headless front ends; the separate WakaLang WPGraphQL adapter adds matching term fields plus hreflang `alternates` and `xDefaultUrl` in GraphQL.
* Archive, search, RSS/Atom feeds, and the core `wp-sitemap.xml` are scoped to the current language.
* Translate taxonomy terms (category, tag, custom taxonomy) with per-language name and slug.
* Manage a per-translation SEO title and meta description, handed to WordPress core and to Yoast / Rank Math (their own meta is never touched).
* Translate the site title, tagline, date/time display format, week start day, logo, and site icon per language.
* Optionally show a small "this page is also available in English" bar to visitors whose browser language differs from the page — the visitor's own browser decides (JavaScript), so automatic redirects are never used and page caching keeps working. Off by default.
* Every page's `<html lang>` and, for a right-to-left language, `dir="rtl"` are guaranteed directly from the language registry — independent of whether a language pack is installed.
* Review translation coverage, maintenance checks, FAQ, troubleshooting, support routes, and system information inside wp-admin.

**Privacy**

WakaLang does not call any external service, does not track visitors, and stores no personal data. It runs entirely on your own site.

**Third Party Services**

WakaLang Free does not connect to any third-party service, CDN, telemetry endpoint, license server, or translation API. It serves its assets from your WordPress site and performs language routing locally.

**Optional add-on**

A separate paid add-on is planned for AI-assisted, Markdown-safe translation using an administrator-provided API key, glossary, translation memory, and differential translation. The free plugin contains none of that add-on code and works fully without it.

**Try it first**

Use the Live Preview button on this plugin page to try a bilingual (Japanese/English) demo of WakaLang in WordPress Playground — no install required.

**Getting started**

After activation, open **WakaLang → Languages**, add your languages, set the default language, open **WakaLang → Settings** to choose switcher placement, then use the WakaLang editor panel to assign languages and link translated versions. The full user manual is inside **WakaLang → Guide**.

== Installation ==

1. In WordPress, go to **Plugins → Add New**, search for **WakaLang**, install it, and activate it.
2. To install from a ZIP, go to **Plugins → Add New → Upload Plugin**, upload the WakaLang ZIP, install it, and activate it.
3. Go to **WakaLang → Languages** to register your languages and set a default.
4. Go to **WakaLang → Settings** and choose a header or footer language switcher position, or add the block/shortcode where you want it manually.
5. Open **WakaLang → Guide** for setup steps, usage notes, FAQ, troubleshooting, support routes, and system information.

== Frequently Asked Questions ==

= After installing, what should I do first? =

Add your languages under **WakaLang → Languages**, set the default language, choose switcher placement under **WakaLang → Settings**, then assign languages and translation groups in the post or page editor.

= What should I do if settings are not reflected? =

Flush rewrite rules from **WakaLang → Tools**, clear page/object/CDN caches, and confirm you are viewing a URL with the expected language prefix.

= My translations lost their language after moving the site. What happened? =

Language assignments and translation groups are stored in a WakaLang database table, so a WordPress export (WXR) does not carry them. Move the content first, then use **WakaLang → Tools → Import and export translation relationships** on the old site to download the relationships and on the new site to import them. Objects are matched by post type and slug (never by ID), a preview reports what would happen before anything is written, and rows that cannot be matched are listed with a reason.

= Why is my theme or plugin interface text still in English? =

WakaLang translates your content, URLs, and the site's core "face" fields (site title, tagline, date/time display, logo, and site icon). It does not scan or translate the gettext strings built into themes and plugins (button labels, widget titles, form messages). Install a WordPress language pack for each language under **Settings → General** to translate those automatically. For strings without an official translation, hand-edit them with a dedicated string-translation plugin such as Loco Translate — a complementary tool that WakaLang never installs or changes for you. WakaLang and Loco Translate share the work rather than duplicating it.

= Can I use WakaLang with my theme or cache plugin? =

Yes in normal setups. If root browser-language detection is enabled, exclude the bare site root (`/`) from full-page caching, host cache, and CDN cache, or turn that detection off in **WakaLang → Settings**. Prefixed URLs such as `/en/` and `/ja/` remain safe to cache normally because the URL prefix is the language source of truth. Clear caches after changing URL, menu, or switcher settings.

= What is the difference between Free and Pro? =

WakaLang Free is complete for manual multilingual publishing. WakaLang Pro is a separate add-on for licensed AI-assisted translation workflows and is not bundled in the free WordPress.org plugin.

= Where can I get support? =

Use the WordPress.org support forum for WakaLang Free. Do not post license keys, API keys, account details, payment information, or refund requests in public forum threads; use the Pro support route shown inside the plugin when applicable.

= Does WakaLang Free send my content anywhere? =

No. WakaLang Free makes no external network calls, does not use a CDN, does not include telemetry, and does not perform license checks.

= Does WakaLang support right-to-left (RTL) languages like Arabic and Hebrew? =

Yes. Every page's `<html>` tag gets a `lang` attribute and, for a right-to-left language, `dir="rtl"`, guaranteed directly from your configured language registry rather than from WordPress's own installed language packs — so it is correct even before you install that language's translation files. This covers WCAG success criteria 3.1.1 (Language of Page) and 3.1.2 (Language of Parts) for the language-of-page/switcher parts of your site. The language switcher also marks each right-to-left language's link with `dir="rtl"`.

= What does WakaLang intentionally not do? =

To stay lightweight, WakaLang does not include a visual front-end translation editor, a full theme/plugin string-scanning panel, media/attachment translation, translated or shared slugs, per-language domains or subdomains, WooCommerce or page-builder specific integrations, translation-agency workflows, multisite language networks, or a visitor-facing machine-translation widget. The URL prefix stays the source of truth for the current language, WordPress slugs stay canonical, and no translation credits are sold.

= Is WakaLang actually lightweight? =

The additional database queries, autoload option payload, and TTFB impact WakaLang adds to a front-end page load are measured with a reproducible script and published at https://github.com/my-biz-dev/wakalang/blob/main/docs/benchmarks/frontend-performance.md — run it yourself against the project's local verification stack to confirm the numbers. For hosting recommendations (a persistent object cache, page-cache interaction) see https://github.com/my-biz-dev/wakalang/blob/main/docs/performance.md.

== Screenshots ==

1. Language registry with setup guidance and controls for editing, enabling, and ordering languages.
2. Sectioned language switcher settings for display, style, placement, and the admin-bar menu.
3. Post editor translation panel for assigning a language and linking translated versions.
4. Front-end flag-and-name language switcher output on a prefixed page.
5. Language Switcher block options for labels, flags, style, and current-language visibility.

== Source Code ==

WakaLang ships as readable PHP; the only compiled asset is the block editor script.

* `assets/blocks/language-switcher/build/index.js` is the compiled Language Switcher block editor script. Its human-readable source ships in this plugin under `assets/blocks/language-switcher/src/` (`index.js`, `edit.js`, `block.json`).

To rebuild it, install Node.js, run `npm install`, then `npm run build:blocks` (which runs `@wordpress/scripts`). No other plugin code is minified or generated by a build tool.

The flag images in `assets/flags/4x3/` are from flag-icons 7.8.0 by Panayiotis Lipiridis (https://github.com/lipis/flag-icons), MIT License, copied unmodified. Source and license: `assets/flags/LICENSE.txt`. They are used only when the switcher's flag style is set to images.

== Upgrade Notice ==

= 0.9.0 =
Highlights: safer WPML migration (WakaLang waits until WPML is deactivated, and imports WPML admin texts and per-language Contact Form 7 forms); every language's Rank Math sitemap index in robots.txt; an optional 301 redirect for untranslated URLs. See the Changelog.

= 0.8.0 =
Highlights: Add zh-hans and zh-hant language presets so sites migrating from WPML can keep their /zh-hans/; Add wp wakalang migrate-strings wpml to import WPML's per-language site title.

= 0.7.0 =
Highlights: Bind Navigation Link and Navigation Submenu URLs to the viewed page's translation on WordPress 6.9+; Expose the translation graph for taxonomy terms; Add a language connection argument in the WPGraphQL adapter: posts / pages / contentNodes. Plus 11 more; see the Changelog.

= 0.6.0 =
Maintenance and test-coverage release. No action needed: language routing, translation links and your existing settings are unchanged.

= 0.4.0 =
Adds site-to-site export and import of translation relationships, so language assignments and translation groups survive a WordPress (WXR) content move. Nothing changes until you use the new Tools section.

= 0.3.2 =
Adds an opt-in notice on 404 pages linking to an existing translation of the requested path. Off by default; nothing changes until you enable it.

= 0.3.1 =
Adds a per-block language scope for the Query Loop block and a per-language translation permission model. Existing behaviour is unchanged.

= 0.3.0 =
Adds the declarative content schema for translation drafts. hreflang x-default now derives from the current page's default-language URL when x_default_url is left empty; sites that set x_default_url keep the previous behaviour.

= 0.2.5 =
Maintenance update for the plugin details link.

== Changelog ==

= 0.9.9 =
* With Rank Math, posts that Markdown Renderer for GitHub shows in several languages now really appear in the other languages' sitemaps. The 0.9.8 change had no effect because Rank Math dropped their URLs as external links before WakaLang could give them the language's URL.

= 0.9.8 =
* Posts that show several languages through Markdown Renderer for GitHub can have a post title for each language. On that language's page it is shown as the post heading and used for the social-sharing title (og:title). When it is empty, the post's own title is shown as before.
* Plugins and themes that look a post up from its URL (such as a block that lists selected posts) now get the post of the URL's language. When pages in several languages share a slug, `/zh-hans/menu/appetizers/` used to return the default-language page, so the block showed its title, excerpt and image under the translated link. URLs without a language prefix are unchanged.
* With Rank Math, a post that Markdown Renderer for GitHub shows in several languages is now listed in each of those languages' sitemaps under that language's URL (for example `/en/<slug>/` in `/en/post-sitemap.xml`). Before, only its own language's sitemap listed it, so search engines could find the other language versions only through hreflang links.

= 0.9.7 =
* Category lists, tag clouds and other term lists on the site can show only the current language's terms, each counting only that language's posts (Settings → Content & queries → Also filter category lists and tag clouds). It is off by default, so existing sites look the same until you turn it on. Terms with no language follow the setting for posts with no language. Themes can keep a list showing every language with the new `wakalang_filter_term_queries` filter.
* With the default language served without a prefix and root browser-language detection on, choosing the default language in the switcher no longer bounces back to the previous language on the home page when the click was not seen by the switcher script (a middle click, an ad that catches the click, or no JavaScript). A visit to `/` from another page of the site now shows the default-language home and updates the remembered language; visits from outside the site are still negotiated as before.

= 0.9.6 =
* The language switcher can draw flags with bundled SVG images instead of emoji (Settings → Language switcher → Flag style), so flags look the same on Windows, where browsers show emoji flags as two letters. English can show the United States or United Kingdom flag (Flag for English). A WPML migration that showed flags selects the images and the United Kingdom flag. The images come from flag-icons (MIT) and are served from the plugin, with no external request. The public settings gain the `switcher_flag_style` and `switcher_flag_english` keys; the defaults keep the current look.
* Posts that show several languages through Markdown Renderer for GitHub can have an SEO title and meta description for each language. On a language without its own values, WakaLang no longer shows the default-language description; your SEO plugin's value is used instead.

= 0.9.5 =
* Read WPML switcher slots stored as objects (W23).

= 0.9.4 =
* Keep WPML's language switcher look and language order (W22).

= 0.9.3 =
* Keep unknown query parameters on source fallback redirects (W21).

= 0.9.2 =
* The WPML compatibility layer keeps WPML's "Display on language" setting for blocks: a block saved with `"wpml_language":"en"` (and its inner blocks) shows only on English pages, in post content, synced blocks, block widgets and template parts. Blocks set to all languages, or with no setting, show everywhere; the block editor still shows every block. The WPML cutover preview and the Multilingual Doctor list these blocks.
* The WPML compatibility layer shows the translated menu in each language in navigation menu widgets and navigation blocks, using the menus a WPML migration linked as translations, and keeps WPML's per-widget display language: a widget set to English shows only on English pages. The WPML cutover preview and the Multilingual Doctor list these widgets.

= 0.9.1 =
* Add a WPML compatibility layer. While WPML is inactive, site code written for it keeps working: the `wpml_current_language`, `wpml_default_language`, `wpml_object_id` and `wpml_element_language_code` filters, `icl_object_id()`, `ICL_LANGUAGE_CODE` and the `[wpml_language_selector_widget]` shortcode are answered by WakaLang. Settings → General → WPML compatibility (automatic, on or off; automatic turns it on for sites migrated from WPML). The public settings gain the `wpml_compat` key.
* The WPML cutover preview (`wp wakalang cutover wpml`, Tools) and the Multilingual Doctor list site code that calls the WPML API (Code Snippets, the active theme, mu-plugins, stored options), with the WakaLang replacement and whether it keeps working without WPML.
* Add a "Redirect to a translation with another slug" setting (302 or 301) for language-prefixed default-language URLs that have a published translation. The default stays 302; `wp wakalang migrate wpml --execute` switches it to 301 so search engines move ranking to the translated slug (`--skip-translation-redirect` keeps the current value).

= 0.9.0 =
* Add a "Redirect permanently (301) to the same default-language page" choice to the missing-translation setting. An untranslated language URL that is the exact prefixed path of a published default-language post or page now redirects to that page; the default stays the existing 404.
* `wp wakalang migrate-strings wpml` now also imports WPML admin texts (translated theme and plugin option strings, such as mobile navigation labels) and shows them on each language's pages. The dry run lists every option key it would import.
* List every language's Rank Math sitemap index (for example /en/sitemap_index.xml) in robots.txt, so crawlers reach all languages from robots.txt alone.
* Show each language's own Contact Form 7 form: `[contact-form-7 id="…"]` (numeric id or hash) now resolves to the form linked as that language's translation, so forms migrated from WPML's CF7 Multilingual are shown and submitted per language. Unlinked forms are unchanged.
* Skip orphaned WPML translation rows and revisions in `wp wakalang migrate wpml` instead of linking them, and list the skipped count per reason (`post_not_found`, `revision`) in the dry-run and cutover table output.
* Keep every public URL unchanged when WakaLang is activated while WPML is still active: WakaLang now waits in a migration preparation mode (no rewrite rules, redirects, or link changes) and shows an admin notice with the migration steps until WPML is deactivated. The new provisional `wakalang_migration_prep_mode` filter overrides the detection.

= 0.8.0 =
* Add zh-hans and zh-hant language presets so sites migrating from WPML can keep their /zh-hans/ and /zh-hant/ URLs without typing the code by hand.
* Add `wp wakalang migrate-strings wpml` to import WPML's per-language site title and tagline into the String translations store (preview by default; never overwrites existing values).

= 0.7.0 =
* Bind Navigation Link and Navigation Submenu URLs to the viewed page's translation on WordPress 6.9+, and site strings or current-language labels to List Item text on WordPress 7.1+ (Issue #742). Support follows core's own bindings table, so older versions keep their existing behavior.
* Expose the translation graph for taxonomy terms (Issue #740): a read-only `wakalang` field on core term REST responses with the same keys as the post field, and, in the WPGraphQL adapter, `language` / `translationGroupId` / `translations` on term types with the new `WakaLangTermTranslation` type. Additive only; the new `wakalang_translate_term_url` filter resolves member URLs, and existing post fields are unchanged.
* Add a `language` connection argument in the WPGraphQL adapter (Issue #740): `posts` / `pages` / `contentNodes` and term connections accept `where: { language: "en" }` and return only that language's content, using the same SQL and unassigned-content policy as the language archives.
* Add hreflang `alternates` / `xDefaultUrl` on translatable post and term types and `homeUrl` on `WakaLangLanguage` in the WPGraphQL adapter (Issue #740), derived from the same translation graph and x-default settings as the HTML hreflang output.
* Expose WakaLang's SEO title and meta description to headless front ends (Issue #740): a read-only `wakalang_seo` field (`title`, `description`) on core post REST responses, and `seoTitle` / `seoMetaDescription` on translatable post types in the WPGraphQL adapter.
* Add a qTranslate-XT importer (Issue #739): `wp wakalang migrate qtranslate` splits each post that holds `[:ja]…[:en]…[:]` content into one post per language. The original keeps the default language and its URL, each other language becomes a new linked post with the slug `<slug>-<code>`, and the dry run reports the planned posts and slug collisions. Languages are registered from qTranslate-XT's options, and the original tagged fields are kept in post meta.
* Add a language impact review (Issue #972): disabling, removing or changing the default language first shows how many posts and terms are assigned and what happens to public URLs and the switcher, and changes nothing until you confirm.
* Add safe language presets to the Languages screen (Issue #982) that fill only empty fields and keep your input when validation fails.
* Preview Tools settings imports before applying them (Issue #971), and show item-level changes in the menu sync preview (Issue #974).
* Confirm source changes before clearing stale translations in the coverage report (Issue #988), and filter Multilingual Doctor findings.
* Guide empty states in the Translation Hub, explain language switcher placement and public page checks, and select launch set pages by title.
* Point the canonical URL of a Markdown Renderer for GitHub post that carries several languages at the viewed language (Issue #1053). Its `/en/<slug>/` view advertised itself in hreflang while the canonical from Rank Math, Yoast or WordPress core pointed at the default-language URL. WakaLang now moves that canonical to the current language prefix and prints no extra tag.
* Include same-second source revisions when picking the stale diff baseline, and skip a revision that already matches the live content.
* Skip the term archive swap during GraphQL requests.

= 0.6.26 =
* Add a Bogo import reader and cutover path in Migration tools (Issue #739): reads Bogo locale assignments and translation links, maps them into WakaLang's language and translation model, and supports dry-run preview before cutover.
* Add contextual translation URL bindings for block editor content (Issue #931).
* Bind site identity strings, current language labels, and language direction or site formats to core text blocks (Issues #934, #936, #942).
* Share language switcher and related front-end interactions with the core data store (Issue #940).
* Detect more page-cache plugins and generate edge root negotiation rules in diagnostics (Issue #923).
* Add opt-in public source display for exact untranslated post/page URLs, with a translation notice, source language attributes, noindex and a source canonical (Issue #712). The additive `missing_translation_mode` setting defaults to `not_found`; existing link fallback modes and normal canonical ownership stay unchanged. Virtual source views alone use the documented canonical exception.
* Add opt-in Pro provider batches and Anthropic prompt caching, dated model/cache cost snapshots, atomic discounted budget settlement, and waiting-job controls across UI, WP-CLI and Abilities (Issue #731). The retry-translation-job ability and optional batch provider interface are additive; synchronous extensions and manual single translations keep their existing contract.
* Resolve WPML `term_taxonomy_id` values to `term_id` during import so taxonomy rows map correctly.
* Separate Markdown Renderer for GitHub language-variant rendering from WakaLang translation ownership so each plugin keeps its own URL contract.
* Return each post's own language URL (for example `/en/...`) in the REST `link` and `permalink_template`. They used the request language, so English posts advertised the un-prefixed default-language URL (Issue #921).
* Look up every database row that shares a tag or category slug when resolving an archive, so the URL language's term is not dropped when core only sees the lowest term id (Issue #890).
* Show the URL language's term name, title and description on a tag or category archive when two terms share a slug. The archive heading and SEO meta read the term core picked by slug, so English archives showed the Japanese term.
* Resolve a tag or category archive to the term of the URL's language when two terms share a slug but are not linked as translations. Core picked the lowest term id for every language, so one language's archive was empty and could even show the other language's term name and description.
* Make the current language's locale reach `get_locale()` callers and the default-language pages. With the default language's prefix hidden, pages at the site root no longer report the site locale, and `og:locale` and other locale-dependent SEO output from plugins that call `get_locale()` (such as Rank Math) now follow the URL language.
* Answer 404 for a post requested under another language's URL prefix. An untranslated Japanese post no longer renders at `/en/<slug>/` with an English hreflang and an English switcher link; hreflang, the switcher and internal links now treat a post as served only in its own language (posts with no language assigned are unaffected). Posts that Markdown Renderer for GitHub translates itself keep working under each of their language prefixes, and the new `wakalang_post_served_in_language` filter lets other integrations do the same.
* Stop advertising unpublished translations. A translation that is a draft, scheduled, pending or private no longer appears in hreflang, `x-default`, `og:locale:alternate`, the language switcher, or localized links and menus for visitors; the switcher and links follow `fallback_mode` as if the translation did not exist. The translation reappears as soon as it is published. Logged-in users who can read the draft still see it.
* Read Markdown Renderer for GitHub language variants through the public filter instead of reaching into plugin internals.
* Elevate the translation provider contract (Issue #736, first slice): output-token cap, capabilities, model id, and model list are required methods. Shared request support supplies the defaults, and a provider that cannot list models returns an explicit unsupported error. Recorded HTTP fixtures cover the OpenAI success, 401, 429, disconnect, and missing-usage shapes. Azure OpenAI, the settings model-verify button, and a nightly catalog job stay deferred.

= 0.6.24 =
* Add a public API compatibility policy (Issue #723): `docs/COMPATIBILITY_POLICY.md` defines hooks / REST / Abilities / GraphQL / WP-CLI as versioned public API (semver, two-minor deprecation via `_deprecated_hook()`, Abilities schema rules). New stable hooks: `wakalang_root_language_detected`, `wakalang_language_url_prefix`, `wakalang_language_switcher_items`, `wakalang_translation_unlinked`, `wakalang_settings_schema`. `wakalang_hreflang_entries` is now stable (`wakalang_canonical_url` already was, Issue #711). Track A pins the surface in `tests/Fixtures/public-api-snapshot.json`. WakaLang Pro cancels automation jobs on unlink; WPGraphQL `urlPrefix` uses the public prefix filter.
* Split three oversized Pro translation classes while keeping their public constructors, methods, and hooks (Issue #738): `AiTranslationPage` → controller / view / CSV exporter / job diagnostics; `TranslationCoordinator` → kind translators over a shared pipeline; `ReviewRepository` → staging / guards / decisions. Dedicated Track A tests cover `ProviderRequestSupport`, `BlockStructureValidator`, glossary and translation-memory schema helpers, and table-driven auto-translation policy gates.

= 0.6.23 =
* Add a Settings "Content schema" tab (Issue #717): for every translatable post type the detected post meta keys and the registered block types' string attributes are listed with copy / translate-manually / ignore policy selects, stored in the non-autoload `wakalang_content_schema` option and resolved by `ContentSchemaRegistry` as a fourth sibling source — code declarations (the `wakalang_content_schema` filter and `wpml-config.xml`) still win any conflict by the most-restrictive rule, and secret/auth keys stay locked to ignore in the UI. The same declarations are exposed as the `content_schema` key on `wakalang/get-settings` / `wakalang/update-settings` and as `wp wakalang settings get --field=content_schema` / `--content_schema=<json>`.
* Add a Tools "Menu sync" panel (Issue #716): generate a same-hierarchy nav menu per target language from a default-language menu, with each item re-pointed at its translation-group member (the front-end fallback policy governs links with no translation), custom links prefix-swapped under the localizer's exclusion policy, labels copied through the new `wakalang_menu_sync_label` filter (the Pro AI hook-in), and hand-edited labels preserved on re-runs (the sync only relabels items whose label still matches what it last wrote). Re-runs apply a diff (add / delete / re-parent / reorder, keyed by a source-item marker meta) without touching items the user created inside a generated menu; a dry-run preview reports the changes before anything is written (PRG, per-user report), generated menus are proposed for the source menu's theme locations via the per-language MenuLocations store, and block themes get the same operation over `wp_navigation` posts with results registered for the front-end `NavigationRefs` language swap.
* Add an opt-in, non-forced language suggestion banner (Issue #710): a cache-safe front-end script offers a link to another language's published translation of the current page when the visitor's browser language differs, with per-language message overrides in the Tools string-translations store and a session-cookie dismissal. Off by default; the server makes no visitor-dependent decisions, so prefixed URLs stay fully page-cacheable.
* Add a per-language `banner_message` override to the Tools String translations panel.
* Add a Free, AI-free translation structure check (Issue #715): heading outline, link count/href set, image count, Gutenberg block-type sequence, and code-block count are compared on save and stored as `_wakalang_structure_check` post meta. The Translation Hub, Gutenberg sidebar, and classic meta box show a warning (never a publish block) such as "1 missing link"; Hub CSV adds a Structure column per language. WakaLang Pro's QA Engine is not used.
* Split `Plugin::boot()` into per-request-type `Bootstrap\{Core,Frontend,Admin,Cli,Abilities}Registrar` classes (Issue #721): admin/CLI/abilities-only services are no longer generated on a plain front-end render (a front boot drops from 110 to 63 loaded `WakaLang\` classes), and the shared services admin, CLI and the abilities surfaces consume are built once through a memoised `Bootstrap\Container` exposed by `Plugin::container()`. The boot sequence is behaviour-preserving; every hook still registers exactly as before.
* Add a static-state reset seam (Issue #721): classes holding request-scoped statics (`HomeUrlFilter`, `LinkFilter`, `PostsCacheInvalidator`, `Options`, `SettingsSchema`, and Pro's `ChunkResumeStore`) expose `reset_for_tests()`, and `WakaLang\Testing\StateReset` clears them in every test's `set_up()` so Track B results can no longer depend on class statics leaking across tests.

= 0.6.22 =
* Add Pro translation QA rules for HTML balance, link targets, cross-chunk terminology, Japanese register, and repeated sentences, plus a filterable site QA report, CSV export, and Site Health metrics.
* Add Translation Hub AI selection, estimate, and explicit enqueue actions, including review-only bulk SEO and slug candidates across the Hub, WP-CLI, and Abilities API.
* Add a bilingual, saved-response Pro sales demo for structure protection, glossary correction, human review, and incremental translation (Issue #766).
* Reduce front-end query overhead without a persistent object cache by priming a generation-guarded translation target map and avoiding duplicate URL reverse lookups.

= 0.6.21 =
* Backfill source_language_code and record AI-reviewed status.
* Add Gutenberg translation sidebar.
* Address code review findings for flaky test tracking.

= 0.6.20 =
* Guarantee each language's `<html lang>`/`dir` directly from the language registry (not the installed language pack), add a `dir="rtl"` to right-to-left language switcher links, and add a Multilingual Doctor check for language attribute misconfiguration.

= 0.6.19 =
* Add per-language/provider AI usage breakdown with CSV export.
* Refresh plugin screenshots.

= 0.6.18 =
* Add language filter to taxonomy term list tables.
* Memoize UrlResolver::resolve_for_language() per request.
* Batch translation graph priming for REST post collections.
* Stabilize admin site-health and permissions specs.

