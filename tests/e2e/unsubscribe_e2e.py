"""
Runtime check of the bulk-email unsubscribe link against a real database and web server.

Starts `php -S`, then checks:
  - GET /unsubscribe never changes anything; POST does; one-click POST (RFC 8058) works
  - a bad token, a wrong member's token and an unknown member all get the same plain "not valid" page and change nothing
  - the page is private (no-store, no-referrer), has no inline script, and is rate-limited per IP
  - the opt-out table missing gives a clear 503, not a crash or a silent "done"
  - the bulk email page shows the count, the preview shows the footer, queueing leaves opted-out members out and is
    refused when the links could not work
  - the cron skips a member who unsubscribes after the message was queued

Needs: MariaDB with database.sql loaded, a throw-away includes/config.php (two_factor_required false), an owner
owner@example.org / OwnerPass123 and members A00000001-A00000003 (see tests/e2e/csp_crawl.py for the same set-up).
Run: python3 tests/e2e/unsubscribe_e2e.py        (REPO=/path/to/another/checkout)
"""
import os, re, subprocess, sys, time, html
import requests

REPO = os.environ.get('REPO') or os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = 'http://127.0.0.1:8000'
ok = bad = 0
def T(name, cond, extra=''):
    global ok, bad
    if cond: ok += 1
    else:
        bad += 1; print('FAIL:', name, str(extra)[:300])

def sql(q):
    r = subprocess.run(['mysql', 'engage', '-N', '-B', '-e', q], capture_output=True, text=True)
    if r.returncode: print('SQL ERROR', r.stderr[:200])
    return r.stdout.strip()

def token(mid):
    return subprocess.run(['php', '-r', f'require "includes/init.php"; require "includes/unsubscribe.php"; echo BulkUnsubscribe::token("{mid}");'],
                          cwd=REPO, capture_output=True, text=True).stdout.strip()

server = subprocess.Popen(['php', '-S', '127.0.0.1:8000', 'index.php'], cwd=REPO, stdout=open('/tmp/unsub-server.log', 'w'), stderr=subprocess.STDOUT)
time.sleep(1.5)
try:
    sql('DELETE FROM rate_limit_hits; DELETE FROM member_bulk_optout; DELETE FROM audit_log; DELETE FROM member_bulk_recipients; DELETE FROM member_bulk_emails')
    M1, T1 = 'A00000001', token('A00000001')
    U = f'/unsubscribe?m={M1}&t={T1}'
    g = lambda path, **k: requests.get(BASE + path, allow_redirects=False, timeout=15, **k)
    p = lambda path, data=None, **k: requests.post(BASE + path, data=data, allow_redirects=False, timeout=15, **k)

    # ---------------------------------------------------------------- GET is safe
    r = g(U)
    T('GET shows the choice', r.status_code == 200 and 'Unsubscribe from announcements' in r.text and 'name="action" value="unsubscribe"' in r.text, r.status_code)
    T('GET changed nothing (a mail scanner opening the link does not unsubscribe anyone)', sql('SELECT COUNT(*) FROM member_bulk_optout') == '0')
    T('page says account emails still arrive', 'sign-in codes' in r.text)
    T('page is private: no-store and no-referrer', 'no-store' in r.headers.get('Cache-Control', '') and r.headers.get('Referrer-Policy') == 'no-referrer', dict(r.headers))
    T('page is not indexed', 'noindex' in r.text.lower())
    inline = re.findall(r'<script(?![^>]*\bsrc=)[^>]*>', r.text, flags=re.IGNORECASE)
    nonce = re.search(r"'nonce-([A-Za-z0-9_-]+)'", r.headers.get('Content-Security-Policy-Report-Only', '') + r.headers.get('Content-Security-Policy', ''))
    T('every inline script carries the nonce', all(nonce and f'nonce="{nonce.group(1)}"' in s for s in inline), inline)
    T('the Member ID and token are in the form, escaped', f'name="m" value="{M1}"' in r.text and f'name="t" value="{T1}"' in r.text)

    # ---------------------------------------------------------------- POST unsubscribes
    r = p('/unsubscribe', {'m': M1, 't': T1, 'action': 'unsubscribe'})
    T('POST unsubscribes', r.status_code == 200 and 'You are unsubscribed' in r.text and 'Subscribe again' in r.text, r.status_code)
    T('row recorded with source link', sql(f"SELECT source FROM member_bulk_optout WHERE member_id='{M1}'") == 'link')
    T('audit: member.bulk_unsubscribed', sql("SELECT COUNT(*) FROM audit_log WHERE action='member.bulk_unsubscribed'") == '1')
    T('the audit row holds the Member ID and no email address', 'asha@example.org' not in sql("SELECT CONCAT_WS(' ',actor_email,target,detail) FROM audit_log WHERE action='member.bulk_unsubscribed'"))
    r = g(U); T('GET afterwards shows unsubscribed with a way back', 'You are unsubscribed' in r.text and 'Subscribe again' in r.text)
    r = p('/unsubscribe', {'m': M1, 't': T1, 'action': 'unsubscribe'}); T('a second click is harmless', r.status_code == 200 and sql('SELECT COUNT(*) FROM member_bulk_optout') == '1')
    r = p('/unsubscribe', {'m': M1, 't': T1, 'action': 'resubscribe'})
    T('subscribe again works', r.status_code == 200 and 'announcements again' in r.text and sql('SELECT COUNT(*) FROM member_bulk_optout') == '0', r.text[:0])
    T('audit: member.bulk_resubscribed', sql("SELECT COUNT(*) FROM audit_log WHERE action='member.bulk_resubscribed'") == '1')

    # ---------------------------------------------------------------- one-click (RFC 8058): body List-Unsubscribe=One-Click, token in the query string
    r = requests.post(BASE + U, data='List-Unsubscribe=One-Click', headers={'Content-Type': 'application/x-www-form-urlencoded'}, allow_redirects=False, timeout=15)
    T('one-click POST unsubscribes', r.status_code == 200 and sql(f"SELECT source FROM member_bulk_optout WHERE member_id='{M1}'") == 'one-click', (r.status_code, sql('SELECT * FROM member_bulk_optout')))
    p('/unsubscribe', {'m': M1, 't': T1, 'action': 'resubscribe'})

    # ---------------------------------------------------------------- bad links all look the same and change nothing
    T2 = token('A00000002')
    pages = {}
    for label, path in {'no parameters': '/unsubscribe', 'wrong token': f'/unsubscribe?m={M1}&t={"0" * 32}', "another member's token": f'/unsubscribe?m={M1}&t={T2}',
                        'unknown member': f'/unsubscribe?m=Z99999999&t={T1}', 'junk id': "/unsubscribe?m=A0'OR'1&t=" + T1, 'short token': f'/unsubscribe?m={M1}&t=abc'}.items():
        r = g(path); pages[label] = r
        T(f'bad link ({label}): 400', r.status_code == 400 and 'This link is not valid' in r.text, r.status_code)
    bodies = {re.sub(r'nonce="[^"]+"', '', pages[k].text) for k in pages}
    T('every kind of bad link gets the same page (nothing to learn about which Member IDs exist)', len(bodies) == 1, len(bodies))
    for label, data in {'POST wrong token': {'m': M1, 't': '0' * 32, 'action': 'unsubscribe'}, "POST another member's token": {'m': M1, 't': T2, 'action': 'unsubscribe'}, 'POST no token': {'m': M1, 'action': 'unsubscribe'}}.items():
        r = p('/unsubscribe', data); T(f'{label}: 400 and nothing changed', r.status_code == 400 and sql('SELECT COUNT(*) FROM member_bulk_optout') == '0')
    r = requests.post(BASE + f'/unsubscribe?m={M1}&t={"0" * 32}', data='List-Unsubscribe=One-Click', allow_redirects=False, timeout=15)
    T('one-click with a wrong token: 400 and nothing changed', r.status_code == 400 and sql('SELECT COUNT(*) FROM member_bulk_optout') == '0')

    # ---------------------------------------------------------------- rate limit per IP
    sql('DELETE FROM rate_limit_hits')
    codes = [g('/unsubscribe').status_code for _ in range(64)]
    T('requests per IP are limited (60 an hour), then 429', codes[:60].count(400) == 60 and codes[60:] == [429] * 4, (codes[:3], codes[58:]))
    sql('DELETE FROM rate_limit_hits')

    # ---------------------------------------------------------------- the table missing
    sql('RENAME TABLE member_bulk_optout TO member_bulk_optout_x')
    r = g(U); T('opt-out table missing: a clear 503, not a crash', r.status_code == 503 and 'Not available' in r.text, r.status_code)
    r = p('/unsubscribe', {'m': M1, 't': T1, 'action': 'unsubscribe'}); T('...and POST says it was not saved', r.status_code == 503 and 'not saved' in r.text.lower())
    cron = subprocess.run(['php', 'cron/send_member_bulk.php'], cwd=REPO, capture_output=True, text=True)
    log = open(REPO + '/app_errors.log').read() if os.path.exists(REPO + '/app_errors.log') else ''
    T('and says why in the log', 'unsubscribe link cannot work' in log, log[-300:])
    sql('RENAME TABLE member_bulk_optout_x TO member_bulk_optout')

    # ---------------------------------------------------------------- the bulk email page
    s = requests.Session()
    h = lambda path: s.get(BASE + path, allow_redirects=False, timeout=20)
    tok = re.search(r'name="csrf_token" value="([^"]+)"', h('/admin/login').text).group(1)
    r = s.post(BASE + '/admin/login', data={'csrf_token': tok, 'email': 'owner@example.org', 'password': 'OwnerPass123'}, allow_redirects=False)
    T('owner signs in', r.status_code == 302)
    sql(f"INSERT INTO member_bulk_optout (member_id, opted_out_at, source) VALUES ('A00000002', UTC_TIMESTAMP(), 'link')")
    pg = h('/admin/email-bulk'); csrf = re.search(r'name="csrf_token" value="([^"]+)"', pg.text).group(1)
    T('bulk page shows how many unsubscribed', 'unsubscribed (1 so far)' in pg.text, re.findall(r'unsubscribed \(\d+ so far\)', pg.text))
    form = {'csrf_token': csrf, 'act': 'preview', 'audience': 'all', 'subject': 'News', 'message': 'Hello **all**', 'doc_type': 'support_letter', 'doc_other': ''}
    r = s.post(BASE + '/admin/email-bulk', data=form, allow_redirects=False)
    T('preview counts only people who still get announcements (2 of 3)', 'Sent to 2 members' in r.text, re.findall(r'Sent to \d+ members', r.text))
    T('preview shows the unsubscribe footer', 'Unsubscribe from announcements' in html.unescape(r.text))
    sub = re.search(r'name="submit_token" value="([^"]+)"', r.text); csrf2 = re.search(r'name="csrf_token" value="([^"]+)"', r.text).group(1)

    sql('RENAME TABLE member_bulk_optout TO member_bulk_optout_x')
    r = s.post(BASE + '/admin/email-bulk', data=dict(form, act='queue', csrf_token=csrf2, submit_token=sub.group(1) if sub else ''), allow_redirects=False)
    T('queueing is refused when the links could not work', r.status_code == 200 and 'Announcements need an unsubscribe link' in r.text and sql('SELECT COUNT(*) FROM member_bulk_emails') == '0', r.status_code)
    sql('RENAME TABLE member_bulk_optout_x TO member_bulk_optout')

    pg = h('/admin/email-bulk'); csrf = re.search(r'name="csrf_token" value="([^"]+)"', pg.text).group(1)
    r = s.post(BASE + '/admin/email-bulk', data=dict(form, csrf_token=csrf), allow_redirects=False)
    sub = re.search(r'name="submit_token" value="([^"]+)"', r.text); csrf2 = re.search(r'name="csrf_token" value="([^"]+)"', r.text).group(1)
    r = s.post(BASE + '/admin/email-bulk', data=dict(form, act='queue', csrf_token=csrf2, submit_token=sub.group(1)), allow_redirects=False)
    T('queued', r.status_code == 302 and sql('SELECT COUNT(*) FROM member_bulk_emails') == '1', r.status_code)
    T('the unsubscribed member is not a recipient', sql('SELECT GROUP_CONCAT(member_id ORDER BY member_id) FROM member_bulk_recipients') == 'A00000001,A00000003')

    # ---------------------------------------------------------------- cron: someone unsubscribes AFTER queueing
    sql("INSERT INTO member_bulk_optout (member_id, opted_out_at, source) VALUES ('A00000003', UTC_TIMESTAMP(), 'link')")
    cron = subprocess.run(['php', 'cron/send_member_bulk.php'], cwd=REPO, capture_output=True, text=True)
    st = dict(l.split('\t') for l in sql('SELECT member_id, status FROM member_bulk_recipients').splitlines())
    T('cron skips the member who unsubscribed after queueing', st.get('A00000003') == 'skipped', st)
    T('cron did not skip the member who is still subscribed', st.get('A00000001') != 'skipped', st)
finally:
    server.terminate()
    print('UNSUBSCRIBE E2E:', 'OK' if bad == 0 else 'FAILED', f'({ok} passed, {bad} failed)')
    sys.exit(0 if bad == 0 else 1)
