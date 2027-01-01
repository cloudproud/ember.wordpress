"""Exercise the installed ZIP and decode actual SDK submissions, using only synthetic site data."""
import base64
import json
import os
import re
import socket
import statistics
import subprocess
import sys
import threading
import time
from collections import defaultdict
from pathlib import Path
from queue import Queue

import requests
from google.protobuf.empty_pb2 import Empty
from google.protobuf.unknown_fields import UnknownFieldSet
from opentelemetry.proto.collector.trace.v1.trace_service_pb2 import ExportTraceServiceRequest

from conformance.operations import check_event

run = Path(os.environ['RUN_DIR'])
url = os.environ['URL']
mode = sys.argv[1]
page = '/wp-admin/options-general.php?page=ember-wordpress'
connection_key = sys.stdin.read().strip() if mode == 'cron' else None
ready = threading.Event()
session = requests.Session()
session.trust_env = False
queue = Queue()
orders = set()
address = str(run / 'ember.sock')


def receive():
    Path(address).unlink(missing_ok=True)
    sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
    sock.bind(address)
    os.chmod(address, 0o666)
    ready.set()
    while True:
        queue.put(sock.recv(196609))


# Decode just the envelope fields under test; OTLP itself uses the standard generated types.
def fields(data):
    result = defaultdict(list)
    for field in UnknownFieldSet(Empty.FromString(data)):
        result[field.field_number].append(field.data)
    return result


def protojson(event):
    encodings = ['ENCODING_UNSPECIFIED', 'ENCODING_PAIRS', 'ENCODING_JSON', 'ENCODING_FORM', 'ENCODING_MULTIPART']
    text = lambda message, number: message.get(number, [b''])[0].decode(errors='replace')
    pairs = lambda messages: [{'key': text(p, 1), 'value': text(p, 2)} for p in map(fields, messages)]
    parts = [{'name': text(p, 1), 'sourceWide': p.get(2) == [1], 'encoding': encodings[p.get(3, [0])[0]],
              'pairs': pairs(p.get(4, [])), 'origin': 'ORIGIN_SERVICE' if p.get(8) == [1] else 'ORIGIN_CLIENT'}
             for p in map(fields, event.get(9, []))]
    return {'id': text(event, 1), 'source': text(event, 6), 'operationText': text(event, 7), 'operation': pairs(event.get(19, [])),
            'unmatched': event.get(8) == [1], 'parts': parts, 'traceId': text(event, 3), 'spanId': text(event, 4),
            'request': text(event, 12)}


def request(path, data=None, expected=200):
    response = session.request('POST' if data is not None else 'GET', url + path, data=data,
                               timeout=15, allow_redirects=False)
    if connection_key:
        assert connection_key not in response.text and connection_key not in str(response.headers), 'Credential in response'
    assert response.status_code in (expected if isinstance(expected, tuple) else (expected,)), (path, response.status_code)
    assert not re.search(rb'<b>(?:Fatal error|Warning|Deprecated|Notice)</b>', response.content), path
    return response


def collect():
    events, spans, signals = [], [], []
    while True:
        raw = queue.get(timeout=3)
        assert raw[0] == 1 and len(raw) <= 196608
        packet = fields(raw[1:])
        if 3 in packet:
            signal = fields(packet[3][0])
            signals.append(signal)
            if signal[1] == [2]:
                break
        if 1 in packet:
            event = fields(packet[1][0])
            if event[6] == [b'http']:
                events.append(event)
        if 4 in packet:
            export = ExportTraceServiceRequest.FromString(packet[4][0])
            for resource in export.resource_spans:
                for scope in resource.scope_spans:
                    spans.extend(scope.spans)
    return events, spans, signals


def job(*command):
    subprocess.run(['docker', 'compose', '-f', 'tests/compose.yml', 'run', '-T', '--rm', '--no-deps', 'cli', *command],
                   check=True, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL)
    events, spans, _ = collect()
    assert not events and not any(b'private-example' in s.SerializeToString() for s in spans)
    root, = [s for s in spans if not s.parent_span_id]
    assert root.kind == 1 and all(s is root or s.parent_span_id == root.span_id for s in spans)
    assert attributes(root) == {'ember.job': 'wp-cron'}
    return spans


def permalinks(structure):
    subprocess.run(['docker', 'compose', '-f', 'tests/compose.yml', 'run', '-T', '--rm', '--no-deps', 'cli', 'rewrite', 'structure', structure],
                   check=True, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL)


def trace(path, route=None, data=None, expected=200, required=(), missed=False):
    response = request(path, data, expected)
    events, spans, signals = collect()
    assert len(events) == 1 and [s[1][0] for s in signals].count(1) == 1, path
    event = events[0]
    if os.getenv('SENSOR') != 'extension':
        broken = check_event(protojson(event))
        assert not broken, (path, 'breaks the operation standard', broken)
        orders.add(dict((p[1][0], p[2][0]) for p in map(fields, event[21])).get(b'http.headers'))
        assert len(orders) == 1 and None not in orders, (path, 'one client, one order of headers', orders)
        assert 0 < event[22][0] < 15e6, (path, 'duration', event[22])
    key = event[12][0]
    assert all(s[2] == [key] for s in signals), path
    assert any(s[1] == [3] and s[3][0] > 0 and s[4] == [b'db:3306'] for s in signals), 'missing DB binding'
    roots = [s for s in spans if s.kind == 2]
    assert len(roots) == 1 and len(spans) <= 512, (path, len(roots), len(spans))
    root = roots[0]
    assert root.trace_id.hex().encode() == key and not root.parent_span_id
    assert all(s.trace_id == root.trace_id and (s is root or s.parent_span_id == root.span_id) for s in spans)
    assert all(s.end_time_unix_nano >= s.start_time_unix_nano > 0 for s in spans)
    attrs = {a.key: a.value.string_value for a in root.attributes}
    assert attrs['http.request.method'] == response.request.method
    if route:
        assert attrs['http.route'] == route, (path, attrs['http.route'])
        if os.getenv('SENSOR') != 'extension':
            # A router miss goes by its path. Everything else names the event and its trace alike.
            named = path.split('?')[0] if missed else route
            operation = [(p[1][0], p[2][0]) for p in map(fields, event[19])]
            assert operation == [(b'method', response.request.method.encode()), (b'route', named.encode())], (path, operation)
            assert event[8] == ([1] if missed else []), (path, 'unmatched', event[8])
    names = {s.name for s in spans}
    assert set(required) <= names, (path, set(required) - names, names)
    assert not any(b'private-example' in s.SerializeToString() for s in spans)
    assert key not in response.content and key.decode() not in str(response.headers)
    return response, event, spans


def attributes(span):
    return {a.key: a.value.string_value or a.value.int_value for a in span.attributes}


def access(event):
    """Event.access as the SDK sent it: the person, (text, count, rows) per statement, claims, whether something was left out."""
    if not event[23]:
        return None
    # Of a Cell only the field of its value is there: a boolean or a text, and none is NULL.
    cell = lambda data: next((bool(v[0]) if n == 1 else v[0].decode() for n, v in fields(data).items()), None)
    def rows(message):
        table = fields(message)
        columns, cells = [c.decode() for c in table[1]], [cell(c) for c in table[2]]
        return [dict(zip(columns, cells[i:i + len(columns)])) for i in range(0, len(cells), len(columns))]
    message = fields(event[23][0])
    person, = rows(message[1][0])
    statements = []
    for statement in map(fields, message[2]):
        assert statement[2] == [1] and not statement[3], 'MySQL, without bindings'
        statements.append((statement[1][0].decode(), statement.get(5, [0])[0], rows(statement[6][0]) if statement[6] else []))
    claims = [(c[1][0].decode(), c[2] == [1], c[3][0].decode() if c[3] else '') for c in map(fields, message[3])]
    return person, statements, claims, message[4] == [1]


def rest_nonce():
    return trace('/?fixture=nonce&action=wp_rest')[0].text


def who_may_do_what():
    """A subscriber's requests, below WordPress's own checks."""
    multisite = os.getenv('MULTISITE') == '1'
    session.cookies.clear()
    _, event, _ = trace('/')
    assert not event[11] and access(event) is None, 'a visitor'
    _, event, _ = login('reader')
    assert access(event)[0]['role'] == 'subscriber', 'a login names the person'
    _, event, _ = trace('/?fixture=access')
    assert event[11] == [b'wp:user:2'] and b'private-example' not in event[23][0]
    person, statements, claims, partial = access(event)
    expected = {'ID': '2', 'user_login': 'reader', 'role': 'subscriber', 'user_nicename': 'reader', 'user_url': '', 'user_status': '0', 'display_name': 'reader'}
    if multisite:
        expected |= {'spam': '0', 'deleted': '0', 'super_admin': False}
    assert person == expected and partial, (person, 'two columns named ID')
    texts = [text for text, _, _ in statements]
    first = {'ID': '1', 'post_author': '1', 'post_title': '\u2026'}
    wanted = [
        *((f'/* {form} */', 1, [first]) for form in ('OBJECT', 'OBJECT_K', 'ARRAY_A', 'ARRAY_N')),
        ('/* row */', 1, [first | {'post_title': 'changed'}]),  # the code's own change to the row object
        ('COUNT(*)', 1, None),
        ('LIMIT 20', 20, None),
        ('SELECT * FROM wp_posts WHERE ID = 1', 1, None),
        ('wp_posts p JOIN wp_users', 1, []),  # two columns named ID
        ('user_id IN (1)', None, None),
        ('user_id = 2 OR', None, None),
        ("AS none FROM wp_comments WHERE user_id = '2'", 0, []),
        ("wp_options", 1, None),
        ("INSERT INTO `wp_postmeta`", 1, None),
        ("UPDATE `wp_postmeta` SET `meta_value` = 'draft'", 1, []),
        ('AS amount', 1, [{'amount': '\u2026'}]),
        ('REPLACE INTO `wp_postmeta`', 2, None),
        ('/* fixture */ UPDATE', 1, []),
        ('DELETE FROM `wp_postmeta`', 1, []),
        ("<> 'caf\u00e9'", 1, [{'comment_ID': '1'}]),
        ('LIMIT 2', 2, None),
    ]
    start = next(i for i, text in enumerate(texts) if '/* OBJECT */' in text)
    found = statements[start:start + len(wanted)]
    for left_out in ('elsewhere', 'flushed', 'missing', 'FOUND_ROWS', 'wp_terms', 'sessions', 'blogname', 'ID = 0', 'AS mine'):
        assert not any(left_out in text for text in texts), left_out
    for (part, count, rows), (text, given, got) in zip(wanted, found):
        assert part in text and (count is None or given == count) and (rows is None or got == rows), (part, count, rows, text, given, got)
    results = dict(zip((part for part, _, _ in wanted), (rows for _, _, rows in found)))
    assert len(results['LIMIT 20']) == 12 and len(results['LIMIT 2']) == 2
    assert list(results['COUNT(*)'][0]) == ['posts']
    post, = results['SELECT * FROM wp_posts WHERE ID = 1']
    assert len(post) == 23 and 'filter' not in post and post['post_status'] == 'publish'
    meta, = results['INSERT INTO `wp_postmeta`']
    assert int(meta['id']) > 0 and results['REPLACE INTO `wp_postmeta`'] == [meta]
    assert "VALUES (1, 'fixture', '\u2026')" in next(t for t in texts if t.startswith('INSERT INTO `wp_postmeta`'))
    assert next(t for t in texts if 'wp_options' in t).startswith(('UPDATE', 'INSERT'))
    assert not any('user_pass' in t for t in texts[start:])
    for claim in (('edit_posts', False, ''), ('edit_post', False, 'wp_posts'), ('read_post', True, 'wp_posts'),
                  ('edit_user', True, 'wp_users'), ('edit_comment', False, 'wp_comments')):
        assert claims.count(claim) == 1, (claim, claims)
    assert not any(name == 'activate_plugins' for name, _, _ in claims), 'a question about somebody else'

    # Their password under the name of another column of theirs, by a statement of which nothing else is read.
    response, event, _ = trace('/?fixture=with')
    assert response.text == '1' and b'user_nicename' in event[23][0]
    assert any(text.startswith('WITH known') and count == 1 and rows for text, count, rows in access(event)[1]), access(event)[1]
    response, _, _ = trace('/?fixture=observed', data={'access': base64.b64encode(event[23][0]).decode()})
    traits = [fields(trait)[1][0] for trait in fields(fields(bytes.fromhex(response.text))[24][0])[1]]
    assert b'user_login' in traits and b'user_nicename' not in traits, traits

    # A post of somebody else through the REST API, then their own role through a form without a check.
    session.headers['X-WP-Nonce'] = rest_nonce()
    _, event, _ = trace('/?rest_route=/wp/v2/posts/1', '/wp-json/wp/v2/posts/{id}')
    person, statements, claims, _ = access(event)
    assert person['ID'] == '2' and any(rows and rows[0].get('ID') == '1' and rows[0]['post_author'] == '1' for _, _, rows in statements)
    del session.headers['X-WP-Nonce']
    _, event, _ = trace('/?fixture=promote', data={'role': 'contributor'})
    person, statements, _, _ = access(event)
    assert person['role'] == 'subscriber', 'who they were when they came in'
    assert not any('FROM wp_usermeta WHERE user_id IN (2)' in text for text, _, _ in statements)
    assert any(text.startswith('UPDATE `wp_usermeta`') and count == 1 for text, count, _ in statements)
    _, event, _ = trace('/?fixture=promote', data={'role': 'subscriber'})
    assert access(event)[0]['role'] == 'contributor'

    _, event, _ = trace('/wp-cron.php', '/wp-cron.php')
    assert access(event) is None, 'a cron run is nobody\'s request'
    off = run / 'access'
    off.touch()
    _, event, _ = trace('/?fixture=access')
    assert event[11] == [b'wp:user:2'] and access(event) is None, 'EMBER_ACCESS leaves the user'
    off.unlink()
    assert access(trace('/')[1]) is not None
    trace('/wp-login.php?action=logout', '/wp-login.php', expected=403)
    session.cookies.clear()


def bench():
    timings, peaks = [], []
    for _ in range(13):
        start = time.perf_counter_ns()
        peaks.append(int(request('/?fixture=bench').text))
        timings.append((time.perf_counter_ns() - start) / 1e6)
    print(mode, 'median of 10 warm requests: %.2f ms, %d peak PHP bytes' % (
        statistics.median(timings[3:]), statistics.median(peaks[3:])), flush=True)


def login(user='operator'):
    trace('/wp-login.php', '/wp-login.php')
    return trace('/wp-login.php', '/wp-login.php', {'log': user, 'pwd': os.environ['WP_PASSWORD'],
                 'wp-submit': 'Log In', 'testcookie': '1'}, 302, ['wordpress.login.success'])


def form_nonce(html, field):
    form = next(f for f in re.findall(r'<form\b.*?</form>', html, re.S)
                if re.search(rf'''name=["']{field}["']''', f))
    return re.search(r'name="_wpnonce" value="([^"]+)"', form)[1]


def cron_state(phase):
    subprocess.run(['docker', 'compose', '-f', 'tests/compose.yml', 'run', '-T', '--rm', '--no-deps',
                    'cli', 'eval-file', '/fixtures/cron.php', phase], check=True, stdin=subprocess.DEVNULL)


def manage(html, operation, **values):
    form_id = 'ember-disconnect' if operation == 'disconnect' else 'ember-connection'
    form = next(f for f in re.findall(r'<form\b.*?</form>', html, re.S) if f'id="{form_id}"' in f)
    assert all(f'name="{name}"' in form for name in values)
    data = {'action': 'ember_connection', '_wpnonce': form_nonce(form, 'operation'), 'operation': operation, **values}
    result = request('/wp-admin/admin-post.php', data, (302, 303))
    location = result.headers['Location']
    assert location.startswith(url + page)
    if operation == 'connect':
        assert 'ember_result=connected' in location
    elif operation == 'schedule':
        cron_state(values['scheduler'])
    return request(location[len(url):]).text


def signature(response):
    return [response.status_code, response.headers['Content-Type'], response.headers['X-Example'], response.text]


baseline = run / 'baseline.json'
if mode == 'baseline':
    bench()
    baseline.write_text(json.dumps(signature(request('/?fixture=baseline', expected=202))))
    sys.exit()

if mode == 'active':
    # Missing and saturated agent sockets must not change response content, headers or status.
    expected = json.loads(baseline.read_text())
    assert signature(request('/?fixture=baseline', expected=202)) == expected
    with socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM) as full:
        full.bind(address)
        os.chmod(address, 0o666)
        full.setblocking(False)
        try:
            while True:
                full.sendto(b'full', address)
        except BlockingIOError:
            pass
        assert signature(request('/?fixture=baseline', expected=202)) == expected

threading.Thread(target=receive, daemon=True).start()
assert ready.wait(2)

if mode in ('pure', 'acknowledged', 'cron'):
    config = run / 'queue-dir'
    expected = json.loads(baseline.read_text())
    if mode == 'pure':
        for directory in ('', 'relative', '/tmp/not-prepared'):
            config.write_text(directory)
            assert signature(request('/?fixture=baseline', expected=202)) == expected
        config.write_text('/tmp/queue')
        assert signature(request('/?fixture=baseline', expected=202)) == expected
        request('/?s=private-example')
    request('/wp-login.php')
    request('/wp-login.php', {'log': 'operator', 'pwd': os.environ['WP_PASSWORD'],
                             'wp-submit': 'Log In', 'testcookie': '1'}, 302)
    if mode == 'cron':
        assert connection_key.startswith('emberkey1_')
        settings = request(page).text
        assert 'WP-Cron' in settings and 'External scheduler' in settings
        assert re.search(r'<option value="wp"\s+selected=', settings)
        invalid = {'action': 'ember_connection', 'operation': 'connect', 'service': 'shop',
                   'connection_key': 'emberkey1_invalid', '_wpnonce': 'invalid'}
        request('/wp-admin/admin-post.php', invalid, 403)
        invalid['_wpnonce'] = form_nonce(settings, 'operation')
        assert 'ember_result=prepare-error' in request('/wp-admin/admin-post.php', invalid, 303).headers['Location']
        cron_state('absent')
        credentials = {'service': 'shop', 'connection_key': connection_key}
        settings = manage(settings, 'connect', **credentials)
        assert signature(request('/?fixture=baseline', expected=202)) == expected
        request('/?s=private-example')
        result = request(page, {'_wpnonce': form_nonce(settings, 'ember_probe'), 'ember_probe': '1'}).text
        assert 'Ember queued a test span locally' in result and 'Ember last acknowledged a batch' not in result
        assert 'Automatic WP-Cron is disabled' in result
        # Core's own jobs are captured, for the next drain. A run that only drains is not, so the queue ends empty.
        request('/wp-cron.php')
        cron_state('due')
        # Invalid redaction stops the drain before it takes anything from the queue, not the site.
        rules = run / 'redact'
        rules.write_text('!')
        request('/wp-cron.php')
        assert 'check EMBER_REDACT' in request(page).text
        assert signature(request('/?fixture=baseline', expected=202)) == expected
        rules.write_text('query.s, header.referer')
        cron_state('due')
        request('/wp-cron.php')
        cron_state('drained')
        # The schedule POST must leave the drained queue empty, before the next admin GET.
        settings = manage(result, 'schedule', scheduler='external')
        assert 'vendor/bin/ember-php' in settings and 'connection.key' in settings and 'drain' in settings
        assert 'query.s, header.referer' in settings and 'check EMBER_REDACT' not in settings
        settings = manage(settings, 'schedule', scheduler='wp')
        assert ('Ember last acknowledged a batch' in settings) == bool(os.getenv('EMBER_RECEIVER'))
        if os.getenv('MULTISITE') == '1':
            other = request('/second' + page).text
            assert 'ember-disconnect' not in other and 'name="connection_key"' not in other
        cron_state('saturated')
        settings = request(page).text
        assert 'queue is nearly full' in settings and 'at least ten minutes' in settings
        assert signature(request('/?fixture=baseline', expected=202)) == expected
        settings = manage(settings, 'disconnect', confirm='1')
        cron_state('absent')
        # Leave a fresh live connection for deactivation, reactivation and uninstall.
        manage(settings, 'connect', **credentials)
        print('Passed:', mode, os.environ['WP_IMAGE'])
        sys.exit()
    if mode == 'pure':
        config.write_text('/tmp/not-prepared')
        assert 'could not queue activity' in request(page).text
        config.write_text('/tmp/queue')
    settings = request(page)
    assert 'Scheduled PHP worker' in settings.text
    nonce = form_nonce(settings.text, 'ember_probe')
    result = request(page, {'_wpnonce': nonce, 'ember_probe': '1'}).text
    assert 'queued a test span locally' in result and '/tmp/queue' not in result
    assert ('last acknowledged a batch' in result) == (mode == 'acknowledged')
    assert ('No delivery confirmation' in result) == (mode == 'pure')
    assert queue.empty(), 'PHP queue must never fall back to the listening agent'
    print('Passed:', mode, os.environ['WP_IMAGE'])
    sys.exit()

if mode == 'active':
    response, event, spans = trace('/?fixture=baseline', expected=202)
    assert signature(response) == expected
    trace('/', '/', required=['wordpress.main_query', 'wordpress.template'])
    trace('/?s=private-example', '/search')
    trace('/?rest_route=/wp/v2/posts/1', '/wp-json/wp/v2/posts/{id}', expected=(200, 404), required=['wordpress.rest.callback'])
    trace('/?rest_route=/private-example/98765', '/wp-json/{route}', expected=404, missed=True)
    trace('/?rest_route=/fixture/v1/items/private-example', '/wp-json/fixture/v1/items/{item}{*}', expected=401)
    trace('/?p=98765', '/404', expected=404)
    # The rules of pages and top-level posts match any path, so a scan would be one route.
    for structure in ('/%postname%/', '/%year%/%postname%/'):
        permalinks(structure)
        for path in ('/backup.zip', '/old/.env', '/a/b/c/d'):
            trace(path, '/404', expected=404, missed=True)
        # On a network the main site's own rules start with /blog.
        trace(('/blog' if os.getenv('MULTISITE') == '1' else '') + '/author/nobody/', '/404', expected=404)
        trace('/wp-json/private-example', '/wp-json/{route}', expected=404, missed=True)
    permalinks('')
    trace('/xmlrpc.php', '/xmlrpc.php', '<methodCall/>')
    trace('/wp-admin/admin-ajax.php', '/wp-admin/admin-ajax.php', expected=400, required=['wordpress.ajax'])
    trace('/wp-admin/admin-ajax.php?action=private-example', '/wp-admin/admin-ajax.php', expected=400)
    trace('/wp-admin/admin-ajax.php', '/wp-admin/admin-ajax.php:fixture_refresh', {'action': 'fixture_refresh'})
    _, _, spans = trace('/?fixture=queries')
    database = {'db.system.name': 'mariadb', 'server.address': 'db', 'server.port': 3306, 'db.namespace': 'wordpress'}
    queries = [(attributes(s), s.status.code) for s in spans if s.name == 'wordpress.db']
    assert all(s.kind == 3 and s.end_time_unix_nano == s.start_time_unix_nano for s in spans if s.name == 'wordpress.db')
    connection_ids = {a['db.connection.id'] for a, _ in queries if 'db.connection.id' in a}
    assert len(connection_ids) == 1 and int(next(iter(connection_ids))) > 0
    database['db.connection.id'] = connection_ids.pop()
    select = database | {'db.operation.name': 'SELECT'}
    assert queries.count((select | {'db.query.template': 'SELECT ?', 'db.response.returned_rows': 1}, 0)) >= 40, queries
    assert (select | {'db.query.template': 'SELECT ? AS label WHERE ? = ?', 'db.response.returned_rows': 0}, 0) in queries, queries
    assert any(a.get('db.operation.name') == 'DELETE' and a.get('db.response.affected_rows') == 0 for a, _ in queries)
    assert (database | {'db.operation.name': 'INSERT', 'db.query.template': 'INSERT INTO missing(name) VALUES(?)'}, 2) in queries, queries
    # Another wpdb can serve another host: no address, and its failure is not visible.
    assert ({'db.system.name': 'mariadb', 'db.operation.name': 'DELETE', 'db.query.template': 'DELETE FROM missing_elsewhere'}, 0) in queries, queries
    hooks = ['wordpress.cron.fixture_sync', 'wordpress.cron.fixture_export_{id}']
    trace('/?fixture=schedule')
    trace('/wp-cron.php', '/wp-cron.php', required=['wordpress.cron', *hooks])
    if not os.getenv('SENSOR'):  # The CLI container has no prepended client or extension.
        trace('/?fixture=schedule')
        spans = job('cron', 'event', 'run', 'fixture_sync', 'fixture_export_48213')
        assert set(hooks) <= {s.name for s in spans}
        assert [attributes(s).get('db.operation.name') for s in spans].count('DELETE') >= 2
    _, _, spans = trace('/?fixture=failure', expected=503)
    assert next(s for s in spans if s.kind == 2).status.code == 2
    _, _, spans = trace('/?fixture=limit')
    assert len(spans) == 512
    _, _, spans = trace('/?fixture=loop')
    # Statements leave room for what the request does after them.
    assert len([s for s in spans if s.name == 'wordpress.db']) > 400 and len(spans) < 512
    _, _, spans = trace('/?fixture=nested', required=['wordpress.http'])
    outbound = [s for s in spans if s.name == 'wordpress.http']
    assert len(outbound) == 1 and outbound[0].kind == 3 and outbound[0].status.code == 0
    assert attributes(outbound[0]) == {'http.request.method': 'GET', 'url.scheme': 'http', 'server.address': 'web'}
    _, event, spans = trace('/wp-login.php', '/wp-login.php', {'log': 'private-example', 'pwd': 'private-example'},
                            required=['wordpress.login.failed'])
    assert not event[11] and not any(fields(part)[5] for part in event[9] if fields(part)[1] == [b'body'])
    assert any(s.name == 'wordpress.login.failed' and s.status.code == 2 for s in spans)
    if os.getenv('SENSOR') != 'extension':
        who_may_do_what()
    login()
    response, event, _ = trace(page, '/wp-admin/options-general.php', required=['wordpress.admin'])
    probe = form_nonce(response.text, 'ember_probe')
    settings = form_nonce(response.text, 'option_page')
    response, _, _ = trace(page, data={'_wpnonce': probe, 'ember_probe': '1'}, required=['wordpress.connection.test'])
    assert 'accepted a test span locally' in response.text
    assert ('compares who is signed in' in response.text) == (os.getenv('SENSOR') != 'extension')
    assert event[11] == [b'wp:user:1'], 'a new install names the user'
    (run / 'access').touch()
    response, event, _ = trace(page)
    (run / 'access').unlink()
    if os.getenv('SENSOR') != 'extension':
        assert 'turns it off (EMBER_ACCESS)' in response.text and not event[23]
    trace('/wp-admin/options.php', data={'option_page': 'ember-wordpress', 'action': 'update', '_wpnonce': settings,
          '_wp_http_referer': page, 'ember_wordpress[enabled]': '1', 'ember_wordpress[principal]': '1'}, expected=302)
    _, event, spans = trace('/?fixture=nested')
    assert event[11] == [b'wp:user:1'] and event[23] and not any(s.name == 'wordpress.http' for s in spans)
    trace('/wp-admin/options.php', data={'option_page': 'ember-wordpress', 'action': 'update', '_wpnonce': settings,
          '_wp_http_referer': page, 'ember_wordpress[enabled]': '1'}, expected=302)
    _, event, _ = trace('/?fixture=access')
    assert not event[11] and not event[23], 'the setting for users turns all of it off'
    assert 'setting that names the signed-in user is off' in trace(page)[0].text
    if os.getenv('MULTISITE') == '1':
        _, event, _ = trace('/second/', '/')
        assert event[11] == [b'wp:user:1'], 'network activation must preserve per-site settings'
        assert access(event)[0]['super_admin'] is True
    session.cookies.clear()
    bench()
elif mode == 'commerce':
    catalog = json.loads((run / 'catalog.json').read_text())
    product = catalog['product']
    trace(f'/?post_type=product&p={product}', '/product/{slug}', expected=(200, 301))
    trace(f'/?page_id={catalog["cart"]}', '/cart', expected=(200, 301))
    trace(f'/?page_id={catalog["checkout"]}', '/checkout', expected=(200, 301, 302))
    trace('/?rest_route=/wc/store/v1/cart', '/wp-json/wc/store/v1/cart')
    trace('/?wc-ajax=get_refreshed_fragments', '/wc-ajax:get_refreshed_fragments')
    trace('/?wc-ajax=add_to_cart', '/cart', {'product_id': product, 'quantity': 1}, required=['woocommerce.cart.add'])
    login()
    nonce, _, _ = trace('/?fixture=nonce')
    response, _, _ = trace('/?fixture=commerce', data={'_wpnonce': nonce.text}, required=[
        'woocommerce.order.save', 'woocommerce.order.create', 'woocommerce.order.status_changed',
        'woocommerce.payment.complete', 'woocommerce.refund.start', 'woocommerce.order.refunded'])
    assert response.text == 'refunded'
elif mode == 'cache':
    first = request('/')
    second = request('/')
    assert 'WP-Super-Cache' in second.text or 'WP-Super-Cache' in str(second.headers), 'cache did not serve a page'
    assert first.status_code == second.status_code and '<title>' in second.text
print('Passed:', mode, os.environ['WP_IMAGE'], os.getenv('SENSOR') or 'SDK')
