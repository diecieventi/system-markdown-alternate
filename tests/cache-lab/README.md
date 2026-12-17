# Cache Check lab

A Docker lab that runs the plugin's **Cache Check** (Settings → Markdown
Alternate → Diagnostics) against real cache layers, so the guards it depends on
are seen to fire in real WordPress instead of only in the pure suite. Not part
of the plugin package: `bin/build.sh` packages `system-markdown-alternate/`
only.

## Run it

```bash
composer install --working-dir=system-markdown-alternate   # once: the plugin needs vendor/
bash tests/cache-lab/run.sh
```

About a quarter of an hour on a laptop. It boots WordPress 7.2 on PHP 8.5 with
`WP_DEBUG` on, mounts the plugin **from this working tree**, installs 17
scenario pages, then runs both checks (standard and in-depth) on every scenario,
clearing every cache layer before each run. It finishes with the endpoint's
security run and `expect.py`, which prints `PASS` or the expectations that
failed. Results land in `tests/cache-lab/out/` (ignored by git); the containers
are removed on exit.

Run the two **negative controls** after any change to the inspector, the HIT
guard, the runner or the transport. Each runs the same suite against a copy of
the plugin with one guard removed, and passes only if that removal produces
the failure the guard exists to prevent:

```bash
NEGATIVE=hit-guard bash tests/cache-lab/run.sh
NEGATIVE=retry-guard bash tests/cache-lab/run.sh
```

- `hit-guard` — the standard check requests Markdown at the page without
  evidence of cache reuse; on `guardonly` a silent cache then stores it and the
  next visit receives Markdown.
- `retry-guard` — WordPress's curl transport is allowed to re-send a request
  after an undecodable response; on `broken` the Markdown request then reaches
  the page twice.

`OUT=/some/dir` sends the results elsewhere, which lets the three runs go in
parallel (each uses its own Compose project). To look at the tab in a browser:

```bash
BROWSER=1 bash tests/cache-lab/run.sh
```

It stops after the install and leaves the site on
`http://127.0.0.1:18095` (user `lab`, password `lab-local-only`, local only),
printing the command that removes it.

`WP_IMAGE` swaps the WordPress image, for a run against the oldest version
the plugin supports (6.2 since 0.55.0; the official images pair it with PHP
8.0 at the oldest). `wordpress:6.1.1-php7.4-apache` is where the retry
guard's Requests 1 fallback can be seen:

```bash
WP_IMAGE=wordpress:6.2.2-php8.0-apache bash tests/cache-lab/run.sh
```

## What is in front of WordPress

```
driver (admin-AJAX, like the tab's JavaScript)
  → WordPress loopback requests → codec (simulated CDN: encodings, provider headers)
  → Varnish (outer cache, honours Vary)  → nginx (inner caches, per scenario)
  → Apache + PHP 8.5 (WordPress, the plugin under test)
```

The codec logs every request it receives as one JSON line, which is what
`expect.py` reads to check what actually left WordPress: the request order,
the `Accept` value of each step, that no cookie was sent, that
`Accept-Encoding` was left to curl, and that nothing was sent twice.

## Scenarios

| Page | What it simulates | Standard | In-depth |
|---|---|---|---|
| `healthy`, `deflated`, `brotli`, `zstandard`, `off`, `mixed` | A cache that honours `Vary`, each content encoding (and none, and one per format) | green | green |
| `runcloud` | Cloudflare `DYNAMIC` in front of a host cache reporting `HIT` | green — the guard lets it through | green |
| `uncached` | Varnish passes requests with a browser's full `Accept`, so phase C reaches the origin | green | green |
| `split` | A cache that answers Markdown requests with stored HTML | amber | amber |
| `masked` | Two layers: Varnish honours `Vary`, the inner one ignores it | red at R7 — phase C exposes it | red |
| `guardonly` | One silent layer ignoring `Vary` and `Cache-Control` | blue, no Markdown sent to the page | red at R5 |
| `late` | Markdown stored and served only on the last visit | red at R8 | red |
| `loginpage`, `quoted`, `headers`, `reused` | A login screen, `no-store` lost, `Vary` lost, Markdown reused | amber, with that finding | amber |
| `broken` | A response that cannot be decoded | blue, one request only | blue |

The security run checks that the AJAX endpoint refuses a bad nonce, a `GET`,
an unknown check type, an in-depth run without consent, foreign hosts, `.md`
addresses, fragments, extra queries, content types that are not enabled, a
tampered or relabelled phase state and another page's state — and that none of
those refusals sent a request anywhere.

## When to change it

Add a scenario when the inspector learns a new header or the verdict a new
finding: a page in `install.sh`, its behaviour in `nginx.conf`, `outer.vcl` or
`codec.cjs`, its name in `run.sh`'s `SCENARIOS`, and its expectation in
`expect.py`. An expectation should name the step and the column it checks —
"red" alone also passes for the wrong reason.
