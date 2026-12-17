=== System Markdown Alternate ===
Contributors: system4pc
Tags: markdown, ai, llm, content negotiation, content discovery
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.55.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Exposes a clean Markdown version of your posts (readable by LLMs, agents and technical tools) by appending .md to the permalink.

== Description ==

System Markdown Alternate publishes a clean, machine-readable Markdown representation of your content. Append `.md` to any supported permalink and you get YAML front matter plus the post body converted to Markdown — with marketing clutter, forms and navigation widgets stripped out.

    https://example.com/my-post/    → HTML
    https://example.com/my-post.md  → Markdown (front matter + content)

It is built for the era of AI assistants, agents and technical scrapers that prefer plain Markdown over rendered HTML. It is **not** a generic SEO plugin.

**[Read the full documentation](https://diecieventi.github.io/system-markdown-alternate/)** — installation, every setting in the panel, the endpoints, the shortcodes, the integrations and troubleshooting.

= Key features =

* **`.md` endpoint** for every supported, published, public post.
* **Content negotiation**: the same Markdown is returned for `Accept: text/markdown` or `?format=markdown` requests. The `Accept` header is parsed with q-values, so a client that prefers HTML (higher q) still gets HTML.
* **`Vary: Accept`** on negotiable URLs, so caches and CDNs that honour it keep the HTML and Markdown representations of the same address apart. Because some page caches key by URL only and ignore `Vary`, the negotiated Markdown (and `406`) responses are also sent non-cacheable, so safety never depends on `Vary` alone.
* **Markdown discovery in HTML and HTTP**: supported canonical pages advertise the representation with both `<link rel="alternate" type="text/markdown">` in the document head and a typed `Link: rel="alternate"` response header. The HTTP form is also available to `HEAD` requests.
* **Correct HTTP headers**: `Content-Type: text/markdown`, `X-Robots-Tag` (default `noindex, follow`) and a `Link: rel="canonical"` back to the HTML.
* **Clean conversion**: Gutenberg blocks are rendered individually (no injected related/CTA blocks), excluded blocks/shortcodes/CSS classes are removed, code blocks become fenced blocks, URLs are made absolute, and an embedded video, tweet or track leaves a link to what it embeds rather than an empty gap. Clickable link cards keep their name too: the invisible overlay link such cards are built from takes the name the markup declares, instead of arriving with no text at all.
* **Custom taxonomies in the front matter** (optional, nothing selected by default): tick the taxonomies you want and their terms are added as a `taxonomies:` block, alphabetically ordered. Nothing is ever published automatically: a taxonomy registered by another plugin appears in the panel unticked, and taxonomies with no public term archive are labelled as internal.
* **Extra custom fields** (optional, empty by default): list the post meta keys whose values belong in the document and they are appended to the body. One setting covers ACF, JetEngine, Meta Box and WordPress's own Custom Fields box, because underneath they all store post meta — so a page whose text comes partly from a template's fields is no longer published half missing. Nothing is detected automatically, and posts without the field keep their document and their cache validator untouched.
* **Object cache** with proactive invalidation on post edit, plugin update and settings change: a persistent object cache is used when one is available, falling back to transients otherwise.
* **Optional `.md` hit counter** (off by default): counts the Markdown requests that reach the plugin, split bot vs other clients and by response type (full document, `304` revalidation, `HEAD`, other methods), with a further breakdown naming a few known AI crawlers (ClaudeBot, GPTBot, PerplexityBot, CCBot) among the bot total. Requests answered entirely by a cache or CDN are not counted. Privacy by design: only aggregate daily totals are stored — no IP addresses, no user-agent strings, no per-visitor data, no cookies, no external calls.
* **Bricks pages get a real `.md`**: rendered through Bricks' own API (never re-implemented), with the same excluded-shortcode/excluded-class rules as everything else, plus a new "excluded builder elements" list for Bricks chrome (forms, nav menus, share bars, tables of contents, breadcrumbs). A post switched back to *Render with WordPress* is unaffected. Detection is per post, never per post type: a site that builds its pages with Bricks while its articles stay in the ordinary editor keeps every one of those articles.
* **Other page builders are handled honestly**: a post rendered by Elementor, Divi, WPBakery, Oxygen, Beaver Builder or Breakdance has no Markdown representation — its content is not in `post_content`, or is there as the builder's own layout shortcodes — so it returns 404 instead of an empty or misleading document, and it stays out of the alternate links and the shortcodes.
* **Cache Check** (Diagnostics tab): checks from your own server what anonymous visitors receive from a page after Markdown has been requested at its normal address, and which cache answered. A standard check that only asks for Markdown once a cache has shown it serves its saved copy, and an in-depth check, behind an explicit confirmation, for caches that report nothing. Runs only when you click it, stores nothing, and gives a plain-text report to send to your host.
* **Admin panel** to choose which post types are exposed and to tune cache, exclusions and headers — no post type is exposed until you pick one. Each type shows what its published posts are actually built with (for example *12 Bricks, 3 Gutenberg*), so a page builder that costs you the Markdown version is visible before it surprises you.
* **Shortcodes** `[sysmda_md_url]` (the Markdown URL), `[sysmda_md_download]` (a bare download link), and `[sysmda_md_actions]` (an opt-in Copy as Markdown split button with copy, new-tab view and download actions).
* **Optional integrations**, shown only when the related plugin is active:
  * **Advanced Custom Fields**: add a subtitle and a TL;DR (from ACF fields) as a preamble between the H1 and the body.
  * **GenerateBlocks 2.x**: a `{{sysmda_md_url}}` Dynamic Tag, available automatically, usable in element fields (e.g. a Button URL).
* **Developer-extensible**: every behaviour above — which content is served, the headers, the caching, the conversion pipeline and the front matter — is exposed as a WordPress filter. See the FAQ below for examples and a link to the full documented list.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` or install it through the Plugins screen in WordPress.
2. Activate the plugin.
3. Go to **Settings → Markdown Alternate** and select at least one post type under **Supported post types**. Until you do, the plugin stays inactive.
4. Visit any supported post and append `.md` to its URL.

No rewrite rules are added, so no permalink flush is required.

== Frequently Asked Questions ==

= Why is nothing served at the .md URL? =

By default no post type is enabled. Open **Settings → Markdown Alternate** and tick at least one post type under **Supported post types**.

= Which content does NOT get a .md version? =

Anything the endpoint would not be able to serve honestly:

* content types not enabled in the settings page;
* drafts, pending and private content, and password-protected posts;
* media attachments (always excluded);
* posts with a **non-standard post format** — aside, status, quote, link, gallery, image, video, audio, chat. These are short snippets, usually untitled, with no editorial body worth serving as a document. Use the `sysmda_markdown_excluded_post_formats` filter to change that;
* posts **rendered by an unsupported page builder** — Elementor, Divi, WPBakery, Oxygen, Beaver Builder or Breakdance. Their content is stored outside `post_content`, or stored in it as the builder's own layout shortcodes, so the Markdown would come out either empty or full of layout wrappers converted as prose. A 404 is the honest answer; use the `sysmda_markdown_unsupported_builders` filter if you would rather have the empty document. **Bricks pages are supported** and get a real `.md`, rendered through Bricks' own API — see the next question;
* **WooCommerce's cart, checkout and my-account pages**. They are ordinary published pages, but their body without a shopping session is WooCommerce's own placeholder text, not anything written for a reader. The shop page is unaffected — that one is real content. Use the `sysmda_markdown_excluded_woocommerce_pages` filter to change that.

That last rule is decided **per post**, from the builder's own render mode. Activating a builder does not affect posts you did not build with it, and a post you switched back to the WordPress editor keeps its Markdown version even though the builder data is still stored. Nothing is read from the post content, so an article quoting `[et_pb_section]` in a code sample is not mistaken for a Divi page.

= How does the Bricks `.md` work? =

The `.md` is built by calling Bricks' own `\Bricks\Frontend::render_data()` on the page's stored element tree — the plugin never re-implements Bricks' elements. The existing `md-exclude` CSS class already works on any Bricks element (set it in the element's *CSS Classes* field); a new **Excluded builder elements** list under *Settings → Markdown Alternate → Markdown output* additionally strips Bricks chrome by default — forms, nav menus, share bars, tables of contents, breadcrumbs — the same way excluded CSS classes are stripped, and it only adds to that list, never replaces it. A page switched to *Render with WordPress* is served from `post_content` as usual, whether or not Bricks data is still stored on it.

Markdown is also never served for URL *variants* of a post — its feed, its oEmbed view, its trackback endpoint, paged comments and the sub-pages of a post split with `<!--nextpage-->` — even with `Accept: text/markdown`. Only the canonical permalink and its `.md` URL return Markdown.

= What does the Markdown output look like? =

Each `.md` response is a UTF-8 document with a YAML front-matter block (title, URL, Markdown URL, published/modified dates, and — when available — author, featured image, categories, tags and a description), followed by the `# Title` heading and the post body converted to clean Markdown. The exact keys, their order and the escaping rules are documented as a stable contract, with conformance tests, in the [Markdown output format](https://github.com/diecieventi/system-markdown-alternate/blob/main/docs/output-format.md) reference.

= Can I include my custom taxonomies? =

Yes. Open **Settings → Markdown Alternate → Markdown output** and tick the ones you want under *Custom taxonomies*: the front matter then carries a `taxonomies:` block with their terms, sorted alphabetically. Categories and tags already have their own keys and are not repeated.

Nothing is selected by default and nothing is ever added implicitly — a taxonomy registered by a plugin you install later shows up in the list unticked, so it cannot start publishing itself. Taxonomies used for editorial classification only, with no public term archive ("publicly queryable" off), are labelled as internal in the list: they are still selectable, but only on purpose. Developers can curate the list further with the `sysmda_front_matter_taxonomy_slugs` filter.

= How do I exclude part of a post from the Markdown? =

Add one of the CSS classes `no-md`, `md-exclude` or `exclude-from-markdown` to a block; the element (and its children) is removed from the Markdown output. You can customize the list with the `sysmda_markdown_excluded_classes` filter.

= Does it affect my SEO? =

The `.md` responses are sent with `X-Robots-Tag: noindex, follow` and a `Link: rel="canonical"` header pointing back to the HTML version, so search engines are told to prefer the original page.

= How do I get the Markdown URL in a button or template? =

Use the `[sysmda_md_url]` shortcode. If you run GenerateBlocks 2.x, the `{{sysmda_md_url}}` Dynamic Tag is available automatically — use it in element fields such as a Button URL. When the post has no `.md`, the tag resolves to an empty value so GenerateBlocks can hide the element instead of leaving a broken link.

= How do I add Copy as Markdown actions for readers? =

Use `[sysmda_md_actions]`. It renders a GitHub-style split button: the main action copies the complete Markdown document, while the dropdown offers **Copy as Markdown**, **View as Markdown** in a new tab and **Download Markdown**. Use `[sysmda_md_actions id="123"]` for a specific post.

The component renders only where the shortcode is placed. Its small stylesheet and dependency-free script are loaded only on pages that actually render it, including placements in templates, widgets and secondary loops. The menu opens aligned to the button and drops below it, moving to the opposite side or above only when the screen edge leaves no room.

Like the other shortcodes, it outputs nothing when the target post has no Markdown version.

= How do I let readers download the .md instead of opening it? =

Use the `[sysmda_md_download]` shortcode. It prints a link that saves the file:

`[sysmda_md_download]`
`[sysmda_md_download text="Save the Markdown"]`
`[sysmda_md_download id="123"]`

The link carries the HTML `download` attribute, which is what tells the browser to save the file instead of displaying it. The file name comes from the post slug. Nothing changes on the server side: the `.md` URL itself behaves exactly as it always has, so opening it directly still shows whatever your browser normally does with a Markdown file.

The shortcode outputs a plain link with a single `sysmda-md-download` class, and the plugin loads **no CSS and no JavaScript** on your site for it. Any styling is your theme's job.

Like `[sysmda_md_url]`, it outputs nothing when the post has no Markdown version, so it can never produce a link to a 404.

= Is the .md content cached? =

Yes (default 24h). It uses a persistent object cache when one is available and falls back to transients otherwise. The cache is regenerated automatically when the post is edited, when the plugin is updated, or when you save the settings — and also when something outside the post changes what the Markdown says: a synced pattern, the featured image, the description, an ACF field, the author's display name, the permalink structure or the site address.

That is the cache inside WordPress. Caches *outside* it — your browser, a page cache, Varnish, a CDN — are told `Cache-Control: public, max-age=0, must-revalidate`: they may keep a copy, but they must ask the site whether it is still current before serving it, and the answer is a small `304 Not Modified` when nothing changed. So a `.md` cannot keep circulating after you edit the article, without depending on anyone purging it — which matters, because page caches purge the article's URL and do not know its `.md` version exists. If your infrastructure has its own purge mechanism and you would rather trade that guarantee for raw speed, the `sysmda_cache_control` filter lets you set a real lifetime.

= Can I customize the plugin from my own code? =

Yes: the plugin is developer-extensible through WordPress filters — which content is served, the HTTP headers, the caching, every stage of the conversion pipeline and the front matter can all be changed from a theme or a site plugin. A few examples:

`add_filter( 'sysmda_markdown_output', fn( $md, $post ) => $md . "\n---\nCustom footer.\n", 10, 2 );`

`add_filter( 'sysmda_markdown_excluded_classes', fn( $classes ) => array_merge( $classes, array( 'my-private-block' ) ) );`

`add_filter( 'sysmda_markdown_extra_meta_keys', fn( $keys ) => array_merge( $keys, array( 'my_field' ) ) );`

Every filter, with its default value, what changing it does and how much compatibility it promises, is documented here: [Developer extension API](https://github.com/diecieventi/system-markdown-alternate/blob/main/docs/filters.md). Hooks are labelled Stable or Advanced: the Advanced ones are supported and documented, but may still evolve while the plugin is pre-1.0. The Markdown output format itself is a separate, stronger contract.

= Content negotiation misbehaves behind LiteSpeed cache. What can I do? =

Some LiteSpeed cache configurations key the page cache by URL only and ignore `Vary: Accept`, so a cached representation can be served regardless of the `Accept` header. The plugin already tells the cache not to store the negotiated Markdown; if requests for Markdown on the permalink still receive cached HTML, enable **LiteSpeed cache compatibility** in **Settings → Markdown Alternate → Advanced**: it adds `.htaccess` rules that make Markdown-negotiating requests bypass the LiteSpeed page cache (normal browser traffic stays cached; on other servers the rules are inert). Then purge the LiteSpeed cache. The explicit `.md` URLs are not affected and remain fully cacheable.

Not sure whether your host is affected? Whether a LiteSpeed server honours `Vary: Accept` depends on the host and cannot be detected automatically, so if in doubt simply enable the option: it is the safe choice, and on hosts that already behave correctly the rules are just redundant. To test it yourself: open a post in a normal browser first (so its HTML gets cached), then request the same permalink with a Markdown Accept header, for example:

`curl -A "Mozilla/5.0" -H "Accept: text/markdown" https://example.com/my-post/`

If the response is HTML (often with an `x-litespeed-cache: hit` header) instead of Markdown, your server ignores `Vary: Accept` and you need the option. The browser-like `-A` value matters: a WAF/CDN may block non-browser user agents.

= Does it work behind a CDN (Cloudflare, Fastly, Varnish)? =

The `.md` URLs need nothing from you. The negotiated permalink depends on your CDN, and the difference matters:

* the dedicated `.md` URLs are their own cache key — one URL, one representation, nothing to mix up. Any CDN may store them, and `Cache-Control: public, max-age=0, must-revalidate` means it must revalidate before reuse, which is a cheap `304 Not Modified` when nothing changed. This route works everywhere, with no configuration;
* the **negotiated** permalink (`Accept: text/markdown` on the HTML page's own URL) is sent `no-store`, so a cache that honours it never stores a Markdown response and can never hand one to a browser that asked for HTML. That closes the harmful direction, but it cannot fix the opposite one: if your CDN caches the HTML page by URL and ignores `Vary: Accept`, a later Markdown request is answered at the edge, PHP never runs, and the client simply gets HTML. `Vary: Accept` is sent on every negotiable response, which is all a cache that honours it needs.

So for the negotiated route one of these has to be true: your CDN honours `Vary: Accept`, or you configure it to bypass the cache for requests whose `Accept` mentions `text/markdown`. Do not add the raw `Accept` header to the cache key instead: every distinct value would become its own cache entry. Cloudflare does not cache HTML by default, so there this only matters if you have made pages eligible for cache. On LiteSpeed the plugin ships that bypass for you: see the previous entry. If you are not sure which case you are in, the three-request test below tells you in a few seconds. And the `.md` URL keeps working regardless — it is what the `rel="alternate"` link advertises, so agents following it are unaffected.

Two more things worth knowing. Some CDNs rewrite validators in transit — Cloudflare turns a strong `ETag` into a weak one — which the plugin handles: incoming validators are compared with the weak-comparison rules, so revalidation keeps working either way. And if you would rather have the CDN really cache the `.md` instead of revalidating it, set a lifetime with the `sysmda_cache_control` filter, keeping in mind that nothing purges a `.md` when you edit the post.

= Does it work on WP Engine? =

Paul Wong-Gibbs (@djpaul) [reports on the support forum](https://wordpress.org/support/topic/fyi-using-with-wp-engine/) that it does, and that the `.md` URLs work as on any other host, with one quirk: a Markdown request on the ordinary permalink (`Accept: text/markdown` without `.md`) is not kept apart from the HTML page by WP Engine's cache. Their workaround is a WP Engine redirect rule: a `302` to the same path with `.md` appended, keeping the query string, only when the `Accept` header is exactly `text/markdown`, and never for the home page, URLs already ending in `.md` or WordPress's own paths (`wp-admin`, `wp-json`, `wp-login.php`, `wp-content`, `wp-includes`).

The forum post has the exact rule as they configured it. It has not been tested by the maintainer, so try it on a staging site first. Requests with several media types or a `q` value do not match the rule and reach WordPress as before. The [troubleshooting guide](https://diecieventi.github.io/system-markdown-alternate/troubleshooting/negotiation-returns-html/) explains the limits, and a message you can send to your host's support.

= A cache-checking plugin warns about `Vary: Accept`. Is something wrong? =

No. Some cache diagnostic tools — the *Check Caching* page of Proxy Cache Purge, for example — flag `Vary: Accept` as a possible cause of cache fragmentation. On your site that header comes from this plugin, on purpose: a post's permalink can return HTML or Markdown depending on the `Accept` header, and `Vary: Accept` is how a cache is told to keep the two apart. The cost is real but small: a cache that honours it may keep a separate copy of the page for each distinct `Accept` value that browsers send, which is typically a handful. The header is only sent on the URLs of posts and pages that can return Markdown; archives, the blog index and other listings never carry it. If your cache ignores `Vary` instead, see the entry about CDNs above.

= How do I check my cache is not mixing HTML and Markdown? =

The quickest way is the **Diagnostics** tab in Settings → Markdown Alternate: paste a page address and run the standard check. It tells you whether visitors still receive the web page after Markdown was requested at that address, and which cache answered. Its in-depth check also catches caches that report nothing, but can itself leave Markdown in such a cache, so it asks for confirmation and reminds you to clear every cache afterwards. [How to read the result](https://diecieventi.github.io/system-markdown-alternate/troubleshooting/cache-check/).

To check by hand instead, send three requests to the same permalink, in this order, and compare the `content-type` of each:

`curl -sI -A "Mozilla/5.0" -H "Accept: text/markdown" https://example.com/my-post/`
`curl -sI -A "Mozilla/5.0" -H "Accept: text/html" https://example.com/my-post/`
`curl -sI -A "Mozilla/5.0" -H "Accept: text/markdown" https://example.com/my-post/`

The first and third must answer `text/markdown`, the second `text/html`. If the second returns Markdown, or the third returns HTML, something in front of PHP is serving one stored representation to everyone: look at the `age`, `x-cache`, `cf-cache-status` or `x-litespeed-cache` headers to see which layer, and purge it (on LiteSpeed, see the entry above).

To check revalidation on a `.md` URL, read its `etag` and send it back:

`curl -sI -A "Mozilla/5.0" https://example.com/my-post.md`
`curl -sI -A "Mozilla/5.0" -H 'If-None-Match: W/"paste-the-etag-here"' https://example.com/my-post.md`

The second request should answer `304` with no body. A `200` instead is usually not the plugin: some stacks strip conditional headers from the request before PHP ever sees them (observed with nginx configured to cache the location). It is a missed optimisation, not a correctness problem — the response is still current.

As above, the browser-like `-A` value matters: a WAF/CDN may block non-browser user agents outright, and a block page is easy to mistake for a plugin bug.

== Screenshots ==

1. Settings — General: pick the content types that expose a `.md` (nothing is served until at least one is ticked) and set the cache TTL.
2. Settings — Markdown output: what stays out of the `.md`. Excluded shortcodes, blocks, CSS classes and builder elements (added to the built-in defaults), plus extra custom fields, custom taxonomies in the front matter and ACF fields.
3. Settings — Integrations: the `[sysmda_md_url]`, `[sysmda_md_download]` and `[sysmda_md_actions]` shortcodes, with the GenerateBlocks and ACF detection status.
4. Settings — Advanced: the `X-Robots-Tag` header, the opt-in LiteSpeed cache bypass rules and the `.md` hit counter, split bot vs other clients and by response type.
5. The `[sysmda_md_actions]` split button on the front end: copy the Markdown, view it in a new tab, or download it — no theme styling required.

== Changelog ==

= 0.55.0 =

* **New: Cache Check, in a Diagnostics tab.** Paste a page address and the plugin checks, from your own server, whether visitors still receive the web page after Markdown has been requested at that address — the problem a cache that ignores `Vary` and `no-store` can cause. The standard check asks for Markdown at the page only after a cache has shown it serves its saved copy; the in-depth check always does, after you confirm, and reminds you to clear every cache afterwards. Five plain checks, the next step to take, and a report to copy for your host.
* Nothing runs automatically, nothing is stored, and no setting changes. With the hit counter on, the check's Markdown requests are counted as bot traffic.
* Requires WordPress 6.2 or newer (was 6.1).
* Fixed: the Cache TTL field is wide enough to show its whole value (it read `8640` for the default `86400`).

= 0.54.0 =

* **Hit counter: requests by response type.** The counter now also shows how each Markdown request was answered — full document, `304` revalidation, `HEAD`, or another method — so you can see how much of the total is real document traffic. Requests counted before this version appear as "Unclassified" until they age out of the 30-day window.
* The "Humans" column is now **"Other clients"**: it counts requests whose user agent does not look like a bot, which is not the same as a person. Stored data is unchanged.
* The panel now states plainly what is counted: Markdown requests that reach the plugin. Responses served entirely by a cache or CDN are missing, and the counts include automated requests and revalidations.

= 0.53.2 =

* Tested with **WordPress 7.2** and **PHP 8.5**. No change to how the plugin works: the code is the same as 0.53.1.
* New FAQ entries: running the plugin on **WP Engine** (with the redirect workaround a user shared on the support forum), and why a cache-checking plugin may warn about the `Vary: Accept` header.
* The guide for "Markdown negotiation returns HTML" now covers nginx, Varnish, CDNs and Cloudflare, includes a message you can send to your host's support, and corrects two statements about caches that were too absolute.

[View the full changelog](https://github.com/diecieventi/system-markdown-alternate/blob/main/CHANGELOG.md)

== Upgrade Notice ==

= 0.55.0 =
New Diagnostics tab: a Cache Check that shows whether visitors still get the web page after Markdown is requested at its address. It runs only when you click it and stores nothing. Now requires WordPress 6.2.

= 0.54.0 =
The optional hit counter now splits requests by response type (full document, 304, HEAD, other) and labels non-bot requests "Other clients". Existing counts are kept; older days show as Unclassified. Nothing to do after updating.

= 0.53.2 =
Compatibility release: tested with WordPress 7.2 and PHP 8.5, plus new FAQ entries for WP Engine and cache-checking tools. No functional change and nothing to do after updating.

= 0.53.1 =
Recommended for every site. Completes the 0.51.0 fix: the first request after a plugin update no longer tells a client that revalidates by date that its old copy of the Markdown is still current. Nothing to do after updating.

= 0.53.0 =
The /llms.txt endpoint is removed. If you had it enabled, it stops being served after this update: generate that file with your SEO plugin or another dedicated one instead. Everything else is unchanged — the .md URLs, negotiation, discovery links and shortcodes work exactly as before.

= 0.52.0 =
Recommended for sites building pages with Bricks templates: a page whose template references another template now picks up edits to that inner template immediately, instead of serving the previous Markdown for up to a day. Nothing to do after updating.

= 0.51.0 =
Recommended for every site. A plugin update now correctly invalidates cached Markdown for clients that revalidate by date, and Last-Modified is no longer sent when the plugin cannot back it, so a server or CDN in front of WordPress cannot answer a revalidation with an outdated copy.

= 0.50.1 =
Recommended for every site. A password on a synced pattern no longer leaks its text into the Markdown of the posts using it. Also fixes relative links with ../ inside a query or fragment, and definition lists whose pairs are wrapped in div elements (previously dropped).

= 0.50.0 =
/llms.txt now ships OFF on new installations; existing sites keep their saved settings. Only a site that never saved the settings page and gets its content types from the sysmda_markdown_supported_post_types filter is affected: one tick in Settings - Markdown Alternate - llms.txt restores it.

= 0.8.0 =
The GenerateBlocks Dynamic Tag is now always available when GenerateBlocks is active; the enable/disable toggle was removed. No action required.

= 0.7.0 =
Integrations now appear only when ACF or GenerateBlocks are active. No action required.
