"""
Runtime check of the Content-Security-Policy against a real database and web server (runs in CI, see verify.yml).

Starts `php -S`, signs in as an owner and as a member, crawls every page reachable by links (plus a few seeds), and for
every HTML response checks it against ITS OWN header, the way a browser would:

  - the header is present exactly once and has a nonce
  - every inline <script> carries that same nonce (so it would run under enforcement)
  - no inline event handlers, no javascript: URLs
  - no <script src>, <iframe src> or <form action> pointing off this site
  - nonces differ between responses

Then it tests POST /csp-report (204, one clean log line, no query string or script text, 405 on GET, rate limit) and the
three modes (report-only / enforce / off).

Needs: an empty MariaDB database `engage`, PHP 8.2+, `pip install requests`, then `php tests/e2e/setup.php` to write a
throwaway includes/config.php and load the schema and accounts. Run: python3 tests/e2e/csp_crawl.py
"""
import os, re, subprocess, sys, time
from html.parser import HTMLParser
from urllib.parse import urlparse, urljoin
import requests

REPO = os.environ.get('REPO', os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
BASE = 'http://127.0.0.1:8000'
CFG = REPO + '/includes/config.php'
LOG = REPO + '/app_errors.log'

# SEED: an owner owner@example.org / OwnerPass123 (two_factor_required=false in config.php for this run),
#       a member A00000001 / MemberPass123!, and an event with id 1.
OWNER = ('owner@example.org', 'OwnerPass123')
MEMBER = ('A00000001', 'MemberPass123!')

ok = bad = 0
def T(name, cond, extra=''):
    global ok, bad
    if cond: ok += 1
    else:
        bad += 1; print('FAIL:', name, str(extra)[:300])

def sql(q):
    return subprocess.run(['mysql', 'engage', '-N', '-B', '-e', q], capture_output=True, text=True).stdout.strip()

class Scan(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.inline_scripts = []   # nonce or None
        self.ext_scripts = []; self.handlers = []; self.jsurls = []; self.frames = []; self.actions = []
        self.links = []; self._in = False
    def handle_starttag(self, tag, attrs):
        a = dict((k.lower(), v) for k, v in attrs)
        for k, v in a.items():
            if k.startswith('on') and len(k) > 2: self.handlers.append((tag, k))
            if k in ('href', 'src', 'action', 'formaction') and v and v.strip().lower().startswith('javascript:'): self.jsurls.append((tag, k))
        if tag == 'script':
            if a.get('src'): self.ext_scripts.append(a['src'])
            elif 'json' in (a.get('type') or ''): pass
            else: self.inline_scripts.append(a.get('nonce'))
        elif tag in ('iframe', 'frame', 'embed', 'object') and (a.get('src') or a.get('data')): self.frames.append(a.get('src') or a.get('data'))
        elif tag == 'form' and a.get('action'): self.actions.append(a['action'])
        elif tag == 'a' and a.get('href'): self.links.append(a['href'])

def same_site(u):
    p = urlparse(u)
    return p.scheme in ('', 'http') and p.netloc in ('', '127.0.0.1:8000')

class Client:
    def __init__(self): self.s = requests.Session()
    def get(self, path): return self.s.get(BASE + path, allow_redirects=False, timeout=20)
    def post(self, path, data=None, **kw): return self.s.post(BASE + path, data=data, allow_redirects=False, timeout=20, **kw)

def csrf(html):
    m = re.search(r'name="csrf_token" value="([^"]+)"', html); return m.group(1) if m else ''

def header_values(r, name):
    # requests folds repeated headers with ", " in .headers; use the raw urllib3 headers to count them
    return r.raw.headers.getlist(name) if hasattr(r.raw.headers, 'getlist') else [r.headers[name]] if name in r.headers else []

seen_nonces = set(); stats = dict(pages=0, scripts=0, nonresponse=0)

def check_page(label, path, r):
    ct = r.headers.get('Content-Type', '')
    if 'text/html' not in ct: return None
    hdr = header_values(r, 'Content-Security-Policy-Report-Only') + header_values(r, 'Content-Security-Policy')
    if len(hdr) != 1:
        T(f'{label} {path}: exactly one CSP header', False, hdr); return None
    m = re.search(r"script-src 'self' 'nonce-([A-Za-z0-9_-]+)'", hdr[0])
    if not m:
        T(f'{label} {path}: script-src has a nonce', False, hdr[0]); return None
    nonce = m.group(1)
    sc = Scan(); sc.feed(r.text)
    stats['pages'] += 1; stats['scripts'] += len(sc.inline_scripts)
    bad_scripts = [n for n in sc.inline_scripts if n != nonce]
    T(f'{label} {path}: every inline script has THIS response\'s nonce ({len(sc.inline_scripts)} scripts)', not bad_scripts, bad_scripts[:3])
    T(f'{label} {path}: no inline handlers', not sc.handlers, sc.handlers[:3])
    T(f'{label} {path}: no javascript: URLs', not sc.jsurls, sc.jsurls[:3])
    T(f'{label} {path}: scripts come from this site', all(same_site(u) for u in sc.ext_scripts), sc.ext_scripts)
    T(f'{label} {path}: frames are this site', all(same_site(u) for u in sc.frames), sc.frames)
    T(f'{label} {path}: forms post to this site', all(same_site(u) or u.startswith('#') for u in sc.actions), sc.actions)
    return nonce, sc

SKIP = re.compile(r'(logout|/file\b|/csp-report|\.pdf|/pdf\b|\.csv|download|export|format=|/track\?|delete|remove|cancel|\.png|\.jpg|\.svg|/assets/)', re.I)

def crawl(label, client, seeds, cap=250):
    queue = list(seeds); done = set(); n = 0
    while queue and n < cap:
        path = queue.pop(0)
        if path in done or SKIP.search(path): continue
        done.add(path)
        try: r = client.get(path)
        except Exception as e:
            T(f'{label} {path}: request', False, e); continue
        n += 1
        if r.status_code >= 500:
            T(f'{label} {path}: no server error', False, r.status_code); continue
        res = check_page(label, path, r)
        if res is None: continue
        nonce, sc = res
        T(f'{label} {path}: nonce is new', nonce not in seen_nonces); seen_nonces.add(nonce)
        for h in sc.links:
            if h.startswith(('#', 'mailto:', 'tel:')) or not same_site(h): continue
            u = urlparse(urljoin(BASE + path, h)); p = u.path + (('?' + u.query) if u.query else '')
            if p not in done and p not in queue: queue.append(p)
    return n

def set_mode(mode):
    cfg = open(CFG).read()
    cfg = re.sub(r"'csp_mode'\s*=>\s*'[^']*'", f"'csp_mode'                => '{mode}'", cfg)
    open(CFG, 'w').write(cfg); time.sleep(4.5)   # opcache re-checks the file every 2 seconds (and skips files changed in the last 2)

server = subprocess.Popen(['php', '-d', 'opcache.enable=0', '-S', '127.0.0.1:8000', 'index.php'], cwd=REPO, stdout=open('/tmp/csp-server.log', 'w'), stderr=subprocess.STDOUT)
time.sleep(1.5)
orig_cfg = open(CFG).read()
try:
    open(CFG, 'w').write(orig_cfg.replace("'two_factor_required'     => true", "'two_factor_required'     => false"))
    set_mode('report-only')
    sql('DELETE FROM rate_limit_hits')

    # ---------------- sign in: owner and member
    owner = Client()
    r = owner.post('/admin/login', {'csrf_token': csrf(owner.get('/admin/login').text), 'email': OWNER[0], 'password': OWNER[1], 'next': '/admin/dashboard'})
    T('owner signs in', r.status_code == 302 and 'dashboard' in r.headers.get('Location', ''), r.headers.get('Location'))
    member = Client()
    r = member.post('/member/login', {'csrf_token': csrf(member.get('/member/login').text), 'member_id': MEMBER[0], 'password': MEMBER[1]})
    T('member signs in', r.status_code == 302, (r.status_code, r.headers.get('Location')))

    # ---------------- crawl
    anon = Client()
    n1 = crawl('anon', anon, ['/', '/membership', '/members', '/contests', '/admin/login', '/member/login', '/member/forgot', '/admin/forgot-password'])
    n2 = crawl('owner', owner, ['/admin/dashboard', '/admin/team', '/admin/email-member', '/admin/email-bulk', '/admin/security', '/admin/tech-diagnostics',
                                 '/admin/goodies', '/admin/builder', '/admin/form-manager', '/admin/event-cards?event=1', '/admin/contests', '/finance', '/admin/assets'])
    n3 = crawl('member', member, ['/member/dashboard', '/member/profile', '/member/support', '/member/goodies', '/member/request'])
    print(f'crawled: anon {n1}, owner {n2}, member {n3} pages; {stats["pages"]} HTML pages checked, {stats["scripts"]} inline scripts, {len(seen_nonces)} distinct nonces')
    T('the crawl reached a useful number of pages', stats['pages'] >= 40, stats['pages'])
    T('inline scripts were actually exercised', stats['scripts'] >= 25, stats['scripts'])

    # the string-built script in the event-card preview iframe (its own response, its own nonce)
    r = owner.get('/admin/event-cards?event=1&preview=0&side=front&name=Test&role=speaker&affiliation=DCW')
    res = check_page('preview', 'event-card iframe', r)
    T('event-card preview page: has an inline script and it carries the nonce', res is not None and len(res[1].inline_scripts) == 1, (r.status_code, r.text[:200]))

    # ---------------- the report endpoint
    sql('DELETE FROM rate_limit_hits')
    log_before = len(open(LOG).read().splitlines()) if os.path.exists(LOG) else 0
    def lines(): return open(LOG).read().splitlines()[log_before:] if os.path.exists(LOG) else []
    leg = {'csp-report': {'document-uri': BASE + '/admin/team?token=SECRET#x', 'effective-directive': 'script-src-elem', 'blocked-uri': 'inline',
                          'source-file': BASE + '/admin/team?q=private', 'line-number': 511, 'script-sample': 'var csrf="TOPSECRET"'}}
    a = requests.post(BASE + '/csp-report', json=leg, headers={'Content-Type': 'application/csp-report'}, timeout=10)
    T('report: 204', a.status_code == 204 and a.text == '', a.status_code)
    L = [x for x in lines() if 'CSP violation' in x]
    T('report: one log line', len(L) == 1, L)
    T('report: no query string, fragment or script text in the log', L and not any(w in L[0] for w in ('SECRET', 'private', 'TOPSECRET', '#x')), L)
    T('report: directive and file:line logged', L and 'script-src-elem' in L[0] and '/admin/team:511' in L[0], L)
    g = requests.get(BASE + '/csp-report', timeout=10); T('report: GET is 405', g.status_code == 405, g.status_code)
    b = requests.post(BASE + '/csp-report', data='not json at all', timeout=10); T('report: garbage is 204 and not logged', b.status_code == 204 and len([x for x in lines() if 'CSP violation' in x]) == 1)
    big = requests.post(BASE + '/csp-report', data='{"csp-report":{"effective-directive":"x","blocked-uri":"' + 'a' * 100000 + '"}}', timeout=10)
    T('report: an oversize body is 204 and not logged', big.status_code == 204 and len([x for x in lines() if 'CSP violation' in x]) == 1)
    modern = [{'type': 'csp-violation', 'body': {'documentURL': BASE + '/x', 'effectiveDirective': 'img-src', 'blockedURL': 'https://evil.example/p.png?id=7'}}]
    requests.post(BASE + '/csp-report', json=modern, headers={'Content-Type': 'application/reports+json'}, timeout=10)
    L = [x for x in lines() if 'CSP violation' in x]
    T('report: the Reporting API format is read', len(L) == 2 and 'img-src' in L[1] and 'id=7' not in L[1], L)
    for _ in range(40): requests.post(BASE + '/csp-report', json=leg, timeout=10)
    n = len([x for x in lines() if 'CSP violation' in x])
    T('report: at most 30 lines per hour per IP are logged', n <= 30, n)
    T('report: still answers 204 after the limit', requests.post(BASE + '/csp-report', json=leg, timeout=10).status_code == 204)
    sql('DELETE FROM rate_limit_hits')

    # ---------------- the three modes
    def hdrs(path='/admin/login'):
        r = requests.get(BASE + path, timeout=10)
        return r.headers.get('Content-Security-Policy'), r.headers.get('Content-Security-Policy-Report-Only')
    set_mode('enforce');     e, ro = hdrs(); T('enforce: Content-Security-Policy only', e and not ro and "script-src 'self' 'nonce-" in e, (e, ro))
    set_mode('off');         e, ro = hdrs(); T('off: no policy header', not e and not ro, (e, ro))
    set_mode('banana');      e, ro = hdrs(); T('a typo in the mode falls back to report-only', ro and not e, (e, ro))
    set_mode('report-only'); e, ro = hdrs(); T('report-only: Report-Only header only', ro and not e, (e, ro))
    T('the header carries the report endpoint', ro and 'report-uri /csp-report' in ro)
    T('non-HTML responses carry the header too (JSON endpoint)', requests.post(BASE + '/admin/email-member?preview=1', timeout=10).headers.get('Content-Security-Policy-Report-Only') is not None)
finally:
    open(CFG, 'w').write(orig_cfg)
    server.terminate()
    print('CSP E2E:', 'OK' if bad == 0 else 'FAILED', f'({ok} passed, {bad} failed)')
    sys.exit(0 if bad == 0 else 1)
