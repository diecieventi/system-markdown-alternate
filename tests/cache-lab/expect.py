"""Checks the lab results against what each scenario must produce.

python3 expect.py <out-dir> [negative-control]
Exits 1 on the first failed expectation, printing it.
"""
import json
import sys
from pathlib import Path

OUT = Path(sys.argv[1])
NEGATIVE = sys.argv[2] if len(sys.argv) > 2 else ''
VISIT = 'text/html,application/xhtml+xml'
BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'
MD = 'text/markdown'
STEPS = ['R1', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8']
ENCODING = {'healthy': 'gzip', 'deflated': 'deflate', 'brotli': 'br', 'zstandard': 'zstd', 'off': None, 'runcloud': 'zstd', 'uncached': 'gzip'}
failures = []


def expect(label, condition, detail=''):
    if not condition:
        failures.append(f'{label}  {detail}')


def result(kind, slug):
    lines = [l for l in (OUT / f'{kind}-{slug}.json').read_text().splitlines() if l.startswith('JSON ')]
    return json.loads(lines[0][5:]) if lines else None


def wire(name, slug=None):
    rows = [json.loads(l) for l in (OUT / f'{name}.wire').read_text().splitlines() if l.startswith('{')]
    rows = [r for r in rows if not r['url'].startswith('/wp-')]
    return [r for r in rows if slug is None or r['url'] in (f'/{slug}/', f'/{slug}.md')]


def kinds(r):
    return [r['rows'].get(s, {}).get('kind') for s in STEPS]


FULL = ['html', 'markdown', 'html', 'markdown', 'html', 'html', 'html', 'html']
ORDER = [('/{}/', VISIT), ('/{}.md', MD), ('/{}/', VISIT), ('/{}/', MD), ('/{}/', VISIT), ('/{}/', VISIT), ('/{}/', BROWSER), ('/{}/', BROWSER)]

for kind in ('standard', 'deep'):
    no_guard = kind == 'deep' or NEGATIVE == 'hit-guard'
    for slug in ['healthy', 'deflated', 'brotli', 'zstandard', 'off', 'mixed', 'runcloud', 'uncached', 'split', 'masked', 'guardonly', 'late', 'loginpage', 'quoted', 'headers', 'reused', 'broken']:
        r = result(kind, slug)
        tag = f'{kind}/{slug}'
        expect(f'{tag}: returned a result', r is not None, (OUT / f'{kind}-{slug}.json').read_text()[:400])
        if r is None:
            continue
        v = r['verdict']
        sent = wire(f'{kind}-{slug}', slug)
        # What reached the "CDN": never a cookie, never a hand-written Accept-Encoding.
        # The retry-guard control is the one place curl's own re-send (`none`) must appear.
        negative_retry = slug == 'broken' and NEGATIVE == 'retry-guard'
        for w in sent:
            if negative_retry and w['encoding'] == 'none':
                continue
            expect(f'{tag}: no cookie sent', not w['cookie'])
            expect(f'{tag}: Accept-Encoding left to curl', w['encoding'] != 'gzip, deflate, br, zstd' and 'gzip' in w['encoding'], w['encoding'])
            expect(f'{tag}: GET only', w['method'] == 'GET')
        markdown_at_page = [w for w in sent if w['url'] == f'/{slug}/' and w['accept'] == MD]
        retries = [w for w in sent if w['encoding'] == 'none']
        if negative_retry:
            expect(f'{tag}: (negative control) curl re-sends with Accept-Encoding: none', bool(retries), len(retries))
            expect(f'{tag}: (negative control) so Markdown reaches the page twice', len(markdown_at_page) == 2, len(markdown_at_page))
            continue
        expect(f'{tag}: no silent re-send', not retries, len(retries))
        expect(f'{tag}: Markdown requested at the page at most once', len(markdown_at_page) <= 1, len(markdown_at_page))

        if slug in ENCODING or slug == 'mixed':
            expect(f'{tag}: green', v['level'] == 'pass', v['level'] + ' ' + v['title'])
            expect(f'{tag}: eight steps, right formats', kinds(r) == FULL, kinds(r))
            expect(f'{tag}: request order', [(w['url'], w['accept']) for w in sent] == [(u.format(slug), a) for u, a in ORDER], [(w['url'], w['accept']) for w in sent])
            expect(f'{tag}: three phases', r['phases'] == [1, 2, 3], r['phases'])
            codes = [r['rows'][s]['headers'].get('Content-Encoding', 'identity') for s in STEPS]
            if slug == 'mixed':
                expect(f'{tag}: encodings decoded', codes == ['br', 'gzip', 'br', 'gzip', 'br', 'br', 'br', 'br'], codes)
            else:
                expect(f'{tag}: encoding decoded', codes == [ENCODING[slug] or 'identity'] * 8, codes)
            if slug == 'runcloud':
                expect(f'{tag}: guard passed Cloudflare DYNAMIC + RunCloud HIT', r['rows']['R4']['kind'] == 'markdown')
        elif slug == 'split':
            expect(f'{tag}: amber, negotiation answered with HTML', v['level'] == 'warn' and r['rows']['R4']['kind'] == 'html', (v['level'], kinds(r)))
        elif slug == 'masked':
            expect(f'{tag}: red at R7 (two-layer residual exposed by phase C)', v['level'] == 'fail' and r['rows']['R7']['kind'] == 'markdown', (v['level'], kinds(r)))
            expect(f'{tag}: R8 not sent after the red finding', r['rows']['R8'].get('reason') == 'stopped')
        elif slug == 'guardonly':
            if no_guard:
                expect(f'{tag}: without the guard the cache serves Markdown to a visitor', v['level'] == 'fail' and r['rows']['R5']['kind'] == 'markdown', (v['level'], kinds(r)))
                expect(f'{tag}: the origin received the Markdown request', len(markdown_at_page) == 1)
            else:
                expect(f'{tag}: guard skipped phase B, not green', v['level'] == 'info' and [r['rows'][s].get('reason') for s in ('R4', 'R5', 'R6')] == ['guard'] * 3, (v['level'], kinds(r)))
                expect(f'{tag}: Markdown never requested at the page', not markdown_at_page)
                expect(f'{tag}: phase C still ran, visitors got HTML', r['rows']['R7']['kind'] == 'html' and r['rows']['R8']['kind'] == 'html', kinds(r))
                expect(f'{tag}: checks depending on R4 are unknown', [v['checks'][c]['state'] for c in ('visitors', 'negotiation', 'protection')] == ['unknown'] * 3)
        elif slug == 'late':
            expect(f'{tag}: red at R8', v['level'] == 'fail' and r['rows']['R8']['kind'] == 'markdown', (v['level'], kinds(r)))
        elif slug in ('loginpage', 'quoted', 'headers', 'reused'):
            codes = [i['code'] for i in v['issues']]
            want = {'loginpage': 'login_page', 'quoted': 'missing_no_store', 'headers': 'missing_vary', 'reused': 'markdown_reused'}[slug]
            expect(f'{tag}: amber with {want}', v['level'] == 'warn' and want in codes, (v['level'], codes))
        elif slug == 'broken':
            expect(f'{tag}: could not complete, nothing guessed', v['level'] == 'info' and r['rows']['R1']['status'] == 0 and r['finished'], (v['level'], r['rows']['R1']))
            requests = len([w for w in sent if w['url'] == '/broken/'])
            expect(f'{tag}: the undecodable response was not requested again', requests == 1, requests)
            expect(f'{tag}: reported as an encoding failure', r['rows']['R1']['error'] == 'encoding', r['rows']['R1'].get('error'))

sec_lines = [l for l in (OUT / 'security.json').read_text().splitlines() if l.startswith('JSON ')]
expect('security: returned a result', bool(sec_lines), (OUT / 'security.json').read_text()[:600])
if sec_lines:
    sec = json.loads(sec_lines[0][5:])
    wanted = {'bad_nonce': 403, 'unknown_type': 400, 'deep_without_consent': 400, 'foreign_host': 400, 'md_address': 400, 'fragment': 400, 'extra_query': 400, 'not_enabled_type': 400, 'get_method': 403, 'tampered_token': 400, 'continued_as_deep': 400, 'other_page': 400, 'bad_nonce_mid_run': 403}
    for key, code in wanted.items():
        expect(f'security: {key} refused with {code}', sec.get(key) == code, sec.get(key))
    outbound = [(w['url'], w['accept']) for w in wire('security')]
    expect('security: only the one valid phase A reached the network', outbound == [('/healthy/', VISIT), ('/healthy.md', MD), ('/healthy/', VISIT)], outbound)

debug = (OUT / 'debug.log').read_text()
expect('no PHP notice from the plugin', 'system-markdown-alternate' not in debug, debug[-800:])

if failures:
    print('FAILED:')
    print('\n'.join(failures))
    sys.exit(1)
print(f'PASS — all expectations met{" (negative control: " + NEGATIVE + ")" if NEGATIVE else ""}')
