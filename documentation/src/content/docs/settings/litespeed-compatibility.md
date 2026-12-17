---
title: "LiteSpeed cache compatibility"
description: "An opt-in .htaccess rule that stops a LiteSpeed page cache from answering Markdown requests with the HTML page."
sidebar:
  order: 7
---

**Settings → Markdown Alternate → Advanced**

Adds a small block to your site's `.htaccess` so requests that negotiate Markdown bypass the LiteSpeed page cache.

**Default:** off. **Recommended on LiteSpeed hosts**, and harmless everywhere else.

## The problem it solves

A post's permalink can return two different things — HTML or Markdown — depending on the `Accept` header the client sends. Telling caches about that is what the `Vary: Accept` header is for, and the plugin always sends it.

Whether a cache *honours* it is another matter. Some LiteSpeed configurations key their page cache on the URL alone and ignore `Vary` entirely. When that happens the cache already holds the HTML for that URL and answers from it, PHP never runs, and a client that asked for Markdown gets the HTML page.

Whether your particular host behaves this way cannot be detected automatically — it depends on the server configuration, not on anything the plugin can read. That is why this is a checkbox rather than something automatic, and why "enable it if unsure" is the safe advice: on a host that already honours `Vary`, the rule is simply redundant. If you want to see it for one page, the [Cache Check](/troubleshooting/cache-check/) on the **Diagnostics** tab shows it when you run it; it changes no setting, so the choice stays yours.

## What the rule does

Requests whose `Accept` header mentions `text/markdown` skip the LiteSpeed cache, so PHP always decides which representation to send. Everything else is untouched: ordinary browser traffic stays fully cached, which is the whole reason you have the cache.

The block is wrapped in `<IfModule LiteSpeed>`, so on Apache, nginx or anything else it is inert. Enabling it on a non-LiteSpeed host costs nothing and does nothing.

It is written at the **top** of `.htaccess`, before WordPress's own block — WordPress's rules end the rewrite pass, so a block appended at the bottom would never be evaluated at all.

## After enabling

Purge the LiteSpeed cache. Entries stored before the rule existed do not know about it, and stale entries are exactly the symptom you are trying to fix.

If `.htaccess` is not writable, the panel shows the block so you can paste it in yourself. Turning the setting off removes it again, and so does uninstalling the plugin.

## What it does not do, and does not need to

Its purpose is not to stop Markdown being served *to* a browser. Negotiated Markdown responses are already sent with `no-store`, so a cache that honours that header never keeps a copy to hand out later, with or without this setting. The rule does close that door on a cache that would ignore `no-store` too, as a side effect: a request that bypasses the cache cannot leave anything in it.

This rule is about the other direction — making negotiation *work* on a host whose cache would otherwise answer first.

## If you are not on LiteSpeed

Nothing here applies, but the underlying situation can. On nginx, Varnish, a CDN or a host's own cache, the equivalent is a rule bypassing the cache when `Accept` contains `text/markdown`. Do not add the raw `Accept` header to the cache key instead: every distinct value would become its own cache entry.

And the answer that works everywhere without configuration: **use the `.md` URL.** It is its own cache key, so no cache can confuse it with the HTML page.

See [Markdown negotiation returns HTML](/troubleshooting/negotiation-returns-html/) for how to confirm what your host is actually doing.
