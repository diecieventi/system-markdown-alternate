---
title: "Checking your page cache (Diagnostics)"
description: "The Diagnostics tab checks what anonymous visitors receive from a page after Markdown has been requested at its normal address. Two checks, what each one sends, and how to read the result."
sidebar:
  order: 3
---

A page cache that ignores the instructions this plugin sends can, in the worst case, store the Markdown version of a page and hand it to the next visitor. The **Diagnostics** tab, in **Settings → Markdown Alternate**, checks one page for that from your own server. It needs JavaScript; every other tab works without it.

Nothing on the tab is saved. Both checks use the settings you have already saved.

## Choosing a page

Paste the address of a published page or post exactly as WordPress shows it, or choose one from the examples list. The list offers one older entry per enabled content type, never your front page: an older page usually has less traffic, which matters for the in-depth check.

The page must be one that has a Markdown version. Drafts, password-protected content, content types you have not enabled and pages built with an unsupported page builder are refused before anything is sent.

## The two checks

Both send ordinary anonymous requests from your server to its own site: no cookies, no login, nothing to bypass a cache. Each check takes up to about half a minute.

**Standard check (recommended).** Visits the page, its `.md` address, and the page again two seconds later. It then asks for Markdown at the page's normal address **only if** that repeat visit showed a cache serving its saved copy — a cache that has already stored the HTML page cannot store the Markdown one in its place. Without that evidence it does not ask for Markdown at the normal address at all, and the result says negotiation through the cache could not be determined. It always ends with two visits that send the same `Accept` header a browser does.

**In-depth check.** Always asks for Markdown at the normal address, even when no cache says it is in use. That is the only way to see whether a silent cache stores Markdown, and it is also the risk: on a cache that ignores `Vary` and `Cache-Control`, **the check itself can put Markdown in place of the page**, and visitors would receive it until every page cache is cleared. It asks for confirmation on every run. Use a page with little traffic, and clear every page cache afterwards — your WordPress cache plugin, your host's cache and your CDN.

The plugin shows a reminder to clear the caches whenever Markdown was requested at the normal address, including when a check is interrupted. The reminder names the address and stays on screen until you reload the settings page, even if you change the address or run another check.

## Reading the result

The result leads with one line and a next step, then five checks:

| Check | What it looks at |
|---|---|
| Visits after a Markdown request | Did the four visits after the Markdown request all receive the web page? |
| Separate .md address | Did the `.md` address return Markdown? Not applicable with plain permalinks. |
| Markdown at the normal address | Did asking for Markdown at the page return Markdown? |
| Cache reuse on a repeat visit | Did any cache report serving its saved copy? |
| Cache protection | Did the responses carry the cache instructions, and did they hold? |

- **Green — no problem detected.** Every check passed and a cache was seen serving the page. It covers that page, those visits, and the route your server takes to reach its own site: visitors may reach it through a CDN your server bypasses.
- **Blue — not determined.** Usually no cache reported anything in its headers, or the standard check skipped the Markdown request. It is also blue when a visit gave no answer the check could use — an error, a timeout, or a page too large to read in full — and the findings name that visit. Not a fault in itself. Run the in-depth check on a low-traffic page, or follow the manual check in [Markdown negotiation returns HTML](/troubleshooting/negotiation-returns-html/#checking-the-other-direction).
- **Amber — something needs attention.** Visitors received the web page, but something is off: Markdown requests at the page got HTML (a cache answered first), a response lacked `Vary: Accept` or `no-store`, or a login screen came back instead of the page.
- **Red — a visit received Markdown.** Clear every page cache now, then open the page in a private window. The fixes are in [Markdown negotiation returns HTML](/troubleshooting/negotiation-returns-html/#fixes).

**Copy report** puts a plain-text summary on the clipboard — the plugin and WordPress versions, the tested address, the findings and the response headers of each step — ready to send to your host. It contains no cookies, login data or page content.

## Limits

- A cache that reports nothing in its response headers cannot be seen. A clean result on such a site is not proof of anything.
- Your server's route to its own site may skip a CDN or proxy your visitors go through. When the result surprises you, repeat the manual check from your own computer.
- With the [hit counter](/settings/hit-counter/) on, the check's `.md` and Markdown requests are counted as bot traffic.
