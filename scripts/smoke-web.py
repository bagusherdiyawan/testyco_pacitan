"""Isolated HTTP integration smoke: temporary DB, disposable API/web containers.
Covers web login/CSRF, every Filament page per role, and one core operating flow
(intake, order, shipment, receipt, kitchen, shift, sale, refund, reports) over the API.
Deeper domain rules are covered by the Laravel feature tests in apps/api.
Does not seed or modify the normal development database. Requires Docker.
"""
import http.cookiejar
import json
import os
import re
import secrets
import subprocess
import tempfile
import time
import uuid
from datetime import datetime, timedelta, timezone
from html import unescape
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request, build_opener, HTTPCookieProcessor, urlopen

ROOT = Path(__file__).resolve().parents[1]
IMAGE = 'testyco-php:local'
NAME = 'testyco-smoke-' + uuid.uuid4().hex[:10]
PASSWORD = secrets.token_urlsafe(24) + 'Aa7'
PAGES = ['dashboard', 'account', 'stores', 'store-operations', 'partner-openings', 'stock-control', 'pos', 'preorders', 'stock-ledger',
         'batch-expiry', 'receipts', 'stock-minimums', 'consumables', 'erp', 'orders', 'catalog', 'retail-frozen',
         'vouchers', 'reports', 'expenses', 'accounting', 'organizations', 'team', 'inbox', 'governance', 'audit']
created = []


def docker(*args):
    return subprocess.check_output(['docker', *args], text=True, stderr=subprocess.STDOUT, env={**os.environ, 'TEST_PASSWORD': PASSWORD}).strip()


def port(name):
    return int(docker('port', name, '8000/tcp').rsplit(':', 1)[1])


def ready(base):
    deadline = time.monotonic() + 45
    while time.monotonic() < deadline:
        try:
            with urlopen(base + '/up', timeout=2) as response:
                if response.status == 200:
                    return
        except (OSError, TimeoutError):
            time.sleep(.3)
    raise RuntimeError('Service readiness timed out')


def api(base, method, path, body=None, token=None, expected=200):
    headers = {'Accept': 'application/json', 'Content-Type': 'application/json'}
    if token:
        headers['Authorization'] = 'Bearer ' + token
    request = Request(base + '/api/v1/' + path, data=json.dumps(body).encode() if body is not None else None, headers=headers, method=method)
    try:
        response = urlopen(request, timeout=20)
    except HTTPError as error:
        response = error
    with response:
        payload = response.read()
        if response.status != expected:
            raise AssertionError(f'{method} {path}: expected {expected}, got {response.status}; body={payload[:600]!r}')
        return json.loads(payload) if payload else None


def op(**body):
    return {'operation_id': str(uuid.uuid4()), **body}


def web_login(web, email):
    browser = build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()))
    html = browser.open(web + '/login', timeout=30).read().decode()
    csrf = re.search(r'name="_token" value="([^"]+)"', html).group(1)
    response = browser.open(Request(web + '/login', data=urlencode({'_token': csrf, 'email': email, 'password': PASSWORD}).encode()), timeout=30)
    response.read()
    assert response.url.endswith('/dashboard'), f'Web login for {email} ended at {response.url}'
    return browser


def page(browser, web, path):
    """Return (status, html, visible load errors) of a server-rendered Filament page."""
    try:
        response = browser.open(web + '/' + path, timeout=60)
    except HTTPError as error:
        response = error
    with response:
        html = response.read().decode()
        alerts = [' '.join(unescape(re.sub(r'<[^>]+>', ' ', a)).split()) for a in re.findall(r'<div class="ty-alert ty-alert--(?:warn|danger)">(.*?)</div>', html, re.S)]
        return response.status, html, alerts


def visit_all(browser, web, role, tokens):
    results = {}
    for name in PAGES:
        status, html, alerts = page(browser, web, name)
        assert status < 500, f'{role} /{name}: server error {status}'
        for secret in tokens:
            assert secret not in html, f'{role} /{name}: API token leaked into HTML'
        results[name] = (status, alerts)
        print(f'  {role:8} /{name}: {status} {alerts[:2] if alerts else ""}', flush=True)
    return results


try:
    docker('network', 'create', NAME)
    with tempfile.TemporaryDirectory(prefix='testyco-http-') as directory:
        seed = Path(directory) / 'seed.php'
        seed.write_text('''<?php
require '/app/apps/api/vendor/autoload.php';
$app = require '/app/apps/api/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
if (!app()->environment('testing')) throw new RuntimeException('Tests only');
$org = App\\Modules\\Identity\\Infrastructure\\Organization::create(['name'=>'Smoke Pusat','type'=>'center']);
$u = App\\Models\\User::create(['name'=>'Smoke Owner','email'=>'owner@smoke.test','password'=>getenv('TEST_PASSWORD')]);
Illuminate\\Support\\Facades\\DB::table('organization_user')->insert(['organization_id'=>$org->id,'user_id'=>$u->id,'role'=>'owner']);
''')
        common = ['--user', f'{os.getuid()}:{os.getgid()}', '--network', NAME, '-p', '127.0.0.1::8000', '-v', f'{ROOT}:/app', '-e', 'APP_ENV=testing', '-e', 'PRIVATE_STORAGE_PATH=/tmp/private-assets', '-e', 'APP_DEBUG=false', '-e', 'NO_PROXY=api,localhost,127.0.0.1', '-e', 'no_proxy=api,localhost,127.0.0.1']
        api_name = NAME + '-api'
        docker('run', '-d', '--name', api_name, '--network-alias', 'api', *common, '-e', 'DB_DATABASE=/tmp/smoke.sqlite', '-e', 'CACHE_STORE=database', '-e', 'TEST_PASSWORD', '-v', directory + ':/fixtures:ro', '-w', '/app/apps/api', IMAGE, 'sh', '-c', 'touch /tmp/smoke.sqlite && php artisan migrate --force --no-interaction && php /fixtures/seed.php && php artisan serve --host=0.0.0.0 --port=8000 --no-reload')
        created.append(api_name)
        base = 'http://127.0.0.1:' + str(port(api_name))
        ready(base)

        def login(email):
            return api(base, 'POST', 'auth/login', {'email': email, 'password': PASSWORD, 'device_name': 'smoke'})['token']

        # Onboarding and tenant isolation.
        owner = login('owner@smoke.test')
        center = next(o['id'] for o in api(base, 'GET', 'organizations', token=owner)['data'] if o['type'] == 'center')
        org = api(base, 'POST', 'organizations', {'name': 'Smoke Mitra A'}, owner, 201)['data']['id']
        other = api(base, 'POST', 'organizations', {'name': 'Smoke Mitra B'}, owner, 201)['data']['id']
        store = api(base, 'POST', f'organizations/{org}/stores', {'name': 'Smoke Toko A1'}, owner, 201)['data']['id']
        source = api(base, 'POST', f'organizations/{center}/stores', {'name': 'Smoke Gudang'}, owner, 201)['data']['id']

        def member(name, role, stores):
            email = name + '@smoke.test'
            api(base, 'POST', f'organizations/{org}/users', {'name': 'Smoke ' + name.title(), 'email': email, 'password': PASSWORD, 'role': role, 'store_ids': stores}, owner, 201)
            return login(email)

        lead = member('lead', 'partner_lead', [])
        manager = member('manager', 'store_manager', [store])
        cashier = member('cashier', 'cashier', [store])
        product = {'sku': 'AYAM-8', 'name': 'Smoke Dimsum Ayam', 'condition': 'frozen', 'pack_size': 8, 'portion_size': 4, 'retail_price': 3000, 'wholesale_price': 18000}
        local = api(base, 'POST', f'organizations/{org}/products', product, lead, 201)['data']['id']
        supplier = api(base, 'POST', f'organizations/{center}/products', product, owner, 201)['data']['id']
        api(base, 'GET', f'stores/{store}/catalog', token=owner, expected=403)
        api(base, 'GET', f'organizations/{other}/users', token=lead, expected=403)
        assert 'wholesale_price' not in api(base, 'GET', f'stores/{store}/catalog', token=cashier)['data'][0]

        # Warehouse intake, partner order, dispatch and partial physical receipt.
        intake = {'product_id': supplier, 'batch_code': 'SMOKE-BATCH', 'expires_on': '2030-01-01', 'quantity_packs': 20, 'note': 'Physical warehouse receipt'}
        quote = api(base, 'POST', f'stores/{source}/inventory/intakes/preview', intake, owner)['data']
        intake = op(**intake, review_hash=quote['review_hash'])
        batch = api(base, 'POST', f'stores/{source}/inventory/intakes', intake, owner, 201)['data']
        assert api(base, 'POST', f'stores/{source}/inventory/intakes', intake, owner, 201)['data']['id'] == batch['id']
        request = {'delivery_mode': 'pickup', 'lines': [{'supplier_product_id': supplier, 'local_product_id': local, 'quantity_packs': 20}]}
        preview = api(base, 'POST', f'stores/{store}/orders/preview', request, lead)['data']
        order = api(base, 'POST', f'stores/{store}/orders', op(**request, review_hash=preview['review_hash']), lead, 201)['data']
        order = api(base, 'POST', f'orders/{order["id"]}/approve', op(version=order['version']), lead)['data']
        assert order['status'] == 'approved' and order['total_amount'] == 360000
        order = api(base, 'POST', f'orders/{order["id"]}/process', op(version=order['version'], source_store_id=source), owner)['data']
        dispatch = op(version=order['version'], handler='Smoke warehouse', lines=[{'order_line_id': order['lines'][0]['id'], 'allocations': [{'batch_id': batch['id'], 'quantity_packs': 20}]}])
        sent = api(base, 'POST', f'orders/{order["id"]}/shipments', dispatch, owner, 201)['data']
        receipt = op(version=sent['order']['version'], lines=[{'shipment_line_id': sent['shipment']['lines'][0]['id'], 'good_packs': 18, 'damaged_packs': 2, 'condition_note': 'Two damaged packs'}])
        for _ in range(2):  # replay must not double stock
            api(base, 'POST', f'shipments/{sent["shipment"]["id"]}/receive', receipt, lead)

        def stock():
            rows = api(base, 'GET', f'stores/{store}/inventory/batches', token=lead)['data']
            return next(b for b in rows if b['batch_code'] == 'SMOKE-BATCH')

        current = stock()
        assert current['usable_pieces'] == 144 and current['quarantined_pieces'] == 16

        # Partner opening stock: proposed by the lead, credited only after the center approves.
        held = {'product_id': local, 'batch_code': 'SMOKE-OPENING', 'expires_on': '2030-02-01', 'quantity_packs': 2, 'note': 'Already in the freezer'}
        proposal = api(base, 'POST', f'stores/{store}/partner-stock-openings', op(**held), lead, 201)['data']
        api(base, 'POST', f'partner-stock-openings/{proposal["id"]}/approve', op(version=1), lead, 403)
        assert len(api(base, 'GET', f'stores/{store}/inventory/batches', token=lead)['data']) == 1
        api(base, 'POST', f'partner-stock-openings/{proposal["id"]}/approve', op(version=1), owner)
        opening = next(b for b in api(base, 'GET', f'stores/{store}/inventory/batches', token=lead)['data'] if b['batch_code'] == 'SMOKE-OPENING')
        assert opening['usable_pieces'] == 16
        api(base, 'GET', f'stores/{store}/inventory/ledger', token=cashier, expected=403)

        # Kitchen: open a pack, cook with one real loss.
        api(base, 'POST', f'stores/{store}/inventory/processes', op(batch_id=current['id'], expected_revision=current['stock_revision'], kind='open', quantity_packs=1, reason='Open pack'), manager, 201)
        current = stock()
        api(base, 'POST', f'stores/{store}/inventory/processes', op(batch_id=current['id'], expected_revision=current['stock_revision'], kind='cook', input_pieces=6, output_pieces=5, reason='One processing loss'), manager, 201)
        current = stock()
        assert current['usable_pieces'] == 136 and current['opened_pieces'] == 2 and current['ready_pieces'] == 5 and current['waste_pieces'] == 1

        # Cashier shift, cash sale, partial refund, blind close.
        shift = api(base, 'POST', f'stores/{store}/shifts', op(device_name='Smoke terminal', opening_cash=100000), cashier, 201)['data']
        cart = op(shift_id=shift['id'], lines=[{'product_id': local, 'unit': 'piece', 'quantity': 4, 'allocations': [{'batch_id': current['id'], 'bucket': 'ready', 'quantity': 4}]}])
        intent = api(base, 'POST', f'stores/{store}/sales/intents', cart, cashier, 201)['data']
        assert intent['total_amount'] == 12000
        pay = op(payment_method='cash', cash_received=20000)
        paid = api(base, 'POST', f'sales/intents/{intent["id"]}/pay', pay, cashier)['data']
        assert api(base, 'POST', f'sales/intents/{intent["id"]}/pay', pay, cashier)['data']['id'] == paid['id']
        sale = api(base, 'GET', f'sales/{paid["id"]}', token=lead)['data']
        assert sale['total_amount'] == 12000 and sale['change_amount'] == 8000
        shift = api(base, 'GET', f'shifts/{shift["id"]}', token=lead)['data']
        refund = {'version': sale['version'], 'shift_id': shift['id'], 'shift_version': shift['version'], 'stock_disposition': 'quarantine', 'reference': 'SMOKE-REFUND-1', 'reason': 'One returned piece', 'lines': [{'sale_line_id': sale['lines'][0]['id'], 'quantity': 1}]}
        reviewed = api(base, 'POST', f'sales/{sale["id"]}/refunds/preview', refund, lead)['data']
        api(base, 'POST', f'sales/{sale["id"]}/refunds', op(**refund, review_hash=reviewed['review_hash'], verified=True), lead, 201)
        shift = api(base, 'GET', f'shifts/{shift["id"]}', token=lead)['data']
        assert shift['expected_cash'] == 109000, shift['expected_cash']
        assert api(base, 'GET', f'shifts/{shift["id"]}', token=cashier)['data']['expected_cash'] is None
        api(base, 'POST', f'shifts/{shift["id"]}/close', op(version=shift['version'], counted_cash=109000), cashier)

        # Reports, including the cash-flow query that reads refunds.
        today = datetime.now(timezone(timedelta(hours=7))).replace(hour=0, minute=0, second=0, microsecond=0)
        period = urlencode({'from': today.isoformat(), 'to': (today + timedelta(days=1)).isoformat()})
        report = api(base, 'GET', f'organizations/{org}/reports/cash-sales?{period}', token=lead)['data']
        assert report['totals']['transaction_count'] == 1
        flow = {row['id']: row['amount'] for row in api(base, 'GET', f'organizations/{org}/erp/context?section=cash_flow', token=lead)['data']}
        assert flow['CF_POS_CASH'] == 12000 and flow['CF_REFUNDS'] == -3000, flow
        print('PASS: onboarding, tenant isolation, intake/order/shipment/receipt replay, kitchen, shift/sale/refund/close, cash and cash-flow reports', flush=True)

        # Web: CSRF, login and every Filament page per role.
        web_name = NAME + '-web'
        docker('run', '-d', '--name', web_name, *common, '-e', 'APP_ENV=local', '-e', 'API_BASE_URL=http://api:8000', '-w', '/app/apps/web', IMAGE, 'php', 'artisan', 'serve', '--host=0.0.0.0', '--port=8000', '--no-reload')
        created.append(web_name)
        web = 'http://127.0.0.1:' + str(port(web_name))
        ready(web)
        try:
            urlopen(Request(web + '/login', data=b'email=missing%40smoke.test&password=invalid'), timeout=20)
            raise AssertionError('Web accepted a POST without CSRF token')
        except HTTPError as error:
            assert error.code == 419, f'Missing CSRF expected 419, got {error.code}'
        status, html, _ = page(build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar())), web, 'dashboard')
        assert 'name="password"' in html, 'Anonymous visitor must land on the login form'
        tokens = [owner, lead, manager, cashier]
        results = {}
        for role in ['owner', 'lead', 'cashier']:
            print(f'Pacing the {role} web visit for the per-user rate limit.', flush=True)
            browser = web_login(web, role + '@smoke.test')
            results[role] = visit_all(browser, web, role, tokens)
            if role == 'lead':
                for path, needle in [('catalog', 'Smoke Dimsum Ayam'), ('stock-minimums', 'Smoke Dimsum Ayam'), ('store-operations', 'SMOKE-BATCH'), ('receipts', sale['number'])]:
                    status, html, alerts = page(browser, web, path)
                    assert status == 200 and not alerts and needle in html, f'/{path}: status {status}, alerts {alerts}, missing {needle}'
        # Only these pages may show a notice, and only because the role lacks permission.
        restricted = {'owner': set(), 'lead': {'erp'},
                      'cashier': {'partner-openings', 'stock-ledger', 'erp', 'catalog', 'retail-frozen', 'vouchers', 'reports', 'expenses', 'accounting', 'team', 'governance', 'audit'}}
        for role, pages in results.items():
            assert all(status == 200 for status, _ in pages.values()), f'{role}: non-200 page'
            noisy = {name for name, (_, alerts) in pages.items() if alerts}
            assert noisy == restricted[role], f'{role}: unexpected notices {sorted(noisy ^ restricted[role])}'
        print('PASS: web CSRF, owner/lead/cashier login and every Filament page without server errors or token leaks', flush=True)
finally:
    for name in reversed(created):
        subprocess.run(['docker', 'rm', '-f', name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    subprocess.run(['docker', 'network', 'rm', NAME], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
