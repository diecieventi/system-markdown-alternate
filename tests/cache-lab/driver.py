"""Drives the Cache Check over admin-ajax exactly as the Diagnostics tab does.

Runs inside the lab network (python:3.13-alpine, --network container:<wp>).
Usage:  driver.py check <slug> <standard|deep>
        driver.py security
Prints one JSON line per result.
"""
import json
import re
import sys
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, build_opener

BASE = 'http://127.0.0.1:18095'
OPENER = build_opener(HTTPCookieProcessor())


def req(path, **fields):
    data = urlencode(fields).encode() if fields else None
    return OPENER.open(BASE + path, data, timeout=40).read().decode()


def login():
    req('/wp-login.php')
    req('/wp-login.php', log='lab', pwd='lab-local-only', testcookie=1)
    page = req('/wp-admin/options-general.php?page=sysmda-settings')
    match = re.search(r'var sysmdaCacheCheck = (\{.*?\});', page)
    assert match, 'Diagnostics script data missing from the settings page'
    data = json.loads(match.group(1))
    assert 'id="sysmda-tab-sysmda_diagnostics"' in page, 'Diagnostics tab link missing'
    # The panel is outside the settings form.
    form_end = page.index('</form>')
    assert page.index('id="sysmda-panel-sysmda_diagnostics"') > form_end, 'Diagnostics panel inside the form'
    return data['nonce']


def ajax(**fields):
    try:
        return 200, json.loads(req('/wp-admin/admin-ajax.php', **fields))
    except HTTPError as error:
        body = error.read().decode()
        try:
            return error.code, json.loads(body)
        except ValueError:
            return error.code, body


def run(nonce, slug, kind, consent='yes'):
    fields = dict(action='sysmda_cache_check', nonce=nonce, type=kind, url=BASE + '/' + slug + '/', consent=consent if kind == 'deep' else '', token='')
    phases = []
    for _ in range(4):
        code, body = ajax(**fields)
        assert code == 200 and body.get('success'), (slug, kind, code, body)
        data = body['data']
        phases.append(data['phase'])
        if data['finished']:
            data['phases'] = phases
            return data
        fields['token'] = data['continuation']
    raise AssertionError('too many phases')


def security(nonce):
    """Every rejection must happen before any outbound request.

    Uses /healthy/ for one valid phase A (3 requests), then tampers with its
    continuation; the host then counts /healthy/ requests in the codec log.
    """
    out = {}
    url = BASE + '/healthy/'
    base = dict(action='sysmda_cache_check', nonce=nonce, type='standard', url=url, consent='', token='')

    out['bad_nonce'] = ajax(**(base | {'nonce': 'bad'}))[0]
    out['unknown_type'] = ajax(**(base | {'type': 'other'}))[0]
    out['deep_without_consent'] = ajax(**(base | {'type': 'deep'}))[0]
    out['foreign_host'] = ajax(**(base | {'url': 'http://example.org/healthy/'}))[0]
    out['md_address'] = ajax(**(base | {'url': BASE + '/healthy.md'}))[0]
    out['fragment'] = ajax(**(base | {'url': url + '#x'}))[0]
    out['extra_query'] = ajax(**(base | {'url': url + '?utm=1'}))[0]
    out['not_enabled_type'] = ajax(**(base | {'url': BASE + '/hello-world/'}))[0]
    # GET is refused too.
    try:
        OPENER.open(BASE + '/wp-admin/admin-ajax.php?' + urlencode(base), timeout=20).read()
        out['get_method'] = 200
    except HTTPError as error:
        out['get_method'] = error.code

    code, body = ajax(**base)
    assert code == 200 and body['success'] and not body['data']['finished'], body
    token = body['data']['continuation']
    out['phase_a_steps'] = sorted(body['data']['rows'].keys())

    out['tampered_token'] = ajax(**(base | {'token': 'x' + token}))[0]
    out['continued_as_deep'] = ajax(**(base | {'token': token, 'type': 'deep', 'consent': 'yes'}))[0]
    out['other_page'] = ajax(**(base | {'token': token, 'url': BASE + '/masked/'}))[0]
    out['bad_nonce_mid_run'] = ajax(**(base | {'token': token, 'nonce': 'bad'}))[0]
    return out


def main():
    nonce = login()
    if sys.argv[1] == 'check':
        print('JSON ' + json.dumps(run(nonce, sys.argv[2], sys.argv[3]), separators=(',', ':')))
    elif sys.argv[1] == 'security':
        print('JSON ' + json.dumps(security(nonce), separators=(',', ':')))


main()
