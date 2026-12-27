"""
The project ledger pages: a saved Drive link must show, details are read-only until edited, and a receipt
status can be saved by the page's script. Needs the throwaway database from tests/e2e/setup.php.
"""
import os, re, subprocess, sys, time, requests

REPO = os.environ.get('REPO', os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
B = 'http://127.0.0.1:8000'
DRIVE = 'https://drive.google.com/drive/folders/e2e-ledger'
ok = bad = 0

def sql(q):
    r = subprocess.run(['mysql', 'engage', '-N', '-B', '-e', q], capture_output=True, text=True)
    if r.returncode: raise RuntimeError(r.stderr)
    return r.stdout.strip()

def T(name, cond, extra=''):
    global ok, bad
    if cond: ok += 1
    else:
        bad += 1
        print('FAIL', name, str(extra)[:300])

def token(html):
    return re.search(r'name="csrf_token" value="([^"]+)"', html).group(1)

def run():
    sql("INSERT INTO finance_projects (id, name, starts_on, ends_on, original_ends_on, created_by, drive_url) "
        f"VALUES (901, 'E2E ledger', '2026-07-01', '2026-12-31', '2026-12-31', 'e2e', '{DRIVE}')")
    sql("INSERT INTO finance_expenses (id, project_id, seq, spent_on, category_id, component, description, units, unit_paise, total_paise, "
        "inr_per_usd, receipt_status, fingerprint, created_by) SELECT 901, 901, 1, '2026-07-02', MIN(id), 'project', 'Tea', 1, 100, 100, 95, "
        "'Pending', REPEAT('0', 64), 'e2e' FROM finance_categories")
    s = requests.Session()
    r = s.post(B + '/admin/login', data={'csrf_token': token(s.get(B + '/admin/login').text), 'email': 'fin@example.org',
                                         'password': 'FinancePass1'}, allow_redirects=False)
    T('finance signs in', r.status_code == 302, r.status_code)
    page = B + '/finance/projects/view?id=901&tab='

    html = s.get(page + 'settings').text
    T('link shown above the tabs content', 'Open Drive folder' in html)
    T('link shown as text in settings', f'>{DRIVE}</a>' in html)
    T('edit form is prefilled with the link', f'name="drive_url" required value="{DRIVE}"' in html)
    T('form is closed until Edit', '<details class="editbox"><summary' in html)

    # The pages are unreadable without their stylesheet, so check that it is linked and has the rules they use.
    css = re.search(r'href="(/assets/css/ledger\.css[^"]*)"', html)
    rules = s.get(B + css.group(1)).text if css else ''
    T('ledger styles load', all(c in rules for c in ('.lg-panel', '.lg-facts', '.editbox', '.rbadge')))
    T('balance panel shown', 'class="lg-panel"' in html)

    post = {'csrf_token': token(html), 'action': 'receipt', 'expense_id': '901', 'status': 'Uploaded to Drive'}
    r = s.post(page + 'expenses', data=post, headers={'X-Requested-With': 'fetch'})
    T('status saved for the script', r.status_code == 200 and r.json()['ok'], r.text[:200])
    T('status stored', sql('SELECT receipt_status FROM finance_expenses WHERE id=901') == 'Uploaded to Drive')
    r = s.post(page + 'expenses', data=dict(post, status='Nonsense'), headers={'X-Requested-With': 'fetch'})
    T('bad status refused', r.status_code == 422 and not r.json()['ok'], r.text[:200])
    html = s.get(page + 'expenses').text
    T('saved status is text with Change', 'data-status="Uploaded to Drive"' in html and '<details><summary>Change</summary>' in html)
    T('no PHP error', not re.search(r'Fatal error|Warning</b>|Notice</b>', html))

# Finance accounts must use two-factor sign-in; it is switched off here, and tested in e2e_2fa.py.
CFG = REPO + '/includes/config.php'
with open(CFG) as fh: original = fh.read()
with open(CFG, 'w') as fh: fh.write(original.replace("'two_factor_required'     => true", "'two_factor_required'     => false"))
server = subprocess.Popen(['php', '-S', '127.0.0.1:8000', 'index.php'], cwd=REPO, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    time.sleep(1)
    run()
finally:
    server.terminate()
    with open(CFG, 'w') as fh: fh.write(original)
print(f'Finance ledger E2E: {ok} passed, {bad} failed')
sys.exit(1 if bad else 0)
