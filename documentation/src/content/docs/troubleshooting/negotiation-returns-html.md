---
title: "Markdown negotiation returns HTML"
description: "When Accept: text/markdown on the permalink gets you the HTML page, a cache is answering before PHP does. How to confirm it and what to do."
sidebar:
  order: 2
---

The `.md` URL works, but asking for Markdown on the ordinary permalink returns the HTML page:

```
curl -sI -H 'Accept: text/markdown' https://example.com/my-post/
→ content-type: text/html; charset=UTF-8
```

Almost always, this means a page cache answered the request and PHP never ran. Two representations share that one URL, and telling them apart requires honouring `Vary: Accept` — which the plugin sends, and which not every cache respects. Some key on the URL alone.

## Confirm it in three requests

Run these in order against the same post and compare:

```
curl -sI https://example.com/my-post/
curl -sI -H 'Accept: text/markdown' https://example.com/my-post/
curl -sI https://example.com/my-post.md
```

- The first should be `text/html` and carry `vary: accept`.
- The second should be `text/markdown`. If it is HTML, a cache is serving the stored HTML variant.
- The third must always be `text/markdown`. If it is not, this is not a negotiation problem — see [Nothing is served at the .md URL](/troubleshooting/nothing-served-at-the-md-url/).

Look for a cache-status header in the response (`x-litespeed-cache`, `x-cache`, `cf-cache-status`, `x-runcache-status`). A hit on the second request is the confirmation.

### Checking the other direction

The sequence above cannot show the more serious case described next, because the HTML is already cached before Markdown is asked for. To test it, use a post that is not in the cache yet (or purge it first), and ask for Markdown **first**, then for the page. Use `GET` requests here rather than `-I`, so the cache sees exactly what a visitor would send:

```
curl -s -D - -o /dev/null -H 'Accept: text/markdown' https://example.com/my-post/
curl -s -D - -o /dev/null https://example.com/my-post/
```

The second must be `text/html`. If it comes back as Markdown, the cache stored the Markdown response and is handing it to everyone.

The **Diagnostics** tab runs this kind of sequence for you from your own server and reports which cache answered: see [Checking your page cache](/troubleshooting/cache-check/).

## What is and is not at risk

Worth being precise, because the two directions are not equally serious.

**Markdown served to a browser: prevented on any cache that follows the standard.** Negotiated Markdown responses are sent with `Cache-Control: no-cache, no-store, must-revalidate, private`, so a cache that honours `no-store` never keeps a copy to hand out later. That needs no configuration. It does depend on the cache obeying the header: one that ignores `Vary` *and* `no-store` could store the Markdown and serve it to the next visitor. If the check in [the other direction](#checking-the-other-direction) returned Markdown for the page, that is what happened. Purge the cache, then apply one of the fixes below — a bypass removes the problem entirely, because the Markdown request never reaches the cache.

**HTML served to an agent: what you are most likely seeing.** The cache already holds the HTML for that URL and answers from it, so no header the plugin sends can matter — PHP is never reached. The result is a client that asked for Markdown getting HTML: unhelpful, but not harmful.

## Fixes

**Use the .md URL.** It is its own cache key, so it can never be confused with the HTML page, and it works on every host without configuration. If you are publishing a Markdown address for agents to use, this is the one to publish. Agents that follow the `rel="alternate"` link already use it.

**On LiteSpeed**, tick [*LiteSpeed cache compatibility*](/settings/litespeed-compatibility/) under **Advanced**. It adds a small `.htaccess` block making requests that negotiate Markdown bypass the page cache, so PHP always decides. Normal browser traffic stays fully cached, and on any other server the rules are inert. Purge the LiteSpeed cache afterwards.

Whether a given LiteSpeed host honours `Vary` cannot be detected automatically, so if you are unsure, enabling is the safe choice — on a host that already honours it the rules are simply redundant.

**On any other page cache** — nginx, Varnish, a CDN, a host's own cache — the fix has the same shape: **bypass the cache for requests whose `Accept` header contains `text/markdown`.** Those requests then reach WordPress, the plugin negotiates, and everything else stays cached exactly as before.

A plain "contains" test is enough, and deliberately so. A bypass does not decide anything: it only lets PHP decide. If it fires on a request that did not really prefer Markdown — `text/markdown;q=0`, say, or a list where HTML ranks higher — the only cost is one uncached request, and the plugin still answers with the right representation.

Do **not** add the raw `Accept` header to the cache key instead. Every distinct `Accept` string would become its own cache entry, which fragments the cache and lets anyone skip it by inventing a header value. Bypassing is simpler and costs nothing for ordinary traffic.

**Behind Cloudflare**, check first whether you need anything at all. Cloudflare does not cache HTML by default, so with its standard configuration every permalink request reaches your server and negotiation works. The problem appears only if you have told it to cache HTML — typically with a cache rule that makes pages eligible for cache. In that case, exclude requests whose `Accept` header contains `text/markdown` from that rule, checking that your plan lets rules match on request headers. `.md` is not among the extensions Cloudflare caches by default either, so the dedicated URL reaches your server every time — which is correct, if slower.

## Asking your host

On managed hosting you usually cannot edit the cache configuration yourself. This message states the requirement without assuming anything about how their cache is built — adapt the URL and send it to support:

> My WordPress site uses the System Markdown Alternate plugin. Post URLs can return HTML or Markdown depending on the request's `Accept` header, and the responses declare this with `Vary: Accept`. Your page cache appears to key on the URL alone, so a request for Markdown on a URL such as `https://example.com/my-post/` receives the cached HTML page.
>
> Could you either make the cache honour `Vary: Accept` for these URLs, or bypass the page cache for requests whose `Accept` header contains `text/markdown`? Please do not add the raw `Accept` header to the cache key. Markdown responses on these URLs are sent with `Cache-Control: no-cache, no-store, must-revalidate, private` and must never be stored. Ordinary browser traffic can stay fully cached, and URLs ending in `.md` can be cached normally.

## A redirect instead of a bypass

Some hosts offer redirect rules but no way to bypass their cache. There, a rule can send Markdown requests on the permalink to the `.md` URL before the cache is consulted.

**WP Engine** is one such case. A user [reported on the support forum](https://wordpress.org/support/topic/fyi-using-with-wp-engine/) that WP Engine caches the permalink and the `.md` URL correctly when each is requested directly, but not a Markdown request on the permalink. Their workaround is a WP Engine redirect rule:

- a **302** redirect to the same path with `.md` appended, keeping the query string;
- only when the `Accept` header is exactly `text/markdown`;
- not applied to the home page, URLs already ending in `.md`, or WordPress's own paths (`wp-admin`, `wp-json`, `wp-login.php`, `wp-content`, `wp-includes`).

This has not been tested by the plugin's maintainer, so check it on a staging site before relying on it. Three limits are worth knowing, and they are why a bypass is the better answer where one is available:

- **It only catches the exact header.** An agent sending several media types, or a `q` value, does not match. Those requests reach WordPress as before, and are subject to the cache behaviour above. Do not widen the rule to a simple "contains" test to compensate: unlike a bypass, a redirect decides on the plugin's behalf, and `text/markdown;q=0` explicitly does *not* ask for Markdown.
- **The rule must run before the cache**, and the redirect itself must not be cached and handed to visitors asking for the HTML page. Check both with the three requests above after enabling it.
- **The home page is excluded.** If your front page is a static page with a Markdown version, a Markdown request on it is not redirected and behaves as it did before the rule.

## A cache-checking tool warns about `Vary: Accept`

Some cache diagnostic tools — the *Check Caching* page of Proxy Cache Purge, for example — flag `Vary: Accept` as a possible cause of cache fragmentation. On your site that header comes from this plugin, on purpose: it is how a cache is told that the permalink can return HTML or Markdown and must keep the two apart.

The cost is real but small. A cache that honours `Vary` may keep a separate copy of the page for each distinct `Accept` value that browsers send — typically a handful. The header is only sent on the URLs of posts and pages that can return Markdown; archives, the blog index and other listings never carry it. Nothing needs changing — the warning only confirms that the plugin is sending the header.

## One thing that is not a fault

A client sending `Accept: */*` — which is what `curl` and most HTTP libraries send unless told otherwise — gets HTML, deliberately. A wildcard is not a preference for Markdown, and treating it as one would flip the representation for a large amount of ordinary traffic. Ask for `text/markdown` explicitly, or use the `.md` URL.
