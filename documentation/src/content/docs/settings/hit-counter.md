---
title: "Hit counter"
description: "Counts how often the Markdown endpoint is used, split bot versus other clients and by response type. Aggregate daily totals only — no visitor data of any kind."
sidebar:
  order: 8
---

**Settings → Markdown Alternate → Advanced**

Counts how many Markdown requests reach the plugin, split between bots and other clients, and by response type: full document, revalidation (`304`), `HEAD`, or another method.

**Default:** off.

## Why you might want it

There is no way to know whether anyone is fetching your Markdown by looking at ordinary analytics: those run on JavaScript in a browser, and the clients this feature exists for do not execute JavaScript. Without a counter, the endpoint is invisible.

It answers exactly one question — *is this being used, and by whom* — which is usually enough to decide whether to invest more in it. It does not count readers, people, or uses by an AI model: a request is a request.

## What is stored

Aggregate daily buckets, and nothing else:

```
2026-08-11 → bot: 143, human: 6, named: { ClaudeBot: 40, GPTBot: 12 },
              outcomes: { full: 120, not_modified: 21, head: 8 }
2026-08-10 → bot: 97,  human: 2
```

`human` is the storage name for what the panel calls **Other clients**: a request that was not classified as a bot. The key keeps its old name so existing data needs no migration.

That is the complete data model. There are **no IP addresses, no user-agent strings, no timestamps finer than the day, and no per-visitor identifier of any kind**. The user agent is read once to decide whether the request looks like a bot — and, for a short list of known crawlers, which one — then discarded — it is never written anywhere.

No external service is contacted and no cookie is set.

Count-only is a design constraint, not a missing feature: the named and response-type breakdowns below are still aggregate-only and add no new category of stored data — they split requests that were already counted in the total into a short, fixed list of names and types, they do not start recording anything new about a request.

What that does **not** mean is that this page can tell you your obligations are met. Classifying a request means reading its user agent, and reading it is processing even though nothing is written; meanwhile your server's access log almost certainly already records the same request with its IP address and full user agent, and that log is outside this plugin's control. Whether your site needs a lawful basis, an entry in its privacy notice, or consent depends on your jurisdiction and on everything else your site does — not on this checkbox. Assess it for your own deployment.

The narrower, plugin-level statement is the one worth having: enabling this adds **no new category of stored data** to your site, and creates no per-visitor record to disclose, export or erase.

Buckets older than 90 days are pruned automatically.

## Reading the numbers

The panel shows totals for today, the last 7 days and the last 30 days, split between **Bots** and **Other clients**. "Other clients" means the user agent did not look like a bot — usually a browser, but also any automated client presenting itself as one. Days are counted in **UTC**, not your site's timezone, so "today" may not line up with your local day near midnight.

Both `200` and `304` responses are counted — a client that revalidates and is told "not modified" still accessed the document. Both routes count too: the `.md` URL and the negotiated permalink. Requests that end in a `404`, a `406` or an ordinary HTML page are never counted. The [Cache Check](/troubleshooting/cache-check/) on the **Diagnostics** tab adds a few of its own each time it runs, counted as bot traffic.

## By response type

A second table splits the same requests by how they were answered. Every counted request lands in exactly one column, so the columns add up to the total:

| Column | What it counts |
|---|---|
| **Full document** | A `GET` answered `200` with the Markdown body — from the plugin's own cache or freshly converted. It means the body was prepared, not that the client received all of it. |
| **Not modified (304)** | A `GET` that revalidated a copy the client already had, answered `304` with no body. |
| **HEAD** | A `HEAD` request, `304` included: headers only, no document built. |
| **Other methods** | Anything else sent to a `.md` URL, such as a `POST`, which that URL answers with the document. |

Requests counted before version 0.54.0 have no type. While any of them fall inside the last 30 days, the table shows an **Unclassified** column for them; it disappears by itself once those days age out. They are not assigned to a type after the fact.

A `304` shows up here only when the plugin itself answered it. A cache or proxy in front of the site can answer revalidations on its own, and some servers remove the revalidation headers before the request reaches WordPress — on those sites this column stays near zero whatever the clients do.

## Which bots, by name

Below the response-type table, a third table names any of a short list of known crawlers with at least one hit in the last 30 days: `ClaudeBot`, `GPTBot`, `PerplexityBot` and `CCBot`, matched together with their user-initiated variants (`Claude-User`, `ChatGPT-User`, `OAI-SearchBot`, `Perplexity-User`).

It is a **subset** of the bot total, not a second count: most bot traffic — generic crawlers, HTTP libraries, headless browsers — has no name and stays inside the plain `bot` figure. A crawler you never receive gets no row at all, rather than a permanent zero.

## The undercount caveat

**Requests answered entirely by a page cache, a server cache or a CDN never reach the plugin, and so are never counted.** That includes a caching plugin answering from inside WordPress before this plugin runs. On a site with caching in front of it, the real numbers are higher than what you see, sometimes by a lot. The counts also include automated requests and revalidations, and bots are told apart only by the user agent the client reports.

Treat the figures as an indicator of direction — *is this growing, is anyone here at all* — not as analytics. Comparing this month to last month is meaningful; the absolute total is a floor, not a measurement.

## How bots are told apart

By matching the user agent against a list of tokens covering crawlers, HTTP clients and command-line tools, headless browsers, and AI agents. An empty user agent counts as a bot.

It is a heuristic and it will not be perfect, but the split it produces is stable enough to be useful — and the interesting signal is usually the ratio moving over time, not any single classification.

```php
add_filter( 'sysmda_md_hits_bot_patterns', function ( array $patterns ) {
	$patterns[] = 'acme-internal-monitor';
	return $patterns;
} );
```

Retention can be changed the same way, with `sysmda_md_hits_retention_days`.

The named-crawler list is a separate filter, `sysmda_md_hits_named_bot_patterns` — it only decides which *name* a hit already counted as a bot gets, not whether it counts as a bot at all:

```php
add_filter( 'sysmda_md_hits_named_bot_patterns', function ( array $map ) {
	$map['Bingbot'] = array( 'bingbot' );
	return $map;
} );
```

## Turning it off

Unticking the box stops counting; the buckets already collected are kept, so you can turn it back on without losing history. Uninstalling the plugin removes them.
